<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Queries\VendorStatementReportQuery;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Support\Tenancy\CompanyContext;

final class ReportPresenter
{
    /** @param array<string, mixed> $row
     * @param array{key:string,type:string} $column */
    public function displayValue(array $row, array $column): ?string
    {
        $value = $this->value($row, $column['key']);
        if ($value === null) {
            return null;
        }
        if ($column['type'] !== 'decimal') {
            return $this->text($column['key'], $value);
        }
        if ($column['key'] === 'gross_margin') {
            return ReportSummary::percentage($value);
        }

        $isQuantityOrRatio = $this->quantityOrRatio($column['key']);

        return $isQuantityOrRatio
            ? SalesMoneyFormatter::displayQuantity($value)
            : SalesMoneyFormatter::displayMoney($value);
    }

    private function text(string $key, string $value): string
    {
        // Translate enumerated states only. Never translate an identifier, memo or party name.
        if ($key === 'period' && preg_match('/^\d{4}-\d{2}-\d{2} to \d{4}-\d{2}-\d{2}$/D', $value)) {
            return str_replace(' to ', ' — ', $value);
        }
        if ($key === 'movement_type') {
            $label = 'inventory.type_'.$value;
        } elseif (in_array($key, [
            'type', 'event_type', 'source_type', 'stock_status', 'expiry_status', 'status',
            'direction', 'account_type', 'payment_method', 'classification',
        ], true)) {
            $label = 'reports.options.'.$value;
        } else {
            return $value;
        }

        return is_string($translated = __($label)) && $translated !== $label ? $translated : $value;
    }

    /** Format known report metrics only; numeric identifiers and raw DTO/export values remain untouched. */
    public function displayMetric(string $key, mixed $value): ?string
    {
        $text = $this->value([$key => $value], $key);
        if ($text === null || ! preg_match('/^-?\d+(?:\.\d+)?$/D', $text)) {
            return $text;
        }
        if (preg_match('/(?:^|_)(?:id|code|number|sku|barcode|date|name|year)$/D', $key)) {
            return $text;
        }
        $quantity = $this->quantityOrRatio($key);
        if ($quantity) {
            return SalesMoneyFormatter::displayQuantity($text);
        }
        $money = preg_match('/^[A-Z]{3}$/D', $key) === 1
            || in_array($key, ['current', 'days_1_30', 'days_31_60', 'days_61_90', 'days_90_plus', 'unspecified', 'gross_open'], true)
            || preg_match('/(?:^|_)(?:amount|total|subtotal|cost|price|value|balance|salary|payable|receivable|debit|credit|discounts?|tax|revenue|profit|valuation|fee|paid|outstanding|earned|applied|sales|purchases|returns|remaining|running|spend|spent|cogs|expenses?|loss|gain)(?:_|$)/', $key) === 1;

        return $money ? SalesMoneyFormatter::displayMoney($text) : $text;
    }

    /** @param array<string, mixed> $row */
    public function value(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($key === 'event_type' && isset($row['return_id']) && in_array($value, ['purchase_return', 'inverse_purchase_return'], true)) {
            return __('reports.purchase_return_events.'.$value);
        }
        if ($value === null && in_array($key, ['name', 'product_name', 'customer_name', 'vendor_name', 'category_name', 'unit_name'], true)) {
            $preferred = app()->getLocale() === 'ar' ? 'ar' : 'en';
            $fallback = $preferred === 'ar' ? 'en' : 'ar';
            $value = $row[$key.'_'.$preferred] ?? null;
            if (! is_string($value) || trim($value) === '') {
                $value = $row[$key.'_'.$fallback] ?? null;
            }
            if ((! is_string($value) || trim($value) === '') && $key === 'product_name') {
                $value = $row['item_description'] ?? null;
            }
        }
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? __('reports.yes') : __('reports.no');
        }

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /** @param list<array{key:string,type:string}> $columns
     *  @return list<array{key:string,label:string,type:'text'|'decimal'}> */
    public function columns(array $columns, ReportResult $result): array
    {
        $company = app(CompanyContext::class)->company();
        $columns = $this->groupedColumns($columns, $result);
        $columns = app(ReportPresentationPolicy::class)->columns($company, $columns, $result->reportType);
        $out = [];
        foreach ($columns as $column) {
            $key = $column['key'];
            // A redacted optional column is absent from row keys, never populated from another source.
            if ($result->rows !== [] && ! array_filter($result->rows, fn (array $row): bool => $this->isColumnPresentInRow($row, $key))) {
                continue;
            }
            $label = $result->reportType === VendorStatementReportQuery::REPORT_TYPE && in_array($key, ['debit', 'credit'], true)
                ? __('purchasing.statement_'.$key)
                : __('reports.columns.'.$key);
            if ($this->baseAmount($key) || ($result->reportType === 'profit' && $key === 'amount')) {
                $label .= ' ('.($result->currency['base_currency_code'] ?? $result->currency['base_currency'] ?? '').')';
            }
            $out[] = ['key' => $key, 'label' => $label, 'type' => $column['type'] === 'decimal' ? 'decimal' : 'text'];
        }

        return $out;
    }

