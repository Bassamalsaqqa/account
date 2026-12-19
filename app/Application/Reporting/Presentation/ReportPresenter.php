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
        if ($value === null || $column['type'] !== 'decimal') {
            return $value;
        }

        $isQuantityOrRatio = $this->quantityOrRatio($column['key']);

        return $isQuantityOrRatio
            ? SalesMoneyFormatter::displayQuantity($value)
            : SalesMoneyFormatter::displayMoney($value);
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
        if ($grouping === null) {
            return $columns;
        }

        if ($result->reportType === 'expenses.summary') {
            $key = match ($grouping) {
                'currency' => 'expenses.by-currency',
                'trend', 'period' => 'expenses.by-period',
                default => 'expenses.by-category',
            };

            return app(ReportRegistry::class)->definition($key)['columns'];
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

    private function baseAmount(string $key): bool
    {
        return ! $this->quantityOrRatio($key)
            && (str_contains($key, '_base') || str_starts_with($key, 'base_'));
    }

    /** The page may select only among columns already returned by columns(). */
    public function mainMeasure(string $reportKey): ?string
    {
        return match ($reportKey) {
            'sales.summary', 'sales.by-period', 'sales.by-customer', 'customers.top' => 'net_sales_base',
            'sales.by-product', 'sales.by-category' => 'sales_revenue_base',
            'sales.gross-profit' => 'gross_profit_base',
            'sales.discounts' => 'line_discount_base',
            'sales.returns', 'purchases.returns' => 'grand_total_currency',
            'sales.unpaid', 'customers.overdue', 'purchases.unpaid' => 'outstanding_currency',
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

    /**
     * Reorder known headline values only for the page. Keep query and CSV values intact.
     *
     * @return list<array{label:string,value:string,currency:string}>
     */
    public function screenTotals(ReportResult $result, string $baseCurrency): array
    {
        $data = $result->totals;
        $type = $result->reportType;
        $order = match ($type) {
            'profit' => ['net_profit', 'gross_profit', 'net_sales'],
            'sales.summary' => ['commercial_net_sales_base', 'returns_base', 'original_invoice_count'],
            'purchases.summary' => ['net_purchases_base', 'returns_base', 'purchase_count'],
            'inventory.low_stock' => ['total_alert_count', 'out_of_stock_count', 'low_stock_count'],
            'customers.balances' => ['outstanding_by_currency', 'total_customers'],
            'vendors.balances' => ['balance_by_currency', 'total_vendors'],
            'money.balances' => ['total_base_balance', 'accounts_count'],
            'expenses.summary' => ['ordinary_operating_expense_base'],
            default => [],
        };

        // Remove only declared aliases that match their source exactly. Currency
        // subtotals and distinct measures with the same value must survive.
        $aliases = match ($type) {
            'sales.summary' => ['gross_sales_base' => 'tax_inclusive_sales_base', 'net_sales_base' => 'revenue_base'],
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

        $priority = [];
        foreach ($order as $key) {
            if (array_key_exists($key, $data)) {
                $priority[$key] = $data[$key];
            }
        }

        return $this->totals($priority + $data, $baseCurrency, reportType: $type);
    }

    /** @param array<string, mixed> $totals
     *  @return list<array{label:string,value:string,currency:string}> */
    public function totals(array $totals, string $baseCurrency, string $context = '', string $reportType = ''): array
    {
        $out = [];
        foreach ($totals as $key => $value) {
            if (is_array($value)) {
                $nestedContext = preg_match('/^[A-Z]{3}$/D', (string) $key) ? (string) $key : ($context !== '' && preg_match('/^[A-Z]{3}$/D', $context) ? $context : (string) $key);
                array_push($out, ...$this->totals($value, $baseCurrency, $nestedContext, $reportType));
            } elseif ((is_string($value) || is_int($value)) && preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $value)) {
                $isCurrencyKey = (bool) preg_match('/^[A-Z]{3}$/D', (string) $key);
                $isContextCurrency = (bool) preg_match('/^[A-Z]{3}$/D', $context);

                $metricKey = $isCurrencyKey ? $context : (string) $key;
                $label = $metricKey !== '' ? __('reports.totals.'.$metricKey) : __('reports.summary');
                if ($reportType === 'sales.summary' && $metricKey === 'commercial_net_sales_base') {
                    $label = __('reports.sales_answer');
                }
                if ($isContextCurrency && $metricKey === 'net_sales' && $reportType === 'sales.summary') {
                    $label = __('reports.original_net_sales');
                }
                if ($isContextCurrency && in_array($metricKey, ['invoice_count', 'purchase_count'], true)) {
                    $label = __('reports.document_count_by_currency', ['currency' => $context]);
                }
                if ($reportType === VendorStatementReportQuery::REPORT_TYPE && in_array($metricKey, ['total_debits', 'total_credits'], true)) {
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

                $out[] = ['label' => $label, 'value' => (string) $value, 'currency' => $currency];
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
