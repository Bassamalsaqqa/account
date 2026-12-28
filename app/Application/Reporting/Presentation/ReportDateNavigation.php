<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\Queries\CheckRegisterReportQuery;
use App\Application\Reporting\Queries\CustomerOverdueInvoicesReportQuery;
use App\Application\Reporting\Queries\CustomerReceivablesAgingReportQuery;
use App\Application\Reporting\Queries\ExpiryReportQuery;
use App\Application\Reporting\Queries\InventoryStockOnHandReportQuery;
use App\Application\Reporting\Queries\InventoryValuationReportQuery;
use App\Application\Reporting\Queries\LowStockReportQuery;
use App\Application\Reporting\Queries\MoneyBalanceReportQuery;
use App\Application\Reporting\Queries\PayrollAdvanceReportQuery;
use App\Application\Reporting\Queries\PurchaseUnpaidReportQuery;
use App\Application\Reporting\Queries\SalesUnpaidInvoicesReportQuery;
use App\Application\Reporting\Queries\VendorPayablesAgingReportQuery;
use InvalidArgumentException;

final class ReportDateNavigation
{
    // Aliases share their query's date basis. Payroll summaries and statements
    // use both activity dates even though they also report closing balances.
    private const CUTOFF_ONLY = [
        SalesUnpaidInvoicesReportQuery::class, CustomerReceivablesAgingReportQuery::class,
        CustomerOverdueInvoicesReportQuery::class, PurchaseUnpaidReportQuery::class,
        VendorPayablesAgingReportQuery::class, InventoryStockOnHandReportQuery::class,
        InventoryValuationReportQuery::class, LowStockReportQuery::class, ExpiryReportQuery::class,
        MoneyBalanceReportQuery::class, CheckRegisterReportQuery::class, PayrollAdvanceReportQuery::class,
    ];

    /** @param  array<string,mixed>  $definition */
    public static function basis(array $definition): string
    {
        if (! in_array('period', $definition['filters'], true)) {
            return 'current';
        }

        return in_array($definition['query'], self::CUTOFF_ONLY, true) ? 'cutoff' : 'period';
    }

    /** @return array{from:string,to:string}|null */
    public static function dates(mixed $input, string $timezone): ?array
    {
        if (! is_array($input) || ! is_string($input['from'] ?? null) || ! is_string($input['to'] ?? null)
            || strlen($input['from']) !== 10 || strlen($input['to']) !== 10) {
            return null;
        }

        try {
            $period = ReportPeriod::custom($input['from'], $input['to'], $timezone);
        } catch (InvalidArgumentException) {
            return null;
        }

        return ['from' => $period->startDate, 'to' => $period->endDate];
    }

    /**
     * Keep the return range separate from a single cutoff or a current-only view.
     *
     * @param  array<string,mixed>  $definition
     * @param  array{from:string,to:string}|null  $dates
     * @return array<string,mixed>
     */
    public static function parameters(array $definition, ?array $dates): array
    {
        if ($dates === null) {
            return [];
        }

        return match (self::basis($definition)) {
            'current' => ['directory' => $dates],
            'cutoff' => ['filters' => ['preset' => 'custom', 'from' => $dates['to'], 'to' => $dates['to']], 'directory' => $dates],
            default => ['filters' => ['preset' => 'custom'] + $dates],
        };
    }

    /**
     * Only resume the original range while it still describes the applied cutoff.
     *
     * @param  array<string,mixed>  $definition
     * @param  array<string,mixed>  $applied
     * @return array{from:string,to:string}|null
     */
    public static function resume(array $definition, array $applied, mixed $directory, string $timezone): ?array
    {
        $basis = self::basis($definition);
        if ($basis === 'current') {
            return self::dates($directory, $timezone);
        }
        if (($applied['preset'] ?? null) !== ReportPeriod::PRESET_CUSTOM) {
            return null;
        }
        $dates = self::dates($applied, $timezone);
        if ($basis === 'cutoff') {
            $previous = self::dates($directory, $timezone);
            if ($previous && $dates === ['from' => $previous['to'], 'to' => $previous['to']]) {
                return $previous;
            }
        }

        return $dates;
    }
}