    /** Select the validated grouping's schema even when there are no rows.
     * @param list<array{key:string,type:string}> $columns
     * @return list<array{key:string,type:string}> */
    private function groupedColumns(array $columns, ReportResult $result): array
    {
        $grouping = $result->filters['grouping'] ?? null;
        if ($result->reportType === 'inventory.stock_on_hand'
            && ($columns[0]['key'] ?? null) === 'warehouse_name' && $grouping !== 'warehouse') {
            return array_slice($columns, 1);
        }
        if ($result->reportType === 'expenses.summary') {
            $key = match ($grouping) {
                'currency' => 'expenses.by-currency',
                'trend', 'period' => 'expenses.by-period',
                default => 'expenses.by-category',
            };

            return app(ReportRegistry::class)->definition($key)['columns'];
        }

        if ($grouping === null) {
            if (in_array($result->reportType, ['sales.summary', 'purchases.summary'], true)
                && ($columns[0]['key'] ?? null) === 'period_key') {
                // Clearing an alias's preset switches back to document events, including in CSV.
                return app(ReportRegistry::class)->definition($result->reportType)['columns'];
            }

            return $columns;
        }

        // Preserve each report's measures, including summary tax and by-period counts.
        $identity = match ($result->reportType) {
            'sales.summary', 'purchases.summary' => ['period_key'],
            'sales.gross_profit' => $grouping === 'by_product' ? ['product_name', 'product_sku'] : [],
            default => [],
        };
        if ($identity === []) {
            return $columns;
        }

        return [
            ...array_map(static fn (string $key): array => ['key' => $key, 'type' => 'text'], $identity),
            ...array_filter($columns, static fn (array $column): bool => $column['type'] === 'decimal'),
        ];
    }

    /** @param array<string, mixed> $row */
    public function isColumnPresentInRow(array $row, string $key): bool
    {
        if (array_key_exists($key, $row)) {
            return true;
        }
        if (in_array($key, ['name', 'product_name', 'customer_name', 'vendor_name', 'category_name', 'unit_name'], true)) {
            if (array_key_exists($key.'_ar', $row) || array_key_exists($key.'_en', $row)) {
                return true;
            }
            if ($key === 'product_name' && array_key_exists('item_description', $row)) {
                return true;
            }
        }

        return false;
    }

    private function quantityOrRatio(string $key): bool
    {
        // Aging buckets such as days_1_30 are money, not elapsed-day counts.
        return preg_match('/quantity|(?:^|_)(?:count|rows|units|lots|checks|percent|percentage|margin|rate|ratio|conversion)(?:_|$)|(?:^|_)days$/', $key) === 1
            || in_array($key, ['minimum_stock', 'on_hand', 'days_overdue', 'rank'], true);
    }

    public function baseAmount(string $key): bool
    {
        return ! $this->quantityOrRatio($key)
            && (str_contains($key, '_base') || str_starts_with($key, 'base_')
                || in_array($key, ['total_value_delta', 'total_spend', 'average_cost_after'], true));
    }

    /** @param array<string,mixed> $row */
    public function unit(ReportResult $report, array $row, string $key): string
    {
        if ($this->quantityOrRatio($key)) {
            if (! str_contains($key, 'quantity') && $key !== 'minimum_stock') {
                return '';
            }
            // A transaction unit (e.g. carton) cannot describe a converted base quantity.
            if ($key === 'quantity' || in_array($report->reportType, [
                'sales.by_product', 'purchases.by_product', 'customers.product_history', 'vendors.product_history',
            ], true)) {
                return $this->value($row, 'unit_name') ?: __('reports.unit_unavailable');
            }

            return (string) ($row['base_unit_name'] ?? $row['unit_code'] ?? __('reports.base_units'));
        }
        if ($this->baseAmount($key) || ($report->reportType === 'profit' && $key === 'amount')) {
            return (string) ($report->currency['base_currency_code'] ?? $report->currency['base_currency'] ?? '');
        }

        return (string) match ($key) {
            'running_currency' => $report->currency['account_currency_code'] ?? '',
            'transaction_amount' => $row['transaction_currency_code'] ?? '',
            'from_amount' => $row['from_currency_code'] ?? '',
            'to_amount' => $row['to_currency_code'] ?? '',
            default => $row['currency_code'] ?? '',
        };
    }

