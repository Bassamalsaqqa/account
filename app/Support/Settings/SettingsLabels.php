<?php

declare(strict_types=1);

namespace App\Support\Settings;

final class SettingsLabels
{
    public static function documentType(string $type): string
    {
        return __(match ($type) {
            'quotation', 'sales_invoice', 'sales_return', 'customer_payment' => 'sales.'.$type,
            'purchase', 'purchase_return', 'vendor_payment', 'goods_receipt' => 'purchasing.'.$type.'_sequence_type',
            'money_transfer' => 'money.transfers',
            'expense' => 'expenses.expense',
            'employee_advance' => 'payroll.advance',
            'salary_entry', 'salary_payment' => 'payroll.'.$type,
            default => 'sales.document_type',
        });
    }

    public static function permission(string $permission): string
    {
        return __('permissions.'.str_replace('.', '_', $permission));
    }
}
