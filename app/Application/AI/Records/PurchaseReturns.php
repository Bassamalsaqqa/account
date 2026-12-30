<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Purchasing\CreatePurchaseReturnDraftAction;
use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\LedgerAccount;
use App\Models\PlatformOperatorGrant;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Purchasing\HistoricalPurchaseReceiptValue;
use App\Services\Purchasing\PurchaseDocumentRules;
use App\Services\Purchasing\PurchaseIdentitySnapshot;
use App\Services\Purchasing\PurchasePostingCommandBuilder;
use App\Services\Purchasing\PurchaseReturnAmounts;
use App\Services\Purchasing\PurchaseReturnValuation;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use InvalidArgumentException;

final class PurchaseReturns implements PostedRecord
{
    use ResolvesStock;

    public const ACTIONS = ['purchase.return'];

    private const VIEW = ['vendors.view', 'purchasing.purchase.view', 'purchasing.cost.view', 'purchasing.return.view', 'inventory.stock.view'];

    private const WRITE = [...self::VIEW, 'purchasing.return.manage', 'ai.purchases.use', 'ai.assistant.use'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (app(SupportViewContext::class)->active() || ! in_array($who->channel, ['web', 'native'], true)
            || array_diff($viewOnly ? self::VIEW : self::WRITE, $permissions)
            || ($who->channel === 'native' && (config('mobile.enabled') !== true || config('mobile.v2_enabled') !== true
                || config('mobile.merchant_api_enabled') !== true || (! $viewOnly && (! RecordProfile::Inventory->enabled() || ! RecordProfile::Purchases->enabled()))))
            || (! $viewOnly && ($who->company->base_currency_code !== 'ILS' || ! RecordProfile::Returns->enabled()
                || config('assistant_platform.purchase_returns_enabled') !== true))
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')) {
            return [];
        }

        return self::ACTIONS;
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, 'purchasing.return.view');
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
        $form = PurchaseReturnForm::normalize($form);
        $today = now($company->timezone)->toDateString();
        $purchase = self::exact(Purchase::where('company_id', $company->id), 'purchase_number', $form['purchase_number']);
        $line = self::exact(PurchaseLine::where('company_id', $company->id)->where('purchase_id', $purchase->id),
            'product_sku', $form['sku']);
        $vendor = Vendor::where('company_id', $company->id)->whereKey($purchase->vendor_id)->lockForUpdate()->first();
        $warehouse = Warehouse::where('company_id', $company->id)->whereKey($purchase->warehouse_id)->lockForUpdate()->first();
        $product = self::exact(Product::where('company_id', $company->id)->where('active', true), 'sku', $form['sku']);
        $currency = CompanyCurrency::where('company_id', $company->id)->where('currency_code', 'ILS')->lockForUpdate()->first();
        $taxAccount = $line->purchase_tax_account_id === null ? null : LedgerAccount::where('company_id', $company->id)
            ->whereKey($line->purchase_tax_account_id)->lockForUpdate()->first();
        if ($company->base_currency_code !== 'ILS' || ! $purchase->isPosted() || ! $currency?->enabled
            || ($line->purchase_tax_account_id !== null && ! $taxAccount?->active)
            || ! StockCorrectionForm::validDate($purchase->getRawOriginal('purchase_date')) || $purchase->getRawOriginal('purchase_date') > $today
            || $purchase->currency_code !== 'ILS' || $purchase->resolvedCurrencyMinorUnits() !== 2 || $purchase->exchange_rate !== '1.0000000000'
            || ! $vendor?->active || ! $warehouse?->active || $warehouse->is_transit || $product->id !== $line->product_id
            || ! $product->track_stock || $product->track_expiry || $product->product_type !== Product::TYPE_STOCK || ! $line->product_unit_id) {
            throw new InvalidArgumentException;
        }