    /** Select only from the authorized schema, including changes to an alias's preset.
     * @param array<string,mixed> $row */
    public function mainMeasure(string $reportKey, ?ReportResult $result = null, array $row = []): ?string
    {
        if ($result?->reportType === 'expenses.summary') {
            return ($result->filters['grouping'] ?? null) === 'currency' ? 'total_amount' : 'total_base';
        }
        if (in_array($reportKey, ['customers.buying-history', 'vendors.purchase-history'], true)
            && in_array($row['event_type'] ?? null, ['return', 'inverse_return', 'purchase_return', 'inverse_purchase_return'], true)) {
            return 'returns_currency';
        }

        return match ($reportKey) {
            'sales.summary', 'sales.by-period', 'sales.by-customer', 'customers.top' => 'net_sales_base',
            'sales.by-product', 'sales.by-category' => 'sales_revenue_base',
            'sales.gross-profit' => 'gross_profit_base',
            'sales.discounts' => 'line_discount_base',
            'sales.returns', 'purchases.returns' => 'grand_total_currency',
            'sales.unpaid', 'sales.outstanding', 'customers.overdue', 'purchases.unpaid' => 'outstanding_currency',
            'sales.price-history', 'vendors.price-history' => 'unit_price',
            'customers.balances' => 'outstanding_balance',
            'customers.statement', 'vendors.balances', 'vendors.statement' => 'balance',
            'customers.aging' => 'total_outstanding',
            'customers.buying-history' => 'gross_sales_currency',
            'customers.product-history' => 'total_spent_base',
            'purchases.summary', 'purchases.by-period', 'purchases.by-vendor' => 'net_purchases_base',
            'purchases.by-product' => 'commercial_total_base',
            'purchases.price-history' => 'commercial_unit_price',
            'vendors.aging' => 'gross_open',
            'vendors.purchase-history' => 'commercial_purchases_currency',
            'vendors.product-history' => 'total_commercial_base',
            'inventory.stock', 'inventory.by-warehouse', 'inventory.low-stock' => 'quantity_on_hand',
            'inventory.movements', 'inventory.adjustments' => 'quantity_delta_base',
            'inventory.valuation' => 'valuation_base',
            'inventory.cost-history' => 'average_cost_after',
            'inventory.vendor-products' => 'total_quantity_base',
            'inventory.transfers' => 'quantity_transferred',
            'inventory.expiry' => 'remaining_quantity',
            'money.balances', 'money.cash', 'money.bank' => 'balance_currency',
            'money.movements' => 'running_currency',
            'money.receipts', 'money.vendor-payments', 'money.checks',
            'expenses.detail', 'payroll.payments', 'payroll.statement',
            'profit', 'money.incoming-checks', 'money.outgoing-checks',
            'money.due-checks', 'money.returned-checks', 'payroll.salary-history' => 'amount',
            'money.transfers' => 'base_value_from',
            'expenses.summary', 'expenses.by-period', 'expenses.by-category',
            'expenses.trend', 'expenses.fuel', 'expenses.delivery',
            'expenses.transport' => 'total_base',
            'payroll.summary', 'payroll.unpaid' => 'remaining_unpaid',
            'payroll.advances', 'payroll.outstanding-advances' => 'remaining_amount',
            'expenses.by-currency' => 'total_amount',
            default => null,
        };
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    public function distinctTotals(string $type, array $data): array
    {
        // Remove only declared aliases that match their source exactly. Currency
        // subtotals and distinct measures with the same value must survive.
        $aliases = match ($type) {
            'sales.summary' => ['gross_sales_base' => 'tax_inclusive_sales_base', 'net_sales_base' => 'revenue_base'],
            'sales.by_customer', 'customers.top', 'customers.buying_history' => ['revenue_base' => 'net_sales_base'],
            'payroll.payments' => ['total_base_amount' => 'total_base_payments'],
            'profit' => [
                'sales_revenue_base' => 'sales_revenue', 'sales_returns_base' => 'sales_returns',
                'net_sales_base' => 'net_sales', 'cogs_base' => 'cogs', 'gross_profit_base' => 'gross_profit',
                'operating_expenses_base' => 'operating_expenses', 'salary_expense_base' => 'salary_expense',
                'inventory_loss_base' => 'inventory_loss', 'expiry_loss_base' => 'expiry_loss',
                'fx_gain_base' => 'fx_gain', 'fx_loss_base' => 'fx_loss', 'other_revenue_base' => 'other_revenue',
                'other_expense_base' => 'other_expense', 'net_profit_base' => 'net_profit',
            ],
            default => [],
        };
        foreach ($aliases as $alias => $source) {
            if (isset($data[$alias], $data[$source]) && $data[$alias] === $data[$source]) {
                unset($data[$alias]);
            }
        }

        return $data;
    }

    /** @return list<array{key:string,label:string,value:?string,currency:string,unit?:string}> */
    public function screenTotals(ReportResult $result, string $baseCurrency): array
    {
        $type = $result->reportType;
        $data = $this->distinctTotals($type, ReportSummary::comparableTotals($result));
        $items = $this->totals($data, $baseCurrency, reportType: $type);
        $unit = $result->rows[0]['base_unit_name'] ?? null;
        if (! empty($result->filters['product_id']) && is_string($unit) && $unit !== '') {
            foreach ($items as $index => $item) {
                if (ReportSummary::productQuantity($item['key'])) {
                    $items[$index]['unit'] = $unit;
                }
            }
        }
        $order = array_flip(ReportSummary::answers($result));
        // Sort after flattening so every currency's closing balance precedes the aging buckets.
        usort($items, static fn (array $left, array $right): int => ($order[$left['key']] ?? PHP_INT_MAX) <=> ($order[$right['key']] ?? PHP_INT_MAX));

        return $items;
    }

    /** @param array<string, mixed> $totals
     *  @return list<array{key:string,label:string,value:?string,currency:string}> */
    public function totals(array $totals, string $baseCurrency, string $context = '', string $reportType = ''): array
    {
        $out = [];
        foreach ($totals as $key => $value) {
            if (is_array($value)) {
                $nestedContext = preg_match('/^[A-Z]{3}$/D', (string) $key) ? (string) $key : ($context !== '' && preg_match('/^[A-Z]{3}$/D', $context) ? $context : (string) $key);
                array_push($out, ...$this->totals($value, $baseCurrency, $nestedContext, $reportType));
            } elseif (($reportType !== '' && $value === null && ($context === 'currency_balances' || in_array($key, ['overall_gross_margin', 'gross_margin'], true)))
                || ((is_string($value) || is_int($value)) && preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $value))) {
                $isCurrencyKey = (bool) preg_match('/^[A-Z]{3}$/D', (string) $key);
                $isContextCurrency = (bool) preg_match('/^[A-Z]{3}$/D', $context);

                $metricKey = $isCurrencyKey ? $context : (string) $key;
                $label = $metricKey !== '' ? __('reports.totals.'.$metricKey) : __('reports.summary');
                if ($reportType === 'profit' && str_ends_with($metricKey, '_base')) {
                    $label = __('reports.totals.'.substr($metricKey, 0, -5));
                }
                if ($metricKey === 'overall_gross_margin') {
                    $label = __('reports.margin');
                }
                if (in_array($reportType, ['sales.summary', 'customers.buying_history'], true) && $metricKey === 'commercial_net_sales_base') {
                    $label = __('reports.sales_answer');
                }
                if ($isContextCurrency && $metricKey === 'net_sales' && $reportType === 'sales.summary') {
                    $label = __('reports.original_net_sales');
                }
                if ($isContextCurrency && in_array($metricKey, ['invoice_count', 'purchase_count'], true)) {
                    $label = __('reports.document_count_by_currency', ['currency' => $context]);
                }
                if ($reportType === VendorStatementReportQuery::REPORT_TYPE && in_array($metricKey, [
                    'total_debits', 'total_credits', 'gross_open_purchases', 'signed_vendor_balance',
                    'unapplied_credit_position', 'net_payable', 'net_vendor_credit',
                ], true)) {
                    $label = __('purchasing_documents.'.$metricKey);
                }
                if ($metricKey === 'count' && $isContextCurrency) {
                    $label = __('reports.totals.currency_record_count', ['currency' => $context]);
                }
                if ($label === 'reports.totals.'.$metricKey) {
                    $label = __('reports.summary');
                }

                $isCountOrQty = $this->quantityOrRatio((string) $key);

                if ($isCountOrQty) {
                    $currency = '';
                } elseif ($this->baseAmount((string) $key)) {
                    $currency = $baseCurrency;
                } elseif ($isContextCurrency) {
                    $currency = $context;
                } elseif ($isCurrencyKey) {
                    $currency = (string) $key;
                } elseif (in_array($key, ['sales_revenue', 'sales_returns', 'net_sales', 'cogs', 'gross_profit', 'operating_expenses', 'salary_expense', 'inventory_loss', 'expiry_loss', 'fx_gain', 'fx_loss', 'other_revenue', 'other_expense', 'net_profit', 'total_valuation'], true)) {
                    $currency = $baseCurrency;
                } else {
                    $currency = '';
                }

                $out[] = ['key' => $metricKey, 'label' => $label, 'value' => $value === null ? null : (string) $value, 'currency' => $currency];
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $row
     * @param list<array{key:string,label:string,type:string}> $columns
     *  @return array<string, string|null> */
    public function exportRow(array $row, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[$column['key']] = $this->value($row, $column['key']);
        }

        return $out;
    }
}
