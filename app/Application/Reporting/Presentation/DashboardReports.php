<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Models\Company;
use App\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;

final class DashboardReports
{
    /** The daily home reads only what it displays. Canonical reports retain all
     * source permissions, posted-event provenance and exact currency arithmetic.
     *
     * @return array<string, mixed>
     */
    public function readHome(Company $company, string $preset, ?string $from = null, ?string $to = null): array
    {
        $guard = app(ReportingGuard::class);
        $company = $guard->company($company);
        $authority = $guard->permissionNames(auth()->user());
        $period = $preset === 'this_month'
            ? ReportPeriod::monthToDateComparison($company)['current']
            : ($preset === 'custom' ? ReportPeriod::custom($from ?? '', $to ?? '', $company) : ReportPeriod::fromPreset($preset, $company));
        $today = ReportPeriod::fromPreset('today', $company);
        $registry = app(ReportRegistry::class);
        $currency = (string) $company->base_currency_code;
        $output = ['activity' => [], 'accounts' => [], 'checks' => null, 'accounts_url' => null,
            'period' => $period->toArray(), 'today' => $today->endDate, 'currency' => $currency];

        foreach (['sales.summary' => 'commercial_net_sales_base', 'purchases.summary' => 'net_purchases_base'] as $key => $field) {
            $filters = ['period' => $period->toArray(), 'per_page' => 1];
            try {
                $result = $registry->executeHome($company, $key, $filters);
            } catch (AuthorizationException) {
                continue;
            }
            $output['activity'][$key] = ['display' => SalesMoneyFormatter::displayMoney((string) $result->totals[$field], $currency),
                'currency' => $currency, 'url' => route('reports.show', ['reportKey' => $key, 'filters' => $filters])];
        }

        $filters = ['period' => $today->toArray(), 'per_page' => 50];
        try {
            $balances = $registry->executeHome($company, 'money.balances', $filters);
            foreach ($balances->rows as $row) {
                $output['accounts'][] = ['name' => $row['name'], 'type' => $row['account_type'],
                    'currency' => $row['currency_code'], 'display' => $row['balance_currency'] === null ? null
                        : SalesMoneyFormatter::displayMoney((string) $row['balance_currency'], (string) $row['currency_code'])];
            }
            $output['accounts_url'] = route('reports.show', ['reportKey' => 'money.balances', 'filters' => $filters]);
        } catch (AuthorizationException) {
            // Restricted balances are absent, never serialized as hidden values.
        }

        $filters = ['period' => $today->toArray(), 'per_page' => 1, 'status' => 'received', 'grouping' => 'incoming'];
        try {
            $checks = $registry->executeTotals($company, 'money.checks', $filters);
            $output['checks'] = ['amounts' => [], 'url' => route('reports.show', ['reportKey' => 'money.checks', 'filters' => $filters])];
            foreach ($checks->totals['currency_totals'] as $code => $amount) {
                $output['checks']['amounts'][] = ['currency' => $code, 'display' => SalesMoneyFormatter::displayMoney((string) $amount, (string) $code)];
            }
        } catch (AuthorizationException) {
            // A tenant's check permission is independent of cash/bank visibility.
        }

        $output['receipts_url'] = $output['activity'] !== [] && $registry->allows($company, 'money.receipts')
            ? route('reports.show', ['reportKey' => 'money.receipts', 'filters' => ['period' => $period->toArray()]])
            : null;
        // These links list documents, including drafts and voids. They never contribute to period totals.
        $output['recent'] = [];
        if (in_array('sales.invoice.view', $authority, true)) {
            $range = $output['activity'] !== [] ? $period : $today;
            $recent = SalesInvoice::where('company_id', $company->id)
                ->whereBetween('issue_date', [$range->startDate, $range->endDate])
                ->orderByDesc('issue_date')->orderByDesc('id')->limit(3)
                ->get(['public_id', 'invoice_number', 'issue_date', 'status', 'document_locale',
                    'customer_snapshot', 'grand_total_currency', 'currency_code']);
            foreach ($recent as $invoice) {
                $output['recent'][] = [
                    'public_id' => $invoice->public_id,
                    'number' => $invoice->invoice_number,
                    'party' => $invoice->snapshotCustomerName(),
                    'day' => substr((string) $invoice->issue_date, 0, 10),
                    'amount' => SalesMoneyFormatter::displayMoney($invoice->grand_total_currency, $invoice->currency_code),
                    'currency' => $invoice->currency_code,
                    'status' => $invoice->isPosted() ? 'posted' : ($invoice->isVoid() ? 'voided' : 'draft'),
                ];
            }
        }

        if ($authority !== $guard->readPermissions($company, auth()->user())) {
            throw new AuthorizationException('Dashboard authority changed during report retrieval.');
        }

        return $output;
    }

