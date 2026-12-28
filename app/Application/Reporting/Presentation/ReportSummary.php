<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportResult;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use Brick\Math\BigDecimal;

/** Choose answers from authorized totals only. Repeated keys keep every original currency. */
final class ReportSummary
{
    private const PRODUCT_QUANTITIES = [
        'total_inbound', 'total_outbound', 'net_quantity_delta', 'company_net_quantity_delta',
        'total_transferred_quantity', 'total_quantity', 'total_quantity_base', 'quantity_base',
    ];

    public static function productQuantity(string $key): bool
    {
        return in_array($key, self::PRODUCT_QUANTITIES, true);
    }

    /** @return array<string, mixed> */
    public static function comparableTotals(ReportResult $report): array
    {
        // Each product defines its own base unit. A page of like units says nothing
        // about the rest of the filtered result, so only a product filter is sufficient.
        return ! empty($report->filters['product_id'])
            ? $report->totals
            : array_diff_key($report->totals, array_flip(self::PRODUCT_QUANTITIES));
    }

    /** @return list<string> */
    public static function answers(ReportResult $report): array
    {
        return self::priorities($report->reportType, $report->filters);
    }

    /** @param array<string, mixed> $filters
     *  @return list<string> */
    public static function priorities(string $reportType, array $filters = []): array
    {
        return match ($reportType) {
            'profit' => ['net_profit', 'gross_profit', 'net_sales'],
            'sales.summary' => ['commercial_net_sales_base', 'returns_base', 'original_invoice_count', 'revenue_base', 'tax_base'],
            'sales.by_customer', 'customers.top' => ['net_sales_base', 'original_invoice_count', 'returns_base'],
            'sales.by_product', 'sales.by_category' => ['sales_revenue_base', 'gross_profit_base', 'gross_margin'],
            'sales.gross_profit' => ['total_gross_profit_base', 'total_revenue_base', 'total_cogs_base', 'overall_gross_margin'],
            'sales.discounts' => ['total_discount_base', 'discount_lines_count'],
            'sales.returns', 'purchases.returns' => ['total_returns_base', 'return_count', 'total_currency'],
            'sales.unpaid_invoices', 'purchases.unpaid', 'customers.overdue_invoices' => ['outstanding_by_currency', 'unpaid_invoice_count', 'unpaid_purchase_count', 'overdue_invoice_count'],
            'customers.balances' => ['due_by_currency', 'advances_by_currency', 'outstanding_by_currency', 'total_customers'],
            'vendors.balances' => ['due_by_currency', 'advances_by_currency', 'balance_by_currency', 'total_vendors'],
            'customers.statement', 'vendors.statement' => ['closing_balance', 'opening_balance', 'total_debits', 'total_credits'],
            'customers.receivables_aging' => ['total_outstanding', 'customer_count'],
            'vendors.payables_aging' => ['gross_open', 'vendor_count'],
            'customers.buying_history' => ['commercial_net_sales_base', 'returns_base', 'revenue_base'],
            'customers.product_history' => ['total_spent_base', 'product_count'],
            'vendors.product_history' => ['total_commercial_base', 'product_count'],
            'purchases.summary', 'purchases.by_vendor', 'vendors.purchase_history' => ['net_purchases_base', 'returns_base', 'purchase_count', 'tax_base'],
            'purchases.by_product' => ['commercial_total_base', 'total_acquisition_cost_base', 'product_count'],
            'inventory.stock_on_hand' => ['products_count', 'in_stock_count', 'total_quantity'],
            'inventory.valuation' => ['total_valuation', 'products_count', 'in_stock_count'],
            'inventory.low_stock' => ['total_alert_count', 'out_of_stock_count', 'low_stock_count'],
            'inventory.movement' => ! empty($filters['product_id'])
                ? ['net_quantity_delta', 'total_inbound', 'total_outbound']
                : ['movement_count'],
            'inventory.cost_history' => ['total_value_delta', 'net_quantity_delta', 'movement_count'],
            'inventory.vendor_products' => ['records_count', 'total_quantity', 'total_spend'],
            'inventory.transfers' => ['total_transferred_quantity', 'transfer_count'],
            'inventory.expiry' => ['expired_count', 'soon_count', 'unknown_count', 'total_active_lots'],
            'money.balances' => ['total_base_balance', 'currency_balances', 'accounts_count'],
            'money.movements' => ['net_movement_base', 'total_debit_base', 'total_credit_base'],
            'money.receipts', 'money.vendor_payments' => ['total_base_amount', 'currency_totals', 'records_count'],
            'money.transfers' => ['records_count', 'total_fx_gain_loss_base'],
            'money.checks' => ['currency_totals', 'total_checks'],
            'expenses.summary' => self::expenses($filters),
            'expenses.detail' => ($filters['status'] ?? null) === 'landed_cost'
                ? ['landed_cost_clearing_base', 'records_count']
                : ['total_operating_base', 'records_count'],
            'payroll.summary' => ['outstanding_unpaid_salary_base', 'unpaid_salary_by_currency', 'recognized_earned_salary_base', 'salary_payments_base', 'outstanding_advances_base'],
            'payroll.advances' => ['total_outstanding_base', 'outstanding_by_currency', 'active_advance_count'],
            'payroll.payments' => ['total_base_payments', 'currency_totals', 'records_count'],
            'payroll.statement' => ['outstanding_salary_by_currency', 'outstanding_advance_by_currency', 'events_count'],
            'payroll.salary-history' => ['outstanding_salary_by_currency', 'events_count'],
            default => ['total_price_records'],
        };
    }

