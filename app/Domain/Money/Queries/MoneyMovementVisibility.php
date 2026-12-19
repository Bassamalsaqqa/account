<?php

declare(strict_types=1);

namespace App\Domain\Money\Queries;

use App\Services\Phase7\Phase7FinancialRead;
use App\Services\Purchasing\VendorFinancialRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** Source visibility selector used after the caller's Cash/Bank authorization. */
final class MoneyMovementVisibility
{
    public function visibleBatchIds(int $companyId): Builder
    {
        $canVendor = app(VendorFinancialRead::class)->allows($companyId);
        $sources = app(Phase7FinancialRead::class)->movementSources($companyId);
        // Inverses inherit the original economic domain, never the generic reversal label.
        $type = "CASE WHEN vb.source_type = 'reversal' THEN original.source_type ELSE vb.source_type END";
        $sourceId = "CASE WHEN vb.source_type = 'reversal' THEN original.source_id ELSE vb.source_id END";

        return DB::table('posting_batches as vb')
            ->leftJoin('posting_batches as original', function (JoinClause $join) use ($companyId): void {
                $join->on('original.id', '=', 'vb.reversal_of_id')
                    ->where('vb.source_type', 'reversal')->where('original.company_id', $companyId);
            })
            ->leftJoin('check_events as event', function (JoinClause $join) use ($companyId, $type, $sourceId): void {
                $join->on('event.id', '=', DB::raw($sourceId))
                    ->whereRaw("($type) = ?", ['check_event'])->where('event.company_id', $companyId);
            })
            ->leftJoin('checks as instrument', function (JoinClause $join) use ($companyId): void {
                $join->on('instrument.id', '=', 'event.check_id')->where('instrument.company_id', $companyId);
            })
            ->where('vb.company_id', $companyId)
            ->where(function (Builder $query) use ($type, $sourceId, $canVendor, $sources): void {
                $query->whereNotIn(DB::raw($type), ['vendor_payment', 'check_event', 'expense', 'employee_advance', 'salary_payment']);
                $query->orWhere(function (Builder $expenses) use ($type, $sourceId, $sources): void {
                    $expenses->whereRaw("($type) = ?", ['expense'])->whereIn(DB::raw($sourceId), $sources['expenses']);
                });
                if ($sources['advance']) {
                    $query->orWhereRaw("($type) = ?", ['employee_advance']);
                }
                if ($sources['salary']) {
                    $query->orWhereRaw("($type) = ?", ['salary_payment']);
                }
                if ($canVendor) {
                    $query->orWhereRaw("($type) = ?", ['vendor_payment']);
                }
                $query->orWhere(function (Builder $checks) use ($type, $sources): void {
                    $checks->whereRaw("($type) = ?", ['check_event'])
                        ->whereIn('instrument.id', $sources['checks']);
                });
            })
            ->select('vb.id');
    }
}