        $prior = PurchaseReturnLine::where('company_id', $company->id)->where('purchase_line_id', $line->id)
            ->whereHas('purchaseReturn', fn ($query) => $query->where('company_id', $company->id)
                ->where('purchase_id', $purchase->id)->where('status', PurchaseReturn::STATUS_POSTED))
            ->orderBy('id')->lockForUpdate()->get();
        $returned = BigDecimal::zero();
        foreach ($prior as $previous) {
            $returned = $returned->plus($previous->quantity);
        }
        $quantity = BigDecimal::of($form['quantity']);
        $purchased = BigDecimal::of($line->quantity);
        $balance = InventoryBalance::where('company_id', $company->id)->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)->lockForUpdate()->first();
        $state = InventoryCostState::where('company_id', $company->id)->where('product_id', $product->id)->lockForUpdate()->first();
        try {
            $receipt = PurchaseReturnMatch::original($purchase, $line);
            app(PurchasePostingCommandBuilder::class)->validatePosted($purchase);
            $rules = app(PurchaseDocumentRules::class);
            $mapping = $rules->selectedUnit($product, $line->product_unit_id, $form['quantity']);
            $base = $quantity->multipliedBy($line->unit_conversion_ratio);
            if (! $balance || ! $state || $mapping->unit_id !== $receipt->unit_id || ! $base->isPositive()
                || ! BigDecimal::of($mapping->conversion_to_base)->isEqualTo($line->unit_conversion_ratio)
                || ! $purchased->multipliedBy($line->unit_conversion_ratio)->isEqualTo($line->quantity_base)) {
                throw new InvalidArgumentException;
            }
            self::balanceAfter($balance->getRawOriginal('quantity_base'), $base->negated());
            self::balanceAfter($state->getRawOriginal('quantity_base'), $base->negated());
            $amounts = app(PurchaseReturnAmounts::class)->calculateLine($line, $quantity, $prior, 'ILS', 2);
            $target = app(HistoricalPurchaseReceiptValue::class)->target($company->id, $receipt->id, $base,
                null, $purchase->id, $line->id, $product->id, $warehouse->id);
            $valuation = PurchaseReturnValuation::compute(BigDecimal::of($state->getRawOriginal('quantity_base')),
                BigDecimal::of($state->getRawOriginal('inventory_value_base')), $base, $target);
            $total = $amounts['total'];
            $position = $purchase->payablePosition();
            $outstanding = $position->outstanding;
            if (! $total->isPositive() || $amounts['discount']->isGreaterThan($amounts['subtotal'])
                || ! $amounts['subtotal']->minus($amounts['discount'])->plus($amounts['tax'])->isEqualTo($total)
                || $total->isGreaterThan($outstanding) || ! $position->basePosition->isEqualTo($outstanding)) {
                throw new InvalidArgumentException;
            }
            $terms = ['form' => $form,
                'purchase' => ['id' => $purchase->public_id, 'number' => $purchase->purchase_number, 'date' => $purchase->getRawOriginal('purchase_date')],
                'vendor' => ['id' => $vendor->public_id, 'label' => self::label($vendor->name_ar, $vendor->name_en)],
                'product' => ['id' => $product->public_id, 'label' => self::label($line->product_name_ar, $line->product_name_en)],
                'warehouse' => ['id' => $warehouse->public_id, 'label' => self::label($warehouse->name_ar, $warehouse->name_en)],
                'unit_label' => self::label($line->unit_name_ar, $line->unit_name_en), 'line_id' => $line->public_id,
                'return_date' => $today, 'currency' => 'ILS', 'disposition' => 'supplier_return',
                'purchased' => self::decimal($purchased), 'returned' => self::decimal($returned),
                'remaining' => self::decimal($purchased->minus($returned)->minus($quantity)), 'quantity_base' => self::decimal($base)];
            foreach (['subtotal', 'discount', 'tax', 'total'] as $field) {
                if (! $amounts[$field]->isEqualTo($amounts[$field.'_base'])) {
                    throw new InvalidArgumentException;
                }
                $terms[$field] = self::money($amounts[$field]);
            }
            $terms['outstanding_before'] = self::money($outstanding);
            $terms['outstanding_after'] = self::money($outstanding->minus($total));
        } catch (InvalidInventoryMovementException|InvalidQuantityException|InvalidUnitConversionException|MathException|ModelNotFoundException) {
            throw new InvalidArgumentException;
        }

        $ids = [$company->public_id, $who->actor->public_id];
        foreach ($who->labels() as $identity) {
            TradeOpeningForm::text($identity['label'], 200);
        }
        $versions = [];
        foreach (compact('purchase', 'line', 'vendor', 'product', 'warehouse') as $name => $row) {
            self::requireId($row->public_id);
            $ids[] = $row->public_id;
            $versions[$name] = self::version($row);
        }
        if (count(array_unique($ids)) !== 7) {
            throw new InvalidArgumentException;
        }
        $identity = app(PurchaseIdentitySnapshot::class);
        $private = ['company' => $company->id, 'purchase' => $purchase->id, 'line' => $line->id, 'versions' => $versions,
            'currency' => self::version($currency), 'tax_account' => self::version($taxAccount),
            'company_snapshot' => self::snapshot($identity->company($company)), 'vendor_snapshot' => self::snapshot($identity->vendor($vendor)),
            'mapping' => self::version($mapping), 'unit' => self::version($mapping->unit), 'balance' => self::version($balance),
            'state' => self::version($state), 'receipt' => self::version($receipt), 'base_unit' => self::version($product->baseUnit),
            'prior' => $prior->map(fn ($previous) => self::version($previous))->all(),
            'removed' => (string) $valuation->actualRemoved, 'before' => $terms['outstanding_before']];

        return compact('action', 'terms', 'private');
    }

    /** @param array<string,mixed>|null $values */
    private static function snapshot(?array $values): string
    {
        return hash('sha256', json_encode(Arr::sortRecursive($values ?? []), JSON_THROW_ON_ERROR));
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
        $fixed = array_flip(['purchase', 'vendor', 'product', 'warehouse', 'unit_label', 'return_date']);
        unset($oldQuote['private']['removed'], $newQuote['private']['removed']);
        if ($oldQuote['action'] !== $newQuote['action'] || $oldQuote['private'] !== $newQuote['private']
            || array_intersect_key($oldQuote['terms'], $fixed) !== array_intersect_key($newQuote['terms'], $fixed)) {
            throw AssistantFault::stale();
        }
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return PurchaseReturn::where('company_id', $company)->where('public_id', (string) PurchaseReturnMatch::id($company, $key))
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
        $draft = app(CreatePurchaseReturnDraftAction::class)->execute($who->company, $who->actor, [
            'purchase_id' => $quote['private']['purchase'], 'return_date' => $terms['return_date'], 'reason' => $terms['form']['reason'],
            'lines' => [['purchase_line_id' => $quote['private']['line'], 'quantity' => $terms['form']['quantity']]],
        ], requestId: PurchaseReturnMatch::id($who->company->id, $key));
        $posted = app(PostPurchaseReturnAction::class)->execute($draft, $who->actor);
        $position = $posted->purchase?->payablePosition();
        if (self::snapshot($posted->vendor_snapshot) !== $quote['private']['vendor_snapshot']
            || self::snapshot($posted->company_snapshot) !== $quote['private']['company_snapshot']
            || ! $position || ! $position->rawPosition->isEqualTo($terms['outstanding_after'])
            || ! $position->basePosition->isEqualTo($terms['outstanding_after'])
            || $posted->lines->sole()->inventory_value_removed_base !== $quote['private']['removed']) {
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
            return PurchaseReturnMatch::verify($who, $terms, $record, $key);
        } catch (InvalidArgumentException|InvalidInventoryMovementException|InvalidQuantityException|MathException|ModelNotFoundException) {
            throw AssistantFault::unavailable();
        }
    }
}
