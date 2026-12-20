<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportResult;

/**
 * One table and one disclosure per row. The screen can move a column, never add
 * a measure omitted by the presentation policy, or change the exported schema.
 *
 * @phpstan-type Column array{key:string,label:string,type:string}
 */
final class ReportTable
{
    /** @var array<string,Column> */
    public readonly array $columns;

    /** @var list<string> */
    private array $secondary;

    /** @param list<Column> $columns */
    public function __construct(
        private readonly ReportPresenter $presenter,
        private readonly string $key,
        private readonly ReportResult $result,
        array $columns,
        private readonly string $baseCurrency,
    ) {
        $byKey = array_column($columns, null, 'key');
        if ($result->reportType === 'sales.summary' && isset($byKey['net_sales_base'])) {
            $byKey['net_sales_base']['label'] = __('reports.net_revenue_row').' ('.$baseCurrency.')';
        }
        if (isset($byKey['gross_margin'])) {
            $byKey['gross_margin']['label'] = __('reports.margin');
        }
        $first = array_key_first($byKey);
        $main = $presenter->mainMeasure($key, $result);
        $this->columns = array_intersect_key($byKey, array_flip(array_filter([$first, $main]))) + $byKey;
        $this->secondary = array_values(array_intersect(
            match ($result->reportType) {
                'inventory.low_stock' => ['stock_status', 'shortage_quantity'],
                'inventory.expiry' => ['expiry_status', 'expiry_date'],
                'inventory.stock_on_hand', 'inventory.valuation' => ['product_name', 'warehouse_name', 'sku'],
                'inventory.movement', 'inventory.cost_history' => ['product_name', 'movement_type'],
                'inventory.transfers' => ['product_name', 'from_warehouse_name', 'to_warehouse_name'],
                'money.checks' => ['party_name', 'status', 'due_date'],
                'money.transfers' => ['from_account_name', 'to_account_name', 'date'],
                'money.receipts', 'money.vendor_payments' => ['party_name', 'date', 'status'],
                'payroll.payments', 'payroll.advances' => ['employee_name', 'date', 'status'],
                'payroll.summary' => ['employee_name', 'recognition_date'],
                'customers.statement', 'vendors.statement' => ['type', 'number'],
                'sales.summary', 'purchases.summary' => ['event_type', 'business_date'],
                'sales.returns', 'purchases.returns' => ['customer_name', 'vendor_name', 'business_date', 'event_type'],
                'sales.unpaid_invoices', 'customers.overdue_invoices', 'purchases.unpaid' => ['customer_name', 'vendor_name', 'due_date'],
                'sales.price_history', 'purchases.price_history', 'vendors.price_history' => ['product_name', 'unit_name', 'issue_date', 'purchase_date'],
                'expenses.detail' => ['category_name', 'date'],
                default => [$columns[1]['key'] ?? ''],
            },
            array_keys($byKey),
        ));
    }

    /** @param array<string,mixed> $row */
    public function measure(array $row): ?string
    {
        $key = $this->presenter->mainMeasure($this->key, $this->result, $row);

        return $key !== null && isset($this->columns[$key]) ? $key : null;
    }

    /** @param array<string,mixed> $row */
    public function measureLabel(array $row, string $key): string
    {
        if ($key === 'returns_currency') {
            return __(str_starts_with($row['event_type'], 'inverse_') ? 'reports.voided_return' : 'reports.return_amount');
        }
        if (in_array($this->result->reportType, ['customers.balances', 'vendors.balances'], true) && isset($row[$key])) {
            $type = $this->result->reportType === 'customers.balances' ? 'customers.statement' : 'vendors.statement';

            return ReportSummary::balanceLabel($type, (string) $row[$key]);
        }

        $label = $this->columns[$key]['label'];
        $unit = $this->presenter->unit($this->result, $row, $key);
        $suffix = ' ('.$unit.')';

        return $unit !== '' && str_ends_with($label, $suffix) ? substr($label, 0, -strlen($suffix)) : $label;
    }

    /** @param array<string,mixed> $row
     * @return list<string> */
    public function context(array $row, ?string $measure): array
    {
        $items = [];
        foreach ($this->secondary as $key) {
            if ($key === $measure || $key === array_key_first($this->columns)) {
                continue;
            }
            $column = $this->columns[$key];
            $value = $this->presenter->displayValue($row, $column);
            if ($value === null || $value === '') {
                continue;
            }
            if ($column['type'] === 'decimal' || $key === 'due_date') {
                $value = trim($column['label'].' · '.$value.' '.$this->presenter->unit($this->result, $row, $key));
            }
            $items[] = $value;
        }

        return $items;
    }
}