    /** @return array<string, mixed> */
    public function read(Company $company, string $preset, ?string $from = null, ?string $to = null, bool $includeAdditionalPositions = true): array
    {
        $guard = app(ReportingGuard::class);
        $company = $guard->company($company);
        $authority = $guard->permissionNames(auth()->user());
        $monthToDate = $preset === 'this_month' ? ReportPeriod::monthToDateComparison($company) : null;
        $period = $monthToDate['current'] ?? ($preset === 'custom' ? ReportPeriod::custom($from ?? '', $to ?? '', $company) : ReportPeriod::fromPreset($preset, $company));
        $today = ReportPeriod::fromPreset('today', $company);
        $registry = app(ReportRegistry::class);
        $presenter = app(ReportPresenter::class);
        $currency = (string) $company->base_currency_code;
        $groups = [
            'activity' => ['sales.summary', 'profit', 'expenses.summary', 'purchases.summary'],
            'positions' => ['customers.balances', 'vendors.balances', 'money.balances', 'money.checks', 'inventory.valuation', 'payroll.summary'],
            'alerts' => ['customers.overdue', 'purchases.unpaid', 'money.due-checks', 'money.returned-checks', 'inventory.low-stock', 'inventory.expiry', 'payroll.unpaid'],
        ];
        $output = ['activity' => [], 'positions' => [], 'alerts' => [], 'today' => $today->endDate,
            'period' => $period->toArray(), 'currency' => (string) $company->base_currency_code,
            'comparison' => null, 'attention' => [], 'company_name' => $company->displayName()];
        foreach ($groups as $group => $keys) {
            foreach ($keys as $key) {
                // Registry execution already checks fresh source permissions before any
                // report query. Do not repeat that same check just to discover a card.
                $definition = $registry->definition($key);
                $filters = ['per_page' => 5];
                if (! $definition['current']) {
                    $filters['period'] = ($group === 'activity' ? $period : $today)->toArray();
                }
                // Secondary positions are links on the initial dashboard. Their full
                // canonical report runs when opened, rather than loading hidden cards.
                if (! $includeAdditionalPositions && $group === 'positions'
                    && in_array($key, ['money.checks', 'inventory.valuation', 'payroll.summary'], true)) {
                    if ($registry->allows($company, $key)) {
                        $output[$group][$key] = ['title' => $registry->title($key), 'totals' => [], 'metrics' => [],
                            'url' => route('reports.show', ['reportKey' => $key, 'filters' => $filters])];
                    }

                    continue;
                }
                try {
                    $result = $registry->execute($company, $key, $filters);
                } catch (AuthorizationException $exception) {
                    continue;
                }
                $output[$group][$key] = ['title' => $registry->title($key),
                    'totals' => $presenter->totals($result->totals, (string) $company->base_currency_code),
                    'metrics' => $this->metrics($key, $result->totals, (string) $company->base_currency_code),
                    'url' => route('reports.show', ['reportKey' => $key, 'filters' => $filters])];
                if ($group === 'alerts') {
                    $count = $this->alertCount($key, $result->totals, $result->pagination);
                    if ($count > 0) {
                        $output['attention'][] = ['key' => $key, 'title' => $registry->title($key), 'count' => $count,
                            'url' => $output[$group][$key]['url'], 'metrics' => $output[$group][$key]['metrics']];
                    }
                }
                if ($key === 'sales.summary') {
                    $previous = $monthToDate['previous'] ?? $period->previous();
                    try {
                        $prior = $registry->execute($company, $key, ['per_page' => 1, 'period' => $previous->toArray()]);
                        $currentAmount = BigDecimal::of((string) ($result->totals['net_sales_base'] ?? '0'));
                        $priorAmount = BigDecimal::of((string) ($prior->totals['net_sales_base'] ?? '0'));
                        $difference = $currentAmount->minus($priorAmount);
                        $maximum = BigDecimal::max($currentAmount->abs(), $priorAmount->abs());
                        $output['comparison'] = ['current' => (string) $currentAmount, 'previous' => (string) $priorAmount,
                            'current_display' => SalesMoneyFormatter::displayMoney($currentAmount, $currency),
                            'previous_display' => SalesMoneyFormatter::displayMoney($priorAmount, $currency),
                            'difference_display' => SalesMoneyFormatter::displayMoney($difference->abs(), $currency),
                            'direction' => $difference->getSign(), 'previous_period' => $previous->toArray(),
                            'month_to_date' => $monthToDate !== null, 'unequal_days' => $monthToDate['unequal_days'] ?? false,
                            'percent' => ! ($monthToDate['unequal_days'] ?? false) && $priorAmount->isPositive() ? (string) $difference->multipliedBy(100)->dividedBy($priorAmount, 2, RoundingMode::HALF_UP) : null,
                            'current_width' => $maximum->isZero() ? '0' : (string) $currentAmount->abs()->multipliedBy(100)->dividedBy($maximum, 2, RoundingMode::HALF_UP),
                            'previous_width' => $maximum->isZero() ? '0' : (string) $priorAmount->abs()->multipliedBy(100)->dividedBy($maximum, 2, RoundingMode::HALF_UP),
                            'url' => $output[$group][$key]['url']];
                    } catch (AuthorizationException) {
                        // Final authority check below refuses every earlier result after revocation.
                    }
                }
            }
        }

        if ($authority !== $guard->readPermissions($company, auth()->user())) {
            throw new AuthorizationException('Dashboard authority changed during report retrieval.');
        }

        return $output;
    }

