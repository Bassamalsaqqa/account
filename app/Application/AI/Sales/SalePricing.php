<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use App\Application\Commands\StockAvailabilityQuery;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Inventory\Exceptions\InsufficientStockException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Sales\Calculators\SalesLineCalculationInput;
use App\Domain\Sales\Calculators\SalesLineCalculator;
use App\Models\Company;
use App\Models\CompanyLanguage;
use App\Models\CompanyMobileSetting;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\LedgerAccount;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory\FefoAllocationService;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\MoneyAccountLedger;
use App\Services\Money\MoneyValues;
use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesDocumentRules;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SalePricing
{
    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function build(Company $company, User $actor, array $input, bool $refresh = false): array
    {
        $guard = app(SalesActorGuard::class);
        foreach (['sales.invoice.view', 'sales.invoice.create', 'sales.invoice.post', 'money.receipt.create', 'money.receipt.allocate'] as $right) {
            $company = $guard->lockAndAuthorize($company->id, $actor, $right);
        }
        $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        if ($company->base_currency_code !== 'ILS' || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException('This sale requires a two-place ILS base currency.');
        }
        $scope = [$company->public_id, $actor->public_id];
        if (isset($input['scope']) && $input['scope'] !== $scope) {
            throw new StaleQuote;
        }
        $input['scope'] = $scope;
        $match = app(SaleCandidates::class)->resolve($company, $input);
        if (isset($match['choice'])) {
            return $match;
        }
        $input = $match['input'];
        $records = $match['resolved'];
        $customer = $records['customer'];
        $warehouse = $records['warehouse'];
        $account = $records['cash_account'];
        $walkIn = CompanyMobileSetting::where('company_id', $company->id)->lockForUpdate()->value('walk_in_customer_id');
        if ($walkIn !== null && (int) $walkIn === (int) $customer->id) {
            throw new InvalidArgumentException('A partial payment requires a named customer.');
        }
        $date = now($company->timezone)->toDateString();
        $locale = $input['locale'];
        $documentLocale = $customer->preferred_locale ?? $company->default_locale;
        CompanyLanguage::where('company_id', $company->id)->where('locale', $documentLocale)->where('enabled', true)->lockForUpdate()->firstOrFail();
        $rules = app(SalesDocumentRules::class);
        $rules->header($company, 'ILS', BigDecimal::one(), $date, $documentLocale);
        $ledger = LedgerAccount::where('company_id', $company->id)->lockForUpdate()->findOrFail($account->ledger_account_id);
        LedgerAccount::where('company_id', $company->id)->lockForUpdate()->findOrFail($ledger->parent_id);
        app(MoneyAccountLedger::class)->validate($account, true);
        $history = app(ReportingGuard::class)->allows($company, ['reports.sales.view', 'sales.invoice.view'], $actor)
            && $actor->hasPermissionTo('sales.invoice.change_price');
        $total = BigDecimal::zero();
        $lines = $details = $requirements = [];
        // Reuse only within this build. Every revision and approval locks and reads afresh.
        if (! array_is_list($input['lines'])) {
            throw new InvalidArgumentException('Ordered sale lines required.');
        }
        $prior = $requests = [];
        foreach ($input['lines'] as $index => $line) {
            $requests[] = ['product' => (int) $records['product'.$index]->id, 'unit' => (int) $records['unit'.$index]->id,
                'quantity' => $rules->quantity($line['quantity'])];
        }
        $selections = app(UnitConversionService::class)->resolveQuoteUnits($company->id, $requests);
        foreach ($input['lines'] as $index => $line) {
            $product = $records['product'.$index];
            $unit = $records['unit'.$index];
            $quantity = $requests[$index]['quantity'];
            $selected = $selections[$index];
            $conversion = BigDecimal::of($selected->conversion_to_base)->strippedOfTrailingZeros();
            $base = $quantity->toBigDecimal()->multipliedBy($conversion)->strippedOfTrailingZeros();
            if ($base->getScale() > 6 || $base->isGreaterThan('99999999999999.999999')) {
                throw new InvalidArgumentException('The converted quantity cannot be represented exactly.');
            }
            $requirements[] = ['product' => $product, 'quantity_base' => $base];
            $catalogue = $rules->suggestedPrice($product, $selected, BigDecimal::one());
            $exact = $selected->default_sale_price_base ?? ($product->default_sale_price_base !== null
                ? $conversion->multipliedBy($product->default_sale_price_base) : null);
            if ($exact !== null && ! $catalogue?->isEqualTo($exact)) {
                throw new InvalidArgumentException('Catalogue price exceeds the review precision.');
            }
            if ($history && ! array_key_exists($selected->id, $prior)) {
                $prior[$selected->id] = $this->previousPrice($customer, $selected, $unit, $date, $locale);
            }
            $source = $prior[$selected->id] ?? null;
            $sourceId = $source['line_id'] ?? null;
            unset($source['line_id']);
            $basis = $line['basis'];
            if ($refresh && $basis['kind'] === 'selected_prior' && ($source === null || $line['source_id'] !== $sourceId)) {
                // An obsolete selection cannot authorize a different invoice's price.
                $input['lines'][$index]['basis'] = $basis = ['kind' => 'catalogue'];
                unset($input['lines'][$index]['source_id']);
            }
            if ($basis['kind'] !== 'catalogue') {
                $guard->lockAndAuthorize($company->id, $actor, 'sales.invoice.change_price');
            }
            if ($basis['kind'] === 'selected_prior' && ($source === null || $line['source_id'] !== $sourceId)) {
                throw new StaleQuote;
            }
            $price = match ($basis['kind']) {
                'catalogue' => $catalogue ?? throw new InvalidArgumentException('Missing catalogue price.'),
                'selected_prior' => BigDecimal::of($source['unit_price']),
                'manual' => BigDecimal::of($line['price']),
                default => throw new StaleQuote,
            };
            $rules->price($product, $selected, $actor, BigDecimal::one(), $price);
            $amount = app(SalesLineCalculator::class)->calculate(new SalesLineCalculationInput($line['quantity'], $price));
            $total = $total->plus($amount->total);
            $card = ['line_ref' => $line['line_ref'], 'product' => SaleCandidates::named($product, $locale),
                'unit' => SaleCandidates::named($unit, $locale), 'conversion' => (string) $conversion,
                'quantity' => (string) $quantity->toBigDecimal()->strippedOfTrailingZeros(), 'unit_price' => $this->money($price),
                'basis' => $basis, 'discount' => '0.00', 'tax_rate' => '0', 'tax_inclusive' => false,
                'tax' => '0.00', 'line_total' => $this->money($amount->total)];
            if ($basis['kind'] === 'selected_prior') {
                $card['basis']['source'] = $source;
            } elseif ($source !== null && ! $price->isEqualTo($source['unit_price'])) {
                $input['lines'][$index]['token'] ??= SaleCandidates::token();
                $card['offer'] = ['choice_ref' => $input['lines'][$index]['token'], 'source' => $source];
            }
            $lines[] = $card;
            $details[] = ['product_id' => $product->id, 'product_unit_id' => $selected->id,
                'track_stock' => $product->track_stock, 'track_expiry' => $product->track_expiry, 'tax_rate_id' => null, 'catalogue' => (string) $catalogue, 'source_id' => $sourceId];
        }

        $cash = MoneyValues::amount($input['cash'], 'ILS');
        if (! $cash->isLessThan($total)) {
            throw new InvalidArgumentException('Cash received must be less than the sale total.');
        }
        $ids = array_column($details, 'product_id');
        $balances = InventoryBalance::where('company_id', $company->id)->where('warehouse_id', $warehouse->id)
            ->whereIn('product_id', $ids)->orderBy('product_id')->lockForUpdate()->get();
        $stock = app(StockAvailabilityQuery::class)->check($company, $warehouse, $requirements, $date);
        if ($stock['blockers']) {
            throw new InvalidArgumentException('Insufficient available stock.');
        }
        $products = collect($requirements)->pluck('product')->keyBy('id');
        $locked = $balances->keyBy('product_id');
        foreach ($stock['products'] as $item) {
            $id = $item['product_id'];
            if ($item['track_stock'] && ! BigDecimal::of($locked->get($id)->quantity_base ?? '0')->isEqualTo($item['quantity_available_base'])) {
                throw new StaleQuote;
            }
            if (! $item['track_expiry']) {
                continue;
            }
            try {
                $allocations = app(FefoAllocationService::class)->allocateWithLock($products->get($id), $warehouse, $item['quantity_needed_base'], asOfDate: $date);
            } catch (InsufficientStockException $e) {
                throw new StaleQuote(previous: $e);
            }
            $lots = array_map(fn ($row) => [$row['lot_id'], (string) $row['quantity']->toScale()], $allocations);
            if ($lots !== array_map(fn ($row) => [$row['lot_id'], $row['quantity']], $item['fefo_allocations'])) {
                throw new StaleQuote;
            }
        }
        $terms = ['company' => SaleCandidates::named($company, $locale), 'actor' => ['id' => $actor->public_id, 'label' => SaleCandidates::label($actor->name)],
            'intent' => 'sale.cash.partial', 'business_date' => $date, 'customer' => SaleCandidates::named($customer, $locale),
            'warehouse' => SaleCandidates::named($warehouse, $locale), 'cash_account' => SaleCandidates::named($account, $locale),
            'lines' => $lines, 'discount' => '0.00', 'tax' => '0.00', 'currency' => 'ILS', 'minor_units' => 2,
            'total' => $this->money($total), 'cash_received' => $this->money($cash), 'due' => $this->money($total->minus($cash))];

        return ['terms' => $terms, 'changes' => [], 'private' => ['input' => $input, 'lines' => $details,
            'issue_date' => $date, 'payment_date' => $date, 'due_date' => null, 'document_locale' => $documentLocale,
            'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id, 'money_account_id' => $account->id,
            'ledger_id' => $ledger->id, 'parent_id' => $ledger->parent_id,
            'availability' => $balances->pluck('quantity_base')->all(), 'allocations' => array_column($stock['products'], 'fefo_allocations')]];
    }

    private function money(BigDecimal $value): string
    {
        if ($value->isNegative() || $value->isGreaterThan('99999999999999.99')) {
            throw new InvalidArgumentException('Amount outside sale limits.');
        }

        return (string) $value->toScale(2);
    }

    // CustomerLastPriceQuery ordering with eligibility applied before ranking.
    /** @return array<string,string>|null */
    private function previousPrice(Customer $customer, ProductUnit $selection, Unit $unit, string $date, string $locale): ?array
    {
        $row = DB::table('sales_invoice_lines as l')->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')
            ->where('l.company_id', $customer->company_id)->where('i.company_id', $customer->company_id)
            ->where('i.customer_id', $customer->id)->where('i.status', 'posted')->whereNotNull('i.posting_batch_id')
            ->where('i.currency_code', 'ILS')->where('i.exchange_rate', '1')->where('i.issue_date', '<=', $date)
            ->where('l.product_id', $selection->product_id)->where('l.product_unit_id', $selection->id)
            ->where('l.unit_conversion_ratio', $selection->conversion_to_base)
            ->whereNull('l.tax_rate_id')->whereNull('l.tax_rate_snapshot')->where('l.tax_inclusive', false)
            ->where('l.line_tax', '0')->where('l.line_discount', '0')
            ->orderByDesc('i.issue_date')->orderByDesc('i.id')->orderByDesc('l.line_number')->orderByDesc('l.id')
            ->lockForUpdate()->first(['i.public_id', 'i.invoice_number', 'i.issue_date', 'l.public_id as line_id',
                'l.unit_name_en', 'l.unit_name_ar', 'l.quantity', 'l.unit_price', 'l.unit_conversion_ratio']);
        if (! $row || BigDecimal::of($row->unit_price)->strippedOfTrailingZeros()->getScale() > 2) {
            return null;
        }

        return ['line_id' => $row->line_id, 'source_invoice_id' => $row->public_id, 'source_number' => SaleCandidates::label($row->invoice_number, 64),
            'source_date' => $row->issue_date, 'customer_id' => $customer->public_id, 'product_id' => $selection->product->public_id,
            'unit_id' => $unit->public_id, 'unit_label' => SaleCandidates::label($row->{'unit_name_'.$locale} ?: ($row->unit_name_ar ?: $row->unit_name_en)),
            'conversion' => (string) BigDecimal::of($row->unit_conversion_ratio)->strippedOfTrailingZeros(),
            'currency' => 'ILS', 'unit_price' => (string) BigDecimal::of($row->unit_price)->toScale(2),
            'prior_quantity' => (string) BigDecimal::of($row->quantity)->strippedOfTrailingZeros()];
    }
}
