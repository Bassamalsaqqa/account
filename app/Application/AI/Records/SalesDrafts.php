<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Domain\Money\ValueObjects\MoneyAmount;
use App\Domain\Sales\Calculators\SalesDocumentTotalsCalculator;
use App\Domain\Sales\Calculators\SalesLineCalculationInput;
use App\Domain\Sales\Calculators\SalesLineCalculator;
use App\Exceptions\NoActiveCompanyException;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyLanguage;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Sales\SalesDocumentRules;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SalesDrafts implements DocumentRecord
{
    private const ACTIONS = ['sale.draft' => 'sales.invoice', 'quotation.draft' => 'sales.quote'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true) || ! in_array('customers.view', $permissions, true)
            || (! $viewOnly && ($who->company->base_currency_code !== 'ILS' || array_diff(['ai.assistant.use', 'ai.sales.use'], $permissions)))) {
            return [];
        }
        $actions = [];
        foreach (self::ACTIONS as $action => $prefix) {
            if (in_array($prefix.'.view', $permissions, true) && ($viewOnly || in_array($prefix.'.create', $permissions, true))) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /** @return list<string> */
    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): array
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel()) {
            throw new AuthorizationException;
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($who->company, $who->actor);
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }

        return $permissions;
    }

    /**
     * @param  array<string,mixed>  $form
     * @param  list<int>  $reselect
     * @param  array<string,array{string,string}>  $handoff  Previously sealed selection, never from the wire.
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form, array $handoff = [], array $reselect = []): array
    {
        $permissions = $this->authorize($who, $action);
        $company = Company::whereKey($who->company->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $company || $company->base_currency_code !== 'ILS') {
            throw new AuthorizationException;
        }
        $sale = $action === 'sale.draft';
        $date = now($company->timezone)->toDateString();
        $form = SalesDraftForm::normalize($form, $sale, $date);
        $locale = $form['document_locale'];
        $rules = app(SalesDocumentRules::class);
        $fx = BigDecimal::one();
        $language = CompanyLanguage::where('company_id', $company->id)->where('locale', $locale)->lockForUpdate()->first();
        if (! $language?->enabled || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }
        $rules->header($company, 'ILS', $fx, $date, $locale);
        $catalogue = new SalesDraftCatalogue($company->id);
        // Changed fields must resolve normally, including barcode and ambiguity checks.
        // A recreated selector is catalogue input even if it exactly matches
        // the displayed name of the product previously chosen at that index.
        foreach ($reselect as $index) {
            unset($handoff['product'.$index]);
        }
        $pins = [];
        $selection = static function (string $key, ?string $label) use ($handoff, &$pins): ?string {
            if (isset($handoff[$key]) && $handoff[$key][0] === $label) {
                $pins[$key] = $handoff[$key];

                return $pins[$key][1];
            }

            return null;
        };
        $customer = $catalogue->customer($form['customer'], $selection('customer', $form['customer']));
        $warehouse = $sale ? $catalogue->warehouse($form['warehouse'], $selection('warehouse', $form['warehouse'])) : null;
        $terms = ['form' => $form, 'customer' => self::named($customer, $locale),
            'warehouse' => $warehouse ? self::named($warehouse, $locale) : null,
            'issue_date' => $date, 'currency' => 'ILS', 'lines' => []];
        $data = ['customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'issue_date' => $date, 'document_locale' => $locale, 'lines' => []]
            + ($sale ? ['warehouse_id' => $warehouse->id, 'due_date' => $form['due_date']]
                : ['expiry_date' => $form['expiry_date'], 'include_product_images' => false]);
        $dependencies = [$company, $language, $customer, $warehouse];
        $results = [];
        $ratios = [];
        try {
            foreach ($form['lines'] as $i => $line) {
                $quantity = $rules->quantity($line['quantity']);
                [$product, $mapping, $unit, $barcode] = $catalogue->item($line['product'], $line['unit_code'], $quantity, $selection('product'.$i, $line['product']));
                $tax = $catalogue->tax($line['tax_code']);
                array_push($dependencies, $product, $mapping, $unit, $barcode, $tax);
                $ratios[] = (string) $mapping->conversion_to_base;
                $manual = $line['unit_price'] !== null;
                if ($manual && ! in_array('sales.invoice.change_price', $permissions, true)) {
                    throw new AuthorizationException;
                }
                $price = $manual ? BigDecimal::of($line['unit_price']) : $rules->suggestedPrice($product, $mapping, $fx);
                if ($price === null) {
                    throw new InvalidArgumentException;
                }
                $rules->price($product, $mapping, $who->actor, $fx, $price);
                $result = app(SalesLineCalculator::class)->calculate(new SalesLineCalculationInput(
                    quantity: $line['quantity'], unitPrice: $price, taxRate: $tax?->rate,
                    taxInclusive: $tax?->calculation === TaxRate::CALC_INCLUSIVE,
                ));
                $results[] = $result;
                $item = self::named($product, $locale);
                $terms['lines'][] = ['product' => $item, 'unit' => self::named($unit, $locale),
                    'quantity' => $line['quantity'], 'unit_price' => self::money($price), 'basis' => $manual ? 'manual' : 'catalogue',
                    'tax' => $tax ? ['code' => $tax->code, 'rate' => $tax->rate, 'calculation' => $tax->calculation] : null,
                    'tax_amount' => self::money($result->tax), 'total' => self::money($result->total)];
                $data['lines'][] = ['product_id' => $product->id, 'product_unit_id' => $mapping->id,
                    'item_description' => $item['label'], 'quantity' => $line['quantity'],
                    'unit_price' => self::money($price), 'tax_rate_id' => $tax?->id];
            }
            $totals = app(SalesDocumentTotalsCalculator::class)->calculate($results, $fx);
            $terms += ['subtotal' => self::money($totals->subtotalCurrency), 'tax_amount' => self::money($totals->taxTotalCurrency),
                'total' => self::money($totals->grandTotalCurrency)];
        } catch (InvalidQuantityException|InvalidUnitConversionException|InvalidMoneyException|MathException) {
            throw new InvalidArgumentException;
        }

        // Bind snapshot and catalogue changes, including values invisible after currency rounding.
        $versions = array_map(static fn (?Model $model) => $model?->getRawOriginal(), $dependencies);

        return ['action' => $action, 'terms' => $terms, 'private' => [
            ...($pins ? ['handoff' => $pins] : []),
            'data' => $data, 'ratios' => $ratios,
            'dependencies' => hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR))]];
    }

    /** @return array{id:string,label:string} */
    private static function named(Model $model, string $locale): array
    {
        $name = SaleCandidates::named($model, $locale);
        if (! Str::isUlid($name['id'])) {
            throw new InvalidArgumentException;
        }

        return $name;
    }

    private static function money(BigDecimal $amount): string
    {
        return (string) MoneyAmount::from($amount)->getAmount()->toScale(2);
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:?string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! is_string($quote['action'] ?? null) || ! is_array($quote['terms']['form'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $fresh = $this->prepare($who, $quote['action'], $quote['terms']['form'],
            $quote['private']['handoff'] ?? []);
        if ($quote !== $fresh) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $company = Company::whereKey($who->company->id)->lockForUpdate()->firstOrFail();
        $data = $fresh['private']['data'];
        $document = $quote['action'] === 'sale.draft'
            ? app(CreateSalesInvoiceDraftAction::class)->execute($company, $who->actor, $data)
            : app(CreateQuotationAction::class)->execute($company, $who->actor, $data);
        $number = $document instanceof Quotation ? SaleCandidates::label($document->quotation_number, 64) : null;

        return ['id' => $document->public_id, 'number' => $number];
    }

    /** Keep internal catalogue identities and exact conversion out of the public receipt.
     *
     * @param  array<string,mixed>  $quote
     * @return list<array<string,mixed>>
     */
    public static function receiptEvidence(array $quote): array
    {
        $lines = [];
        foreach ($quote['private']['data']['lines'] as $i => $line) {
            $lines[] = ['mapping' => $line['product_unit_id'], 'tax' => $line['tax_rate_id'],
                'ratio' => $quote['private']['ratios'][$i]];
        }

        return $lines;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<mixed>  $evidence
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string
    {
        $this->authorize($who, $action, true);
        if (! is_string($record['id'] ?? null) || ! Str::isUlid($record['id']) || ! array_key_exists('number', $record)) {
            throw new InvalidArgumentException;
        }
        $query = $action === 'sale.draft' ? SalesInvoice::query() : Quotation::query();
        $document = $query->where('company_id', $who->company->id)->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $document && $action === 'sale.draft' && $record['number'] === null) {
            $events = AuditEvent::where('company_id', $who->company->id)->where('event_key', 'sales_invoice.draft_deleted')
                ->where('before_json->public_id', $record['id'])->limit(2)->lockForUpdate()->get();
            $event = $events->first();
            if ($event && $events->count() === 1 && $event->subject_type === SalesInvoice::class
                && $event->actor_user_id && $event->subject_id && ($event->before_json['public_id'] ?? null) === $record['id']
                && ! SalesInvoice::where('company_id', $who->company->id)->whereKey($event->subject_id)->lockForUpdate()->first()) {
                return 'removed';
            }
        }
        if (! $document || $document->created_by !== $who->actor->id || $document->public_id !== $record['id']
            || ($document instanceof Quotation ? $document->quotation_number : null) !== $record['number']) {
            throw new AuthorizationException;
        }
        if ($document->status !== 'draft') {
            return $document instanceof SalesInvoice
                ? match ($document->status) {
                    'posted' => 'posted',
                    'void' => 'cancelled',
                    default => throw new InvalidArgumentException,
                }
            : match ($document->status) {
                'sent', 'accepted', 'rejected', 'converted', 'expired' => $document->status,
                default => throw new InvalidArgumentException,
            };
        }

        if (! array_is_list($evidence) || count($evidence) !== count($terms['lines']) || ! array_all($evidence, static fn (mixed $line): bool => is_array($line))) {
            // Older receipts do not prove the original base quantity.
            return 'unverified';
        }

        return SalesDraftMatch::matches($document, $terms, $evidence) ? 'draft' : 'changed';
    }
}
