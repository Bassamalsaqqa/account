<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Sales\ConvertQuotationToInvoiceAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Domain\Sales\Calculators\SalesDocumentTotalsCalculator;
use App\Domain\Sales\Calculators\SalesLineCalculationInput;
use App\Domain\Sales\Calculators\SalesLineCalculator;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\CompanyInventorySettings;
use App\Models\CompanyLanguage;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Sales\SalesDocumentRules;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class QuotationConversion
{
    private const string ACTION = 'quotation.convert';

    /** @var list<string> */
    private const array VIEW_GRANTS = [
        'customers.view',
        'sales.quote.view',
        'sales.invoice.view',
    ];

    /** @var list<string> */
    private const array WORK_GRANTS = [
        'ai.assistant.use',
        'ai.sales.use',
        'customers.view',
        'sales.quote.view',
        'sales.quote.convert',
        'sales.invoice.view',
        'sales.invoice.create',
    ];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        $required = $viewOnly ? self::VIEW_GRANTS : self::WORK_GRANTS;
        if (! in_array($who->channel, ['web', 'native'], true)
            || (! $viewOnly && $who->company->base_currency_code !== 'ILS')
            || array_diff($required, $permissions)) {
            return [];
        }

        return [self::ACTION];
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{quotation_number:string,warehouse:?string}
     */
    public static function normalize(array $form): array
    {
        $keys = ['quotation_number', 'warehouse'];
        if (count($form) !== count($keys) || array_diff($keys, array_keys($form))) {
            throw new InvalidArgumentException;
        }

        return [
            'quotation_number' => self::text($form['quotation_number'], 64),
            'warehouse' => $form['warehouse'] === null ? null : self::text($form['warehouse'], 200),
        ];
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if ($action !== self::ACTION) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = Company::whereKey($who->company->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $company || (! $viewOnly && $company->base_currency_code !== 'ILS')) {
            throw new AuthorizationException;
        }
        $membership = CompanyUser::where('company_id', $company->id)
            ->where('user_id', $who->actor->id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();
        if (! $membership) {
            throw new AuthorizationException;
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($company, $who->actor);
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }

        return $company;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = self::normalize($form);

        $matches = Quotation::where('company_id', $company->id)
            ->where('quotation_number', '=', $form['quotation_number'])
            ->limit(2)
            ->lockForUpdate()
            ->get();
        $quotation = $matches->first();
        if (! $quotation || $matches->count() !== 1
            || (int) $quotation->company_id !== (int) $company->id
            || $quotation->quotation_number !== $form['quotation_number']
            || ! Str::isUlid($quotation->public_id)) {
            throw new InvalidArgumentException;
        }

        if ($quotation->status !== Quotation::STATUS_ACCEPTED
            || $quotation->converted_to_invoice_id !== null
            || $quotation->converted_at !== null
            || SalesInvoice::withoutGlobalScopes()->where('quotation_id', $quotation->id)->lockForUpdate()->exists()) {
            throw new InvalidArgumentException;
        }

        $quoteLines = $quotation->lines()->lockForUpdate()->get();
        if ($quoteLines->isEmpty() || $quoteLines->count() > 12) {
            throw new InvalidArgumentException;
        }

        $customer = Customer::where('company_id', $company->id)
            ->whereKey($quotation->customer_id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();
        if (! $customer || ! Str::isUlid($customer->public_id)) {
            throw new InvalidArgumentException;
        }

        $inventorySettings = CompanyInventorySettings::where('company_id', $company->id)
            ->lockForUpdate()
            ->first();
        $warehouse = (new SalesDraftCatalogue($company->id))->warehouse($form['warehouse']);
        if (! Str::isUlid($warehouse->public_id)) {
            throw new InvalidArgumentException;
        }

        $locale = $quotation->document_locale;
        if (! in_array($locale, ['ar', 'en'], true)) {
            throw new InvalidArgumentException;
        }
        $language = CompanyLanguage::where('company_id', $company->id)
            ->where('locale', $locale)
            ->lockForUpdate()
            ->first();
        if (! $language?->enabled) {
            throw new InvalidArgumentException;
        }

        if ($quotation->currency_code !== 'ILS'
            || $quotation->currency_minor_units !== 2
            || ! self::isOne($quotation->exchange_rate, 10)
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }

        if ($quotation->pricing_tier !== 'regular'
            || (bool) $quotation->include_product_images
            || $quotation->notes !== null
            || $quotation->terms !== null
            || ! self::hasNoHeaderDiscount($quotation)
            || ! is_array($quotation->customer_snapshot)
            || ! is_array($quotation->company_snapshot)) {
            throw new InvalidArgumentException;
        }

        $rules = app(SalesDocumentRules::class);
        $today = Carbon::today($company->timezone);
        $issueDate = $today->toDateString();
        $dueDate = $today->copy()->addDays(30)->toDateString();
        $rules->header($company, 'ILS', BigDecimal::one(), $issueDate, $locale);

        $quoteIssueDate = $quotation->getRawOriginal('issue_date');
        $quoteExpiryDate = $quotation->getRawOriginal('expiry_date');
        if (! is_string($quoteIssueDate)) {
            throw new InvalidArgumentException;
        }
        $rules->date($quoteIssueDate);
        if ($quoteExpiryDate !== null) {
            if (! is_string($quoteExpiryDate)) {
                throw new InvalidArgumentException;
            }
            $rules->date($quoteExpiryDate);
            if ($quoteExpiryDate < $issueDate || $quoteExpiryDate < $quoteIssueDate) {
                throw new InvalidArgumentException;
            }
        }

        $rawCustomerLabel = ($quotation->customer_snapshot['name_'.$locale] ?? null)
            ?: (($quotation->customer_snapshot['name_ar'] ?? null) ?: ($quotation->customer_snapshot['name_en'] ?? null));
        $customerLabel = SaleCandidates::label(is_string($rawCustomerLabel) ? $rawCustomerLabel : null);

        $dependencies = [$company, $language, $customer, $inventorySettings, $warehouse, $quotation];
        $termLines = [];
        $privateLines = [];
        $results = [];

        try {
            foreach ($quoteLines as $index => $line) {
                /** @var QuotationLine $line */
                if ((int) $line->company_id !== (int) $company->id
                    || (int) $line->quotation_id !== (int) $quotation->id
                    || (int) $line->line_number !== $index + 1
                    || $line->product_id === null
                    || $line->product_unit_id === null
                    || $line->discount_type !== null
                    || ! self::zeroDecimal($line->discount_value)
                    || ! self::zeroDecimal($line->manual_discount_amount ?? '0')
                    || ! self::zeroDecimal($line->allocated_document_discount ?? '0')
                    || ! self::zeroDecimal($line->line_discount)) {
                    throw new InvalidArgumentException;
                }

                $qtyString = self::quantityString($line->quantity);
                $quantity = $rules->quantity($qtyString);
                $unitPrice = self::exactDecimal($line->unit_price, 6);
                if ($unitPrice->isNegative()) {
                    throw new InvalidArgumentException;
                }
                $unitPriceString = self::money($unitPrice);

                $product = Product::where('company_id', $company->id)
                    ->whereKey($line->product_id)
                    ->where('active', true)
                    ->lockForUpdate()
                    ->first();
                if (! $product || ! Str::isUlid($product->public_id)) {
                    throw new InvalidArgumentException;
                }

                $mapping = ProductUnit::where('company_id', $company->id)
                    ->where('product_id', $product->id)
                    ->whereKey($line->product_unit_id)
                    ->where('active', true)
                    ->lockForUpdate()
                    ->first();
                if (! $mapping) {
                    throw new InvalidArgumentException;
                }

                $unit = Unit::where('company_id', $company->id)
                    ->whereKey($mapping->unit_id)
                    ->where('active', true)
                    ->lockForUpdate()
                    ->first();
                if (! $unit || ! Str::isUlid($unit->public_id)) {
                    throw new InvalidArgumentException;
                }

                $resolvedMapping = $rules->selectedUnit($product, (int) $mapping->id, $quantity);
                if ((int) $resolvedMapping->id !== (int) $mapping->id || (int) $resolvedMapping->unit_id !== (int) $unit->id) {
                    throw new InvalidArgumentException;
                }

                $ratio = self::exactDecimal($line->unit_conversion_ratio, 6);
                $mappingRatio = self::exactDecimal($mapping->conversion_to_base, 6);
                $qtyBase = self::exactDecimal($line->quantity_base, 6);
                if (! $ratio->isPositive() || ! $ratio->isEqualTo($mappingRatio)
                    || ! $qtyBase->isEqualTo($quantity->toBigDecimal()->multipliedBy($ratio)->toScale(6, RoundingMode::UNNECESSARY))) {
                    throw new InvalidArgumentException;
                }

                $tax = null;
                $taxTerm = null;
                if ($line->tax_rate_id !== null) {
                    $tax = TaxRate::where('company_id', $company->id)
                        ->whereKey($line->tax_rate_id)
                        ->where('active', true)
                        ->lockForUpdate()
                        ->first();
                    if (! $tax || ! in_array($tax->calculation, [TaxRate::CALC_INCLUSIVE, TaxRate::CALC_EXCLUSIVE], true)
                        || $line->tax_rate_snapshot === null) {
                        throw new InvalidArgumentException;
                    }
                    $snapshotRate = self::exactDecimal($line->tax_rate_snapshot, 6);
                    $currentRate = self::exactDecimal($tax->rate, 6);
                    if (! $snapshotRate->isEqualTo($currentRate)
                        || ($tax->calculation === TaxRate::CALC_INCLUSIVE) !== (bool) $line->tax_inclusive) {
                        throw new InvalidArgumentException;
                    }
                    $taxTerm = [
                        'code' => SaleCandidates::label($tax->code, 32),
                        'rate' => (string) $snapshotRate->toScale(6),
                        'calculation' => $tax->calculation,
                    ];
                } elseif ($line->tax_rate_snapshot !== null || (bool) $line->tax_inclusive
                    || ! self::zeroDecimal($line->line_tax)) {
                    throw new InvalidArgumentException;
                }

                $result = app(SalesLineCalculator::class)->calculate(new SalesLineCalculationInput(
                    quantity: $qtyString,
                    unitPrice: $unitPriceString,
                    taxRate: $taxTerm ? $taxTerm['rate'] : null,
                    taxInclusive: (bool) $line->tax_inclusive,
                    currencyMinorUnits: 2,
                    exchangeRate: BigDecimal::one(),
                    baseCurrencyMinorUnits: 2,
                ));

                if (! self::exactDecimal($line->line_subtotal, 6)->isEqualTo($result->subtotal)
                    || ! self::exactDecimal($line->line_discount, 6)->isEqualTo($result->discount)
                    || ! self::exactDecimal($line->line_tax, 6)->isEqualTo($result->tax)
                    || ! self::exactDecimal($line->line_total, 6)->isEqualTo($result->total)
                    || ! self::exactDecimal($line->line_total_base, 6)->isEqualTo($result->totalBase)) {
                    throw new InvalidArgumentException;
                }

                $productLabel = SaleCandidates::label($line->item_description);
                $rawUnitLabel = $line->{'unit_name_'.$locale} ?: ($line->unit_name_ar ?: $line->unit_name_en);
                $unitLabel = SaleCandidates::label($rawUnitLabel);

                array_push($dependencies, $line, $product, $mapping, $unit, $tax);
                $results[] = $result;
                $termLines[] = [
                    'product' => ['id' => $product->public_id, 'label' => $productLabel],
                    'unit' => ['id' => $unit->public_id, 'label' => $unitLabel],
                    'quantity' => $qtyString,
                    'unit_price' => $unitPriceString,
                    'basis' => 'quotation',
                    'tax' => $taxTerm,
                    'tax_amount' => self::money($result->tax),
                    'total' => self::money($result->total),
                ];
                $privateLines[] = [
                    'product_id' => $product->id,
                    'product_unit_id' => $mapping->id,
                    'tax_rate_id' => $tax?->id,
                    'tax_rate_snapshot' => $taxTerm ? $taxTerm['rate'] : null,
                    'tax_inclusive' => (bool) $line->tax_inclusive,
                    'ratio' => (string) $ratio->toScale(6),
                    'quantity_base' => (string) $qtyBase->toScale(6),
                    'unit_name_ar' => $line->unit_name_ar,
                    'unit_name_en' => $line->unit_name_en,
                    'product_sku' => $line->product_sku,
                    'product_name_ar' => $line->product_name_ar,
                    'product_name_en' => $line->product_name_en,
                ];
            }

            $totals = app(SalesDocumentTotalsCalculator::class)->calculate($results, BigDecimal::one());
            foreach ([
                'subtotal_base' => $totals->subtotalBase,
                'discount_total_base' => $totals->discountTotalBase,
                'tax_total_base' => $totals->taxTotalBase,
                'grand_total_base' => $totals->grandTotalBase,
                'subtotal_currency' => $totals->subtotalCurrency,
                'discount_total_currency' => $totals->discountTotalCurrency,
                'tax_total_currency' => $totals->taxTotalCurrency,
                'grand_total_currency' => $totals->grandTotalCurrency,
            ] as $field => $expected) {
                if (! self::exactDecimal($quotation->getAttribute($field), 6)->isEqualTo($expected)) {
                    throw new InvalidArgumentException;
                }
            }

            $terms = [
                'form' => $form,
                'source' => [
                    'id' => $quotation->public_id,
                    'issue_date' => $quoteIssueDate,
                    'expiry_date' => $quoteExpiryDate,
                ],
                'customer' => ['id' => $customer->public_id, 'label' => $customerLabel],
                'warehouse' => SaleCandidates::named($warehouse, $locale),
                'document_locale' => $locale,
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'currency' => 'ILS',
                'lines' => $termLines,
                'subtotal' => self::money($totals->subtotalCurrency),
                'tax_amount' => self::money($totals->taxTotalCurrency),
                'total' => self::money($totals->grandTotalCurrency),
            ];
        } catch (InvalidQuantityException|InvalidUnitConversionException|InvalidMoneyException|MathException|ModelNotFoundException) {
            throw new InvalidArgumentException;
        }

        // Bind snapshot and dependency changes, including values invisible after display formatting.
        $versions = array_map(static fn (?Model $model) => $model?->getRawOriginal(), $dependencies);

        return [
            'action' => self::ACTION,
            'terms' => $terms,
            'private' => [
                'quotation_id' => $quotation->id,
                'warehouse_id' => $warehouse->id,
                'lines' => $privateLines,
                'customer_snapshot' => $quotation->customer_snapshot,
                'company_snapshot' => $quotation->company_snapshot,
                'dependencies' => hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR)),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:null}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! is_string($quote['action'] ?? null) || ! is_array($quote['terms']['form'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $fresh = $this->prepare($who, $quote['action'], $quote['terms']['form']);
        if ($quote !== $fresh) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);

        $private = $fresh['private'];
        $quotation = Quotation::where('company_id', $who->company->id)
            ->where('public_id', $fresh['terms']['source']['id'])
            ->whereKey($private['quotation_id'])
            ->lockForUpdate()
            ->firstOrFail();

        $invoice = app(ConvertQuotationToInvoiceAction::class)->execute(
            $quotation,
            $who->actor,
            (int) $private['warehouse_id'],
        );

        if ($invoice->invoice_number !== null
            || $invoice->posting_batch_id !== null
            || (int) $invoice->warehouse_id !== (int) $private['warehouse_id']
            || (int) $invoice->quotation_id !== (int) $quotation->id
            || (int) $invoice->company_id !== (int) $who->company->id) {
            throw new InvalidArgumentException;
        }

        $record = ['id' => $invoice->public_id, 'number' => null];
        if ($this->lifecycle($who, $quote['action'], $fresh['terms'], $record) !== 'draft') {
            throw new InvalidArgumentException;
        }

        $invoiceLines = $invoice->lines()->orderBy('line_number')->lockForUpdate()->get();
        if ($invoiceLines->count() !== count($private['lines'])) {
            throw new InvalidArgumentException;
        }
        foreach ($invoiceLines as $index => $line) {
            $expected = $private['lines'][$index];
            if ((int) $line->line_number !== $index + 1
                || (int) $line->product_id !== (int) $expected['product_id']
                || (int) $line->product_unit_id !== (int) $expected['product_unit_id']
                || $line->tax_rate_id !== $expected['tax_rate_id']
                || ($expected['tax_rate_snapshot'] === null
                    ? $line->tax_rate_snapshot !== null
                    : ($line->tax_rate_snapshot === null || ! self::exactDecimal($line->tax_rate_snapshot, 6)->isEqualTo($expected['tax_rate_snapshot'])))
                || (bool) $line->tax_inclusive !== $expected['tax_inclusive']
                || $line->unit_name_ar !== $expected['unit_name_ar']
                || $line->unit_name_en !== $expected['unit_name_en']
                || $line->product_sku !== $expected['product_sku']
                || $line->product_name_ar !== $expected['product_name_ar']
                || $line->product_name_en !== $expected['product_name_en']
                || $line->stock_movement_id !== null
                || $line->sales_tax_account_id !== null
                || ! self::zeroDecimal($line->cogs_total_base)
                || ! self::zeroDecimal($line->cogs_unit_base)
                || ! self::exactDecimal($line->unit_conversion_ratio, 6)->isEqualTo($expected['ratio'])
                || ! self::exactDecimal($line->quantity_base, 6)->isEqualTo($expected['quantity_base'])) {
                throw new InvalidArgumentException;
            }
        }

        if ($invoice->customer_snapshot !== $private['customer_snapshot']
            || $invoice->company_snapshot !== $private['company_snapshot']) {
            throw new InvalidArgumentException;
        }

        return $record;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record): string
    {
        $company = $this->authorize($who, $action, true);
        if (! is_string($record['id'] ?? null) || ! Str::isUlid($record['id']) || ! array_key_exists('number', $record)) {
            throw new InvalidArgumentException;
        }
        $invoice = SalesInvoice::where('company_id', $company->id)
            ->where('created_by', $who->actor->id)
            ->where('public_id', $record['id'])
            ->lockForUpdate()
            ->first();
        if (! $invoice || $invoice->public_id !== $record['id'] || $record['number'] !== null || $invoice->quotation_id === null) {
            throw new AuthorizationException;
        }

        $quotation = Quotation::where('company_id', $company->id)
            ->whereKey($invoice->quotation_id)
            ->lockForUpdate()
            ->first();
        if (! $quotation
            || $quotation->public_id !== ($terms['source']['id'] ?? null)
            || $quotation->quotation_number !== ($terms['form']['quotation_number'] ?? null)) {
            throw new AuthorizationException;
        }

        if (! QuotationConversionMatch::provenanceMatches($invoice, $quotation, $terms)) {
            return 'changed';
        }

        if ($invoice->status !== SalesInvoice::STATUS_DRAFT) {
            return match ($invoice->status) {
                SalesInvoice::STATUS_POSTED => 'posted',
                SalesInvoice::STATUS_VOID => 'cancelled',
                default => throw new InvalidArgumentException,
            };
        }

        return QuotationConversionMatch::matches($invoice, $quotation, $terms) ? 'draft' : 'changed';
    }

    /** @internal */
    public static function hasNoHeaderDiscount(Quotation|SalesInvoice $document): bool
    {
        return $document->discount_type === null
            && self::zeroDecimal($document->discount_value)
            && $document->discount_basis === 'subtotal'
            && (($document->discount_scope === 'line' && $document->discount_calculation_version === 1)
                || ($document->discount_scope === 'document' && $document->discount_calculation_version === 2));
    }

    /** @internal */
    public static function exactDecimal(mixed $value, int $maxScale): BigDecimal
    {
        if (! is_string($value) && ! is_int($value) && ! ($value instanceof BigDecimal)) {
            throw new InvalidArgumentException;
        }
        $text = (string) $value;
        if (! preg_match('/\A-?(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,'.$maxScale.'})?\z/', $text)) {
            throw new InvalidArgumentException;
        }

        return BigDecimal::of($text);
    }

    /** @internal */
    public static function zeroDecimal(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        try {
            return self::exactDecimal($value, 6)->isZero();
        } catch (InvalidArgumentException|MathException) {
            return false;
        }
    }

    /** @internal */
    public static function isOne(mixed $value, int $maxScale): bool
    {
        if ($value === null) {
            return false;
        }
        try {
            return self::exactDecimal($value, $maxScale)->isEqualTo(1);
        } catch (InvalidArgumentException|MathException) {
            return false;
        }
    }

    private static function quantityString(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value) && ! ($value instanceof BigDecimal)) {
            throw new InvalidArgumentException;
        }
        $raw = (string) $value;
        if (! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?\z/', $raw)) {
            throw new InvalidArgumentException;
        }
        $trimmed = str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
        if (! preg_match('/[1-9]/', $trimmed)) {
            throw new InvalidArgumentException;
        }

        return $trimmed;
    }

    private static function money(BigDecimal $amount): string
    {
        if ($amount->isNegative()) {
            throw new InvalidArgumentException;
        }

        return (string) $amount->toScale(2, RoundingMode::UNNECESSARY);
    }

    private static function text(mixed $value, int $limit): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException;
        }

        return (string) preg_replace('/\A\s+|\s+\z/u', '', SaleCandidates::label($value, $limit));
    }
}
