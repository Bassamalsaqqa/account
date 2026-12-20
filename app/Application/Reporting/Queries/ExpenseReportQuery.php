<?php

declare(strict_types=1);

namespace App\Application\Reporting\Queries;

use App\Application\Reporting\DTO\ReportFilters;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Security\ReportingGuard;
use App\Application\Reporting\Support\ExpenseReportHelper;
use App\Application\Reporting\Support\OperationalReportRead as Read;
use App\Models\Company;
use App\Models\User;
use App\Services\Phase7\Phase7FinancialRead;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class ExpenseReportQuery
{
    public function __construct(private ReportingGuard $guard) {}

    /** @param ReportFilters|array<string,mixed> $filters */
    public function execute(Company $company, ReportFilters|array $filters = [], ?User $actor = null): ReportResult
    {
        $company = $this->guard->company($company, $actor);
        $permissions = ['reports.expenses.view', 'money.expense.view'];
        $authority = $this->guard->readPermissions($company, $actor, $permissions);
        $f = ExpenseReportHelper::filters($company, $filters);
        $canCost = in_array('purchasing.cost.view', $authority, true);
        $isLanded = $f->status === 'landed_cost';
        if ($isLanded) {
            if (! $canCost) {
                throw new AuthorizationException('Landed costs require purchasing cost access.');
            }
            $permissions[] = 'purchasing.cost.view';
        }
        ExpenseReportHelper::validateFilters($company, $f);
        $sources = DB::table('expenses as s')->where('s.company_id', $company->id)
            ->whereIn('s.id', app(Phase7FinancialRead::class)->visibleExpenseIds((int) $company->id));
        foreach (['vendor_id' => $f->vendorId, 'category_id' => $f->categoryId, 'money_account_id' => $f->moneyAccountId,
            'currency_code' => $f->currencyCode, 'classification' => $f->status] as $field => $value) {
            if ($value !== null) {
                $sources->where('s.'.$field, $value);
            }
        }
        $legs = Read::eventLegs($sources, $company, 'expense', 'expense_date', [
            'expense_number' => 'expense_number', 'category_id' => 'category_id', 'category_snapshot' => 'category_snapshot',
            'vendor_snapshot' => 'vendor_snapshot', 'payee_name' => 'payee_name', 'description' => 'description',
            'classification' => 'classification', 'currency_code' => 'currency_code', 'amount' => 'amount',
            'base_amount' => 'base_amount', 'payment_method' => 'payment_method', 'exchange_rate' => 'exchange_rate'])
            ->whereBetween('date', [$f->period->startDate, $f->period->endDate]);
        $events = DB::query()->fromSub($legs, 'expense_events')->select('id', 'public_id', 'date', 'is_reversal', 'expense_number',
            'category_id', 'category_snapshot', 'vendor_snapshot', 'payee_name', 'description', 'classification', 'currency_code',
            'payment_method', 'exchange_rate')->selectRaw('CASE WHEN is_reversal=1 THEN -amount ELSE amount END AS amount')
            ->selectRaw('CASE WHEN is_reversal=1 THEN -base_amount ELSE base_amount END AS base_amount');
        $target = DB::query()->fromSub($events, 'signed_expenses');
        $group = $f->grouping ?? 'category';
        $categoryCode = "JSON_UNQUOTE(JSON_EXTRACT(category_snapshot,'$.code'))";
        if (in_array($group, ['fuel', 'delivery', 'transport'], true)) {
            $target->whereRaw("LOWER($categoryCode)=?", [$group]);
        } elseif ($group === 'type') {
            $target->whereRaw("LOWER($categoryCode) IN ('fuel','delivery','transport')");
        }

        $summary = (clone $target)->selectRaw("COUNT(*) AS legs_count, COALESCE(SUM(base_amount), 0) AS total_base,
            COALESCE(SUM(CASE WHEN LOWER($categoryCode) = 'fuel' THEN base_amount END), 0) AS fuel,
            COALESCE(SUM(CASE WHEN LOWER($categoryCode) = 'delivery' THEN base_amount END), 0) AS delivery,
            COALESCE(SUM(CASE WHEN LOWER($categoryCode) = 'transport' THEN base_amount END), 0) AS transport")->get()->sole();
        $totals = [
            ($isLanded ? 'landed_cost_clearing_base' : 'ordinary_operating_expense_base') => Read::decimal((string) $summary->total_base),
            ($isLanded ? 'landed_cost_currency_totals' : 'operating_currency_totals') => Read::currencyTotals($target),
            'legs_count' => (int) $summary->legs_count,
            'fuel_total_base' => Read::decimal((string) $summary->fuel),
            'delivery_total_base' => Read::decimal((string) $summary->delivery),
            'transport_total_base' => Read::decimal((string) $summary->transport),
        ];

        if ($group === 'currency') {
            $rows = (clone $target)->selectRaw('currency_code,SUM(amount) AS total_amount')->groupBy('currency_code')->orderBy('currency_code');
            $map = static fn (object $r): array => ['currency_code' => (string) $r->currency_code, 'total_amount' => Read::decimal((string) $r->total_amount)];
        } elseif (in_array($group, ['trend', 'period'], true)) {
            $rows = (clone $target)->selectRaw("DATE_FORMAT(date,'%Y-%m') AS period,SUM(base_amount) AS total_base,COUNT(*) AS transaction_count")
                ->groupByRaw("DATE_FORMAT(date,'%Y-%m')")->orderBy('period');
            $map = static fn (object $r): array => ['period' => (string) $r->period, 'total_base' => Read::decimal((string) $r->total_base), 'transaction_count' => (int) $r->transaction_count];
        } else {
            // Snapshot grouping retains historical category identity even after a rename.
            $rows = (clone $target)->selectRaw("category_id,category_snapshot,$categoryCode AS category_code,SUM(base_amount) AS total_base,COUNT(*) AS transaction_count")
                ->groupBy('category_id', 'category_snapshot')->orderBy('category_id')->orderBy('category_snapshot');
            $map = static fn (object $r): array => ['category_id' => (int) $r->category_id,
                'category_name' => ExpenseReportHelper::extractCategoryName(Read::snapshot($r->category_snapshot)),
                'category_code' => (string) $r->category_code, 'total_base' => Read::decimal((string) $r->total_base), 'transaction_count' => (int) $r->transaction_count];
        }

        $result = Read::result('expenses.summary', $company, $f, DB::query()->fromSub($rows, 'grouped_expenses'), $totals, $map,
            ['landed_cost_segregated' => true, 'cost_redacted' => ! $canCost]);
        $this->guard->authorize($company, $actor, $permissions);

        return $result;
    }
}