    /** Selected canonical aggregates only; no mixed-currency summation or hidden fields.
     * @param  array<string, mixed>  $totals
     * @return list<array{key:string,value:string,display:string,currency:string}>
     */
    private function metrics(string $key, array $totals, string $currency): array
    {
        $fields = match ($key) {
            'sales.summary' => ['net_sales_base', 'original_invoice_count', 'average_invoice_base'],
            'purchases.summary' => ['net_purchases_base', 'purchase_count'],
            'profit' => ['net_profit', 'gross_profit', 'operating_expenses'],
            'expenses.summary' => ['ordinary_operating_expense_base'],
            'customers.balances', 'customers.overdue' => ['outstanding_by_currency'],
            'vendors.balances' => ['balance_by_currency'],
            'money.balances' => ['total_base_balance', 'currency_balances'],
            'inventory.valuation' => ['total_valuation'],
            'payroll.summary', 'payroll.unpaid' => ['unpaid_salary_by_currency'],
            'purchases.unpaid' => ['outstanding_by_currency'],
            default => [],
        };
        $out = [];
        foreach ($fields as $field) {
            $value = $totals[$field] ?? null;
            if (is_array($value)) {
                foreach ($value as $code => $amount) {
                    if (preg_match('/^[A-Z]{3}$/D', (string) $code) && (is_string($amount) || is_int($amount))) {
                        $out[] = ['key' => $field, 'value' => (string) $amount, 'display' => SalesMoneyFormatter::displayMoney($amount, (string) $code), 'currency' => (string) $code];
                    }
                }
            } elseif (is_string($value) || is_int($value)) {
                $isCount = str_contains($field, 'count');
                $out[] = ['key' => $field, 'value' => (string) $value,
                    'display' => $isCount ? (string) $value : SalesMoneyFormatter::displayMoney($value, $currency), 'currency' => $isCount ? '' : $currency];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $totals
     * @param  array<string, mixed>|null  $pagination
     */
    private function alertCount(string $key, array $totals, ?array $pagination): int
    {
        if ($key === 'inventory.expiry') {
            return (int) ($totals['expired_count'] ?? 0) + (int) ($totals['soon_count'] ?? 0);
        }
        $field = match ($key) {
            'customers.overdue' => 'overdue_invoice_count',
            'inventory.low-stock' => 'total_alert_count',
            'purchases.unpaid' => 'unpaid_purchase_count',
            'money.due-checks', 'money.returned-checks' => 'total_checks',
            default => '',
        };

        return (int) ($totals[$field] ?? $pagination['total'] ?? 0);
    }
}
