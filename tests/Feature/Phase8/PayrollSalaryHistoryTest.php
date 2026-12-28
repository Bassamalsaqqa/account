<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Actions\Payroll\ReverseEmployeeAdvanceAction;
use App\Actions\Payroll\ReverseSalaryEntryAction;
use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Application\Reporting\Exceptions\InvalidReportFilterException;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Presentation\ReportSummary;
use App\Livewire\Pages\Reporting\ReportView;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\SalaryEntry;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

final class PayrollSalaryHistoryTest extends Phase8TestCase
{
    private const HISTORY = 'payroll.salary-history';

    private const STATEMENT = 'payroll.statement';

    public function test_salary_activity_period_and_cutoff_stay_visible_when_only_the_start_changes(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::withQueryParams(['filters' => ['preset' => 'custom', 'to' => '2026-10-05'] + $this->filters()])
                ->test(ReportView::class, ['reportKey' => self::HISTORY]);
            foreach (['2026-09-01', '2026-10-01'] as $from) {
                $page->set('filters.from', $from)->call('applyFilters')->assertHasNoErrors();
                $scope = strip_tags(str($page->html())->after('<dl data-report-scope')->before('</dl>')->toString());
                $this->assertStringContainsString(__('reports.scope_period'), $scope);
                $this->assertStringContainsString("$from — 2026-10-05", $scope);
                $this->assertStringContainsString(__('reports.scope_cutoff'), $scope);
                $this->assertSame(2, substr_count($scope, '2026-10-05'));
                parse_str((string) parse_url($page->viewData('exportUrl'), PHP_URL_QUERY), $query);
                $this->assertSame($from, $query['filters']['from']);
                $this->assertSame('2026-10-05', $query['filters']['to']);
            }
        }
    }

    public function test_advance_and_its_reversal_appear_only_on_the_statement_and_its_csv(): void
    {
        $advance = $this->postAdvance();
        app(ReverseEmployeeAdvanceAction::class)->execute($advance, $this->owner, 'Correction', '2026-09-05');
        $registry = app(ReportRegistry::class);
        $filters = $this->filters();

        $statement = $registry->execute($this->company, self::STATEMENT, $filters);
        $this->assertSame(self::STATEMENT, $statement->reportType);
        $events = ['employee_advance', 'employee_advance_reversal'];
        $this->assertSame($events, array_column($statement->rows, 'event_type'));
        $this->assertSame(['20.000000', '-20.000000'], array_column($statement->rows, 'amount'));
        $this->assertSame($events, array_column($this->csvRows(self::STATEMENT, $filters), 'event_type'));
        $this->assertSame([], $this->csvRows(self::HISTORY, $filters));

        $history = $registry->execute($this->company, self::HISTORY, $filters);
        $this->assertSame([], $history->rows);
        $this->assertSame(0, $history->pagination['total']);
        $this->assertSame(0, $history->totals['events_count']);
        $this->assertSame([], $history->totals['outstanding_salary_by_currency']);
        $this->assertArrayNotHasKey('outstanding_advance_by_currency', $history->totals);
    }

    public function test_salary_history_filters_before_paging_and_preserves_as_of_payable_and_signed_csv_legs(): void
    {
        $advance = $this->postAdvance();
        $salary = $this->postSalary($advance);
        $payment = app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'payment_date' => '2026-10-05',
            'currency_code' => 'USD', 'exchange_rate' => '3.5', 'amount' => '40',
            'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id,
            'allocations' => [['salary_entry_id' => $salary->id, 'allocated_amount' => '40']],
            'idempotency_key' => 'history-payment',
        ]);
        app(ReverseSalaryPaymentAction::class)->execute($payment, $this->owner, 'Correction', '2026-10-20');
        app(ReverseSalaryEntryAction::class)->execute($salary, $this->owner, 'Correction', '2026-10-21');

        $this->activateUser($this->customActor(['reports.payroll.view', 'employees.view', 'payroll.salary.view']));
        $registry = app(ReportRegistry::class);
        $filters = $this->filters();
        $page = ['per_page' => 1, 'to' => '2026-10-05'] + $filters;
        $first = $registry->execute($this->company, self::HISTORY, $page);
        $this->assertSame(self::HISTORY, $first->reportType);
        $this->assertSame(['outstanding_salary_by_currency', 'events_count'], ReportSummary::answers($first));
        $this->assertSame(['USD' => '50.000000'], $first->totals['outstanding_salary_by_currency']);
        $this->assertArrayNotHasKey('outstanding_advance_by_currency', $first->totals);
        $this->assertSame(2, $first->totals['events_count']);
        $this->assertSame(2, $first->pagination['total']);
        $this->assertSame(2, $first->pagination['last_page']);
        $this->assertSame([$salary->salary_number], array_column($first->rows, 'reference_number'));
        $this->assertSame($this->employee->id, $first->meta['employee_id']);
        $this->assertSame('2026-10-05', $first->meta['as_of_date']);
        $this->assertSame('ILS', $first->currency['base_currency_code']);
        $second = $registry->execute($this->company, self::HISTORY, ['page' => 2] + $page);
        $this->assertSame([$payment->payment_number], array_column($second->rows, 'reference_number'));

        $statement = $registry->execute($this->company, self::STATEMENT, $page);
        $this->assertSame([$advance->advance_number], array_column($statement->rows, 'reference_number'));
        $this->assertSame(3, $statement->totals['events_count']);
        $this->assertSame(['USD' => '10.000000'], $statement->totals['outstanding_advance_by_currency']);
        $this->assertSame($first->totals['outstanding_salary_by_currency'], $statement->totals['outstanding_salary_by_currency']);

        $inverse = $registry->execute($this->company, self::HISTORY, ['from' => '2026-10-20', 'to' => '2026-10-20'] + $filters);
        $this->assertSame(['salary_payment_reversal'], array_column($inverse->rows, 'event_type'));
        $this->assertSame(['USD' => '90.000000'], $inverse->totals['outstanding_salary_by_currency']);

        $events = ['salary_entry', 'salary_payment', 'salary_payment_reversal', 'salary_entry_reversal'];
        $history = $registry->execute($this->company, self::HISTORY, $filters);
        $this->assertSame([], $history->totals['outstanding_salary_by_currency']);
        foreach ([$history->rows, $this->csvRows(self::HISTORY, $filters)] as $rows) {
            $this->assertSame($events, array_column($rows, 'event_type'));
            $this->assertSame(['90.000000', '40.000000', '-40.000000', '-90.000000'], array_column($rows, 'amount'));
            $this->assertSame(['315.000000', '140.000000', '-140.000000', '-315.000000'], array_column($rows, 'base_amount'));
            $this->assertSame(['USD', 'USD', 'USD', 'USD'], array_column($rows, 'currency_code'));
        }
        $this->assertSame(['employee_advance', ...$events], array_column($this->csvRows(self::STATEMENT, $filters), 'event_type'));
    }

    public function test_employee_currency_and_salary_permission_apply_to_both_reports_and_csv(): void
    {
        $this->postSalary();
        $other = Employee::create(['code' => 'EMP-002', 'name' => 'Other employee', 'salary_currency_code' => 'USD', 'created_by' => $this->owner->id]);
        $registry = app(ReportRegistry::class);
        foreach ([self::HISTORY, self::STATEMENT] as $key) {
            foreach ([['employee_id' => $other->id], ['currency_code' => 'ILS']] as $scope) {
                $filters = $scope + $this->filters();
                $result = $registry->execute($this->company, $key, $filters);
                $this->assertSame([], $result->rows);
                $this->assertSame([], $result->totals['outstanding_salary_by_currency']);
                $this->assertSame([], $this->csvRows($key, $filters));
            }
        }

        $this->activateUser($this->customActor(['reports.payroll.view', 'employees.view', 'payroll.advance.manage']));
        foreach ([self::HISTORY, self::STATEMENT] as $key) {
            $this->get(route('reports.export', ['reportKey' => $key, 'filters' => $this->filters()]))->assertForbidden();
            try {
                $registry->execute($this->company, $key, $this->filters());
                $this->fail("Salary access required for {$key}");
            } catch (AuthorizationException) {
                $this->assertFalse($registry->allows($this->company, $key));
            }
        }
    }

    public function test_salary_history_rejects_a_foreign_employee_before_export_or_execution(): void
    {
        $context = app(CompanyContext::class);
        $context->clear();
        $owner = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $context->setCompany($company, $owner);
        $foreign = Employee::create(['code' => 'EMP-001', 'name' => 'Foreign employee', 'salary_currency_code' => 'ILS', 'created_by' => $owner->id]);
        $this->activateUser($this->owner);

        $filters = ['employee_id' => $foreign->id] + $this->filters();
        $this->get(route('reports.export', ['reportKey' => self::HISTORY, 'filters' => $filters]))->assertStatus(422);
        $this->expectException(InvalidReportFilterException::class);
        app(ReportRegistry::class)->execute($this->company, self::HISTORY, $filters);
    }

    private function postAdvance(): EmployeeAdvance
    {
        return app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'advance_date' => '2026-09-01',
            'currency_code' => 'USD', 'exchange_rate' => '3.5', 'amount' => '20',
            'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id,
            'idempotency_key' => 'history-advance',
        ]);
    }

    private function postSalary(?EmployeeAdvance $advance = null): SalaryEntry
    {
        return app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'recognition_date' => '2026-09-30',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
            'currency_code' => 'USD', 'exchange_rate' => '3.5', 'base_salary' => '100',
            'advances' => $advance === null ? [] : [['advance_id' => $advance->id, 'allocated_amount' => '10']],
            'idempotency_key' => 'history-salary',
        ]);
    }

    /** @return array<string, int|string> */
    private function filters(): array
    {
        return ['employee_id' => $this->employee->id, 'currency_code' => 'USD', 'from' => '2026-09-01', 'to' => '2026-10-21'];
    }

    /**
     * @param  array<string, int|string>  $filters
     * @return list<array<string, string|null>>
     */
    private function csvRows(string $key, array $filters): array
    {
        $csv = $this->get(route('reports.export', ['reportKey' => $key, 'filters' => $filters]))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\r\n", rtrim(substr($csv, 3), "\r\n"));
        $keys = array_column(app(ReportRegistry::class)->definition($key)['columns'], 'key');
        $this->assertCount(count($keys), str_getcsv(array_shift($lines), ',', '"', ''));

        return array_map(static fn (string $line): array => array_combine($keys, str_getcsv($line, ',', '"', '')), $lines);
    }
}
