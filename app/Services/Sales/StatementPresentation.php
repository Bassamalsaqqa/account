<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use Illuminate\Support\Facades\Lang;

final class StatementPresentation
{
    // Issued snapshots sort associative keys. Keep the same aging order on every surface.
    public const array CUSTOMER_AGING = [
        'total' => 'aging_outstanding',
        'unspecified' => 'aging_unspecified',
        'current' => 'aging_current',
        'days_1_30' => 'aging_1_30',
        'days_31_60' => 'aging_31_60',
        'days_61_90' => 'aging_61_90',
        'days_90_plus' => 'aging_90_plus',
    ];

    private const array VENDOR_TYPES = [
        'purchase' => 'purchasing_documents.purchase',
        'purchase_return' => 'purchasing_documents.purchase_return',
        'vendor_payment' => 'purchasing_documents.vendor_payment',
        'payment_reversal' => 'purchasing.vendor_payment_reversal',
        'reversal' => 'accounting.reversal',
        'opening_balance' => 'accounting.opening_balance',
        'currency_allocation' => 'documents.currency_allocation',
    ];

    /** @param  array{type?: string, description?: string}  $entry */
    public static function entryLabel(array $entry, bool $vendor): string
    {
        // The stored description can be in the party's language, independent of the viewing locale.
        $type = $entry['type'] ?? '';
        $key = $vendor ? (self::VENDOR_TYPES[$type] ?? null) : 'sales.statement_type_'.$type;

        return $key !== null && Lang::has($key) ? __($key) : ($entry['description'] ?? '');
    }

    public static function balanceLabel(string $balance, bool $vendor = false): string
    {
        return match (true) {
            SalesMoneyFormatter::isPositive($balance) => __($vendor ? 'reports.vendor_owes' : 'reports.customer_owes'),
            SalesMoneyFormatter::isNegative($balance) => __($vendor ? 'reports.vendor_advance' : 'reports.customer_advance'),
            default => __('reports.settled'),
        };
    }
}