    /** @param array<string, mixed> $filters
     *  @return list<string> */
    private static function expenses(array $filters): array
    {
        $group = $filters['grouping'] ?? null;
        $totals = ($filters['status'] ?? null) === 'landed_cost'
            ? ['landed_cost_clearing_base', 'landed_cost_currency_totals']
            : ['ordinary_operating_expense_base', 'operating_currency_totals'];

        return match ($group) {
            'type' => ['fuel_total_base', 'delivery_total_base', 'transport_total_base'],
            'fuel', 'transport', 'delivery' => [$group.'_total_base', $totals[1], 'legs_count'],
            default => [...$totals, 'legs_count'],
        };
    }

    public static function balanceLabel(string $type, string $value): string
    {
        $balance = BigDecimal::of($value);
        if ($balance->isZero()) {
            return __('reports.settled');
        }

        $label = match ($type) {
            'customers.statement' => $balance->isNegative() ? 'customer_advance' : 'customer_owes',
            'vendors.statement' => $balance->isNegative() ? 'vendor_advance' : 'vendor_owes',
            default => throw new \InvalidArgumentException('A party balance is required.'),
        };

        return __('reports.'.$label);
    }

    public static function percentage(string $ratio): string
    {
        return SalesMoneyFormatter::displayQuantity((string) BigDecimal::of($ratio)->multipliedBy(100)).'%';
    }

    /** @param array{key:string,label:string,value:?string,currency:string} $item */
    public static function label(string $type, array $item): string
    {
        $value = $item['value'];
        if ($value === null) {
            return $item['label'];
        }
        if ($type === 'profit' && $item['key'] === 'net_profit') {
            $net = BigDecimal::of($value);

            return __('reports.'.($net->isZero() ? 'profit_zero' : ($net->isNegative() ? 'profit_negative' : 'profit_positive')));
        }
        if (in_array($type, ['customers.statement', 'vendors.statement'], true) && $item['key'] === 'closing_balance') {
            return __('reports.closing').' · '.self::balanceLabel($type, $value);
        }
        if (in_array($type, ['customers.balances', 'vendors.balances'], true)) {
            return match ($item['key']) {
                'due_by_currency' => __($type === 'customers.balances' ? 'reports.customers_owe' : 'reports.vendors_owe'),
                'advances_by_currency' => __($type === 'customers.balances' ? 'reports.customer_credit' : 'reports.vendor_credit'),
                'outstanding_by_currency', 'balance_by_currency' => __('reports.net_position'),
                default => $item['label'],
            };
        }

        return $item['label'];
    }

    /** @param array{key:string,label:string,value:?string,currency:string,unit?:string} $item */
    public static function display(array $item): string
    {
        $value = $item['value'];
        if ($value === null) {
            return trim(__('reports.unavailable').' '.$item['currency']);
        }
        if ($item['currency'] !== '') {
            return SalesMoneyFormatter::displayMoney($value).' '.$item['currency'];
        }
        if (in_array($item['key'], ['gross_margin', 'overall_gross_margin'], true)) {
            return self::percentage($value);
        }
        $quantity = SalesMoneyFormatter::displayQuantity($value);
        if (self::productQuantity($item['key'])) {
            return $quantity.' '.($item['unit'] ?? __('reports.base_units'));
        }

        return $quantity;
    }
}
