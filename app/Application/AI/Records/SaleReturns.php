<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\PlatformOperatorGrant;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesReturn;
use App\Models\SalesReturnLine;
use App\Models\Warehouse;
use App\Services\Sales\ReceivableBookValue;
use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Sales\SalesReturnAmounts;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final class SaleReturns implements PostedRecord
{
    use ResolvesStock;

    public const ACTIONS = ['sale.return'];

    private const VIEW = ['sales.invoice.view', 'sales.return.view', 'customers.view', 'inventory.stock.view'];

    private const WRITE = [...self::VIEW, 'sales.return.create', 'sales.return.post', 'ai.assistant.use'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (app(SupportViewContext::class)->active() || ! in_array($who->channel, ['web', 'native'], true)
            || array_diff($viewOnly ? self::VIEW : self::WRITE, $permissions)
            || ($who->channel === 'native' && (config('mobile.enabled') !== true || config('mobile.v2_enabled') !== true
                || config('mobile.merchant_api_enabled') !== true || (! $viewOnly && ! RecordProfile::Inventory->enabled())))
            || (! $viewOnly && ($who->company->base_currency_code !== 'ILS' || ! RecordProfile::Returns->enabled()))
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')) {
            return [];
        }

        return self::ACTIONS;
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, 'sales.return.view');
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, self::WRITE);
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
            app(TenantWriteAccess::class)->assertWritable($company->id);
        }

        return $company;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = SaleReturnForm::normalize($form);
        $today = now($company->timezone)->toDateString();
        $invoice = self::exact(SalesInvoice::where('company_id', $company->id), 'invoice_number', $form['invoice_number']);
        $line = self::exact(SalesInvoiceLine::where('company_id', $company->id)->where('sales_invoice_id', $invoice->id),
            'product_sku', $form['sku']);
        $customer = Customer::where('company_id', $company->id)->whereKey($invoice->customer_id)->lockForUpdate()->first();
        $warehouse = Warehouse::where('company_id', $company->id)->whereKey($invoice->warehouse_id)->lockForUpdate()->first();
        $product = self::exact(Product::where('company_id', $company->id)->where('active', true), 'sku', $form['sku']);
        if ($company->base_currency_code !== 'ILS' || ! $invoice->isPosted()
            || ! StockCorrectionForm::validDate($invoice->getRawOriginal('issue_date')) || $invoice->getRawOriginal('issue_date') > $today
            || $invoice->currency_code !== 'ILS' || $invoice->resolvedCurrencyMinorUnits() !== 2 || $invoice->exchange_rate !== '1.0000000000'
            || ! $customer?->active || ! $warehouse?->active || $warehouse->is_transit || $product->id !== $line->product_id
            || ! $product->track_stock || $product->track_expiry || $product->product_type !== Product::TYPE_STOCK || ! $line->product_unit_id) {
            throw new InvalidArgumentException;
        }
        SaleReturnMatch::original($invoice, $line);
        $prior = SalesReturnLine::where('company_id', $company->id)->where('sales_invoice_line_id', $line->id)
            ->whereHas('salesReturn', fn ($query) => $query->where('company_id', $company->id)
                ->where('sales_invoice_id', $invoice->id)->where('status', SalesReturn::STATUS_POSTED))
            ->orderBy('id')->lockForUpdate()->get();
        $returned = BigDecimal::zero();
        foreach ($prior as $previous) {
            $returned = $returned->plus($previous->quantity);
        }
        $quantity = BigDecimal::of($form['quantity']);
        $sold = BigDecimal::of($line->quantity);
        $balance = InventoryBalance::where('company_id', $company->id)->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)->lockForUpdate()->first();
        $state = InventoryCostState::where('company_id', $company->id)->where('product_id', $product->id)->lockForUpdate()->first();
        try {
            $rules = app(SalesDocumentRules::class);
            $mapping = $rules->selectedUnit($product, $line->product_unit_id, $rules->quantity($quantity));
            $base = $quantity->multipliedBy($line->unit_conversion_ratio);
            if (! $base->isPositive() || ! BigDecimal::of($mapping->conversion_to_base)->isEqualTo($line->unit_conversion_ratio)
                || ! $sold->multipliedBy($line->unit_conversion_ratio)->isEqualTo($line->quantity_base)) {
                throw new InvalidArgumentException;
            }
            self::balanceAfter($balance?->getRawOriginal('quantity_base'), $base);
            self::balanceAfter($state?->getRawOriginal('quantity_base'), $base);
            $amounts = app(SalesReturnAmounts::class)->calculateLine($line, $quantity, $prior, $invoice);
            $total = $amounts['total'];
            $outstanding = $invoice->calculateOutstanding();
            if (! $total->isPositive() || $amounts['discount']->isGreaterThan($amounts['subtotal'])
                || ! $amounts['subtotal']->minus($amounts['discount'])->plus($amounts['tax'])->isEqualTo($total)
                || ! app(ReceivableBookValue::class)->relief($invoice, $total)->isEqualTo($total)) {
                throw new InvalidArgumentException;
            }
            $terms = ['form' => $form,
                'invoice' => ['id' => $invoice->public_id, 'number' => $invoice->invoice_number, 'date' => $invoice->getRawOriginal('issue_date')],
                'customer' => ['id' => $customer->public_id, 'label' => self::label($invoice->customer_snapshot['name_ar'] ?? null, $invoice->customer_snapshot['name_en'] ?? null)],
                'product' => ['id' => $product->public_id, 'label' => self::label($line->product_name_ar, $line->product_name_en)],
                'warehouse' => ['id' => $warehouse->public_id, 'label' => self::label($warehouse->name_ar, $warehouse->name_en)],
                'unit_label' => self::label($line->unit_name_ar, $line->unit_name_en), 'line_id' => $line->public_id,
                'return_date' => $today, 'currency' => 'ILS', 'disposition' => 'restock',
                'sold' => self::decimal($sold), 'returned' => self::decimal($returned),
                'remaining' => self::decimal($sold->minus($returned)->minus($quantity)), 'quantity_base' => self::decimal($base)];
            foreach (['subtotal', 'discount', 'tax', 'total'] as $field) {
                if (! $amounts[$field]->isEqualTo($amounts[$field.'_base'])) {
                    throw new InvalidArgumentException;
                }
                $terms[$field] = self::money($amounts[$field]);
            }
            $terms['outstanding_before'] = self::money($outstanding);
            $terms['outstanding_after'] = self::money($outstanding->minus($total));
        } catch (InvalidQuantityException|InvalidUnitConversionException|MathException|ModelNotFoundException) {
            throw new InvalidArgumentException;
        }

        $ids = [$company->public_id, $who->actor->public_id];
        foreach ($who->labels() as $identity) {
            TradeOpeningForm::text($identity['label'], 200);
        }
        $versions = [];
        foreach (compact('invoice', 'line', 'customer', 'product', 'warehouse') as $name => $row) {
            self::requireId($row->public_id);
            $ids[] = $row->public_id;
            $versions[$name] = self::version($row);
        }
        if (count(array_unique($ids)) !== 7) {
            throw new InvalidArgumentException;
        }
        $private = ['company' => $company->id, 'invoice' => $invoice->id, 'line' => $line->id, 'versions' => $versions,
            'mapping' => self::version($mapping), 'unit' => self::version($mapping->unit), 'balance' => self::version($balance),
            'state' => self::version($state), 'prior' => $prior->modelKeys(), 'before' => $terms['outstanding_before']];

        return compact('action', 'terms', 'private');
    }

    private static function label(?string $ar, ?string $en): string
    {
        return TradeOpeningForm::text(app()->getLocale() === 'ar' ? ($ar ?: $en) : ($en ?: $ar), 200);
    }

    private static function money(BigDecimal $amount): string
    {
        return (string) BigDecimal::of(self::decimal($amount))->toScale(2);
    }

    /**
     * @param  array<string,mixed>  $oldQuote
     * @param  array<string,mixed>  $newQuote
     */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        $fixed = array_flip(['invoice', 'customer', 'product', 'warehouse', 'unit_label', 'return_date']);
        if ($oldQuote['action'] !== $newQuote['action'] || $oldQuote['private'] !== $newQuote['private']
            || array_intersect_key($oldQuote['terms'], $fixed) !== array_intersect_key($newQuote['terms'], $fixed)) {
            throw AssistantFault::stale();
        }
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return SalesReturn::where('company_id', $company)->where('public_id', (string) SaleReturnMatch::id($company, $key))
            ->lockForUpdate()->first() !== null;
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:string}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::Returns);
        $terms = $quote['terms'];
        $draft = app(CreateSalesReturnDraftAction::class)->execute($who->company, $who->actor, [
            'sales_invoice_id' => $quote['private']['invoice'], 'issue_date' => $terms['return_date'], 'reason' => $terms['form']['reason'],
            'lines' => [['sales_invoice_line_id' => $quote['private']['line'], 'quantity' => $terms['form']['quantity']]],
        ], requestId: SaleReturnMatch::id($who->company->id, $key));
        $posted = app(PostSalesReturnAction::class)->execute($draft, $who->actor);
        if (! $posted->salesInvoice?->calculateOutstanding()->isEqualTo($terms['outstanding_after'])) {
            throw AssistantFault::unavailable();
        }

        return ['id' => $posted->public_id, 'number' => $posted->return_number];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        $this->authorize($who, $action, true);
        try {
            return SaleReturnMatch::verify($who, $terms, $record, $key);
        } catch (InvalidArgumentException|MathException) {
            throw AssistantFault::unavailable();
        }
    }
}
