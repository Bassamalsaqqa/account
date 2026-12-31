<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Actions\Payroll\ReverseEmployeeAdvanceAction;
use App\Actions\Payroll\ReverseSalaryEntryAction;
use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Application\AI\Insights\StatementPolicy;
use App\Models\AiCompanyPolicy;
use App\Models\Employee;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStaffReportsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['staff_report_version' => 1];

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->parse('2026-12-29 10:00:00 UTC'));
        $this->startWebAssistant();
        $this->tenant();
        $this->employee = $this->employee('001', 'نور أحمد');
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
            'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true,
            'assistant_platform.staff_reports_enabled' => true]);
        $this->allow(StatementPolicy::KEYS);
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    private function employee(string $code, string $name): Employee
    {
        return Employee::create(['code' => $code, 'name' => $name, 'salary_currency_code' => 'ILS',
            'default_salary' => '9876.54', 'notes' => 'PRIVATE_NOTE', 'phone' => '5550000000', 'created_by' => $this->owner->id]);
    }

    /** @param list<string> $keys */
    private function allow(array $keys): void
    {
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
            'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => $keys],
        ]]);
    }

    /** @return array<string,mixed> */
    private function page(): array
    {
        return self::VERSION + ['request_key' => (string) Str::uuid(), 'metric' => 'payroll.statement',
            'party_code' => '001', 'party_id' => null, 'page' => 1, 'currency' => 'ILS',
            'from' => '2026-12-01', 'to' => '2026-12-29'];
    }

    /** @return array<string,mixed> */
    private function search(string $query = '00'): array
    {
        return self::VERSION + ['request_key' => (string) Str::uuid(), 'query' => $query];
    }

    public function test_cash_and_net_salary_events_keep_separate_cutoff_balances_and_signed_reversals(): void
    {
        $common = ['employee_id' => $this->employee->id, 'currency_code' => 'ILS', 'exchange_rate' => '1'];
        $cash = $common + ['payment_method' => 'cash', 'money_account_id' => $this->cash->id];
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, $cash + [
            'advance_date' => '2026-12-01', 'amount' => '20.15', 'idempotency_key' => 'staff-advance',
        ]);
        $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, $common + [
            'recognition_date' => '2026-12-10', 'period_start' => '2026-12-01', 'period_end' => '2026-12-10',
            'base_salary' => '100.12', 'advances' => [['advance_id' => $advance->id, 'allocated_amount' => '10.01']],
            'idempotency_key' => 'staff-entry',
        ]);
        $payment = app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, $cash + [
            'payment_date' => '2026-12-11', 'amount' => '40.02', 'idempotency_key' => 'staff-payment',
            'allocations' => [['salary_entry_id' => $entry->id, 'allocated_amount' => '40.02']],
        ]);
        app(ReverseSalaryPaymentAction::class)->execute($payment, $this->owner, 'Correction', '2026-12-13');
        app(ReverseSalaryEntryAction::class)->execute($entry, $this->owner, 'Correction', '2026-12-14');
        app(ReverseEmployeeAdvanceAction::class)->execute($advance, $this->owner, 'Correction', '2026-12-15');

        $batches = DB::table('posting_batches')->count();
        $this->api('staff_reports/read', ['from' => '2026-12-12', 'to' => '2026-12-12'] + $this->page())
            ->assertOk()->assertJsonPath('rows', [])->assertJsonPath('summary.salary_outstanding', '50.09')
            ->assertJsonPath('summary.advance_outstanding', '10.14');
        $first = $this->api('staff_reports/read', $this->page())->assertOk()->assertHeader('X-Assistant-Shop-Date', '2026-12-29')
            ->assertJsonPath('kind', 'staff_statement')->assertJsonPath('staff_report_version', 1)
            ->assertJsonPath('company.id', $this->company->public_id)->assertJsonPath('actor.id', $this->owner->public_id)
            ->assertJsonPath('party', ['id' => $this->employee->public_id, 'label' => 'نور أحمد'])->assertJsonPath('party_code', '001')
            ->assertJsonPath('total', 6)->assertJsonPath('summary.salary_outstanding', '0.00')
            ->assertJsonPath('summary.advance_outstanding', '0.00')->assertDontSee('PRIVATE_NOTE')
            ->assertDontSee('5550000000')->assertDontSee('9876.54')->assertDontSee('Correction')->json('rows');
        self::assertSame(['employee_advance', 'salary_entry', 'salary_payment', 'salary_payment_reversal', 'salary_entry_reversal'],
            array_column($first, 'type'));
        self::assertSame(['20.15', '90.11', '40.02', '-40.02', '-90.11'], array_column($first, 'amount'));
        self::assertSame([$advance->advance_number, $entry->salary_number, $payment->payment_number,
            $payment->payment_number, $entry->salary_number], array_column($first, 'number'));
        $selected = ['party_id' => $this->employee->public_id];
        $this->api('staff_reports/read', ['page' => 2] + $selected + $this->page())->assertOk()
            ->assertJsonPath('rows', [['date' => '2026-12-15', 'type' => 'employee_advance_reversal',
                'number' => $advance->advance_number, 'amount' => '-20.15']]);
        $this->api('staff_reports/read', ['page' => 3] + $selected + $this->page())->assertUnprocessable();
        $this->api('staff_reports/read', ['currency' => 'USD'] + $this->page())->assertOk()->assertJsonPath('rows', [])
            ->assertJsonPath('summary', ['salary_outstanding' => '0.00', 'advance_outstanding' => '0.00']);
        self::assertSame($batches, DB::table('posting_batches')->count());
        Http::assertNothingSent();
    }

    public function test_fully_offset_salary_and_its_reversal_are_zero_without_hiding_the_advance(): void
    {
        $common = ['employee_id' => $this->employee->id, 'currency_code' => 'ILS', 'exchange_rate' => '1'];
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, $common + [
            'payment_method' => 'cash', 'money_account_id' => $this->cash->id, 'advance_date' => '2026-12-01',
            'amount' => '12.34', 'idempotency_key' => 'offset-advance',
        ]);
        $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, $common + [
            'recognition_date' => '2026-12-02', 'period_start' => '2026-12-01', 'period_end' => '2026-12-02',
            'base_salary' => '12.34', 'advances' => [['advance_id' => $advance->id, 'allocated_amount' => '12.34']],
            'idempotency_key' => 'offset-entry',
        ]);
        app(ReverseSalaryEntryAction::class)->execute($entry, $this->owner, 'Correction', '2026-12-03');

        $request = ['party_id' => $this->employee->public_id] + $this->page();
        $this->api('staff_reports/read', $request)->assertOk()->assertJsonPath('rows.1.type', 'salary_entry')
            ->assertJsonPath('rows.1.amount', '0.00')->assertJsonPath('rows.2.type', 'salary_entry_reversal')
            ->assertJsonPath('rows.2.amount', '0.00')->assertJsonPath('summary.salary_outstanding', '0.00')
            ->assertJsonPath('summary.advance_outstanding', '12.34');
        $this->api('staff_reports/read', $request)->assertConflict()->assertJsonMissingPath('rows');
    }

    public function test_same_name_search_returns_both_codes_and_selection_ids(): void
    {
        $other = $this->employee('002', 'نور أحمد');
        $this->api('staff_reports/search', $this->search('نور أحمد'))->assertOk()->assertJsonPath('matches', [
            ['id' => $this->employee->public_id, 'code' => '001', 'label' => 'نور أحمد'],
            ['id' => $other->public_id, 'code' => '002', 'label' => 'نور أحمد'],
        ]);
    }

    public function test_search_uses_literal_case_and_code_point_order_independent_of_shop_collation(): void
    {
        $this->employee('a1', 'Mixed One');
        $this->employee('Z1', 'Mixed Two');
        $this->employee('ab123', 'Test');
        $this->api('staff_reports/search', $this->search('Ab'))->assertOk()->assertJsonPath('matches', []);
        $matches = $this->api('staff_reports/search', $this->search('Mi'))->assertOk()->json('matches');
        self::assertSame(['Z1', 'a1'], array_column($matches, 'code'));
    }

    public function test_search_is_literal_bounded_and_tenant_scoped_and_selection_cannot_follow_a_reassigned_code(): void
    {
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة', 'name_en' => 'Other', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        $foreign = $this->employee('001', 'نور أخرى');
        $this->tenant();
        $this->employee('000', 'نور سابقة')->update(['active' => false]);
        foreach (['006', '003', '005', '002', '004'] as $code) {
            $this->employee($code, 'Staff '.$code);
        }
        $this->employee('A%_1', 'Literal');
        $request = $this->search('نو');
        $this->api('staff_reports/search', $request)->assertOk()->assertJsonPath('kind', 'staff_matches')
            ->assertJsonPath('query', 'نو')->assertJsonPath('request_key', $request['request_key'])
            ->assertJsonPath('matches', [['id' => $this->employee->public_id, 'code' => '001', 'label' => 'نور أحمد']])
            ->assertJsonPath('more', false)->assertDontSee('PRIVATE_NOTE')->assertDontSee('5550000000')->assertDontSee('9876.54');
        $this->api('staff_reports/search', $request)->assertConflict()->assertJsonMissingPath('matches');
        $this->api('staff_reports/read', ['request_key' => $request['request_key']] + $this->page())->assertConflict();
        $matches = $this->api('staff_reports/search', $this->search())->assertOk()->assertJsonPath('more', true)->json('matches');
        self::assertSame(['001', '002', '003', '004', '005'], array_column($matches, 'code'));
        $this->api('staff_reports/search', $this->search('%_'))->assertOk()->assertJsonPath('matches', []);
        $this->api('staff_reports/search', $this->search('A%'))->assertOk()->assertJsonPath('matches.0.code', 'A%_1');
        $this->api('staff_reports/read', ['party_id' => $foreign->public_id] + $this->page())->assertUnprocessable();
        $this->tenant();
        $this->employee->update(['code' => 'OLD']);
        $replacement = $this->employee('001', 'Replacement');
        $this->api('staff_reports/read', ['party_id' => $matches[0]['id']] + $this->page())
            ->assertUnprocessable()->assertDontSee($replacement->public_id)->assertJsonMissingPath('summary');
        $this->tenant();
        $replacement->update(['name' => "Hidden\u{200B}"]);
        $this->api('staff_reports/search', $this->search())->assertUnprocessable()->assertJsonMissingPath('matches');
        $this->api('staff_reports/read', $this->page())->assertUnprocessable()->assertJsonMissingPath('party');
    }

    public function test_release_gates_opt_in_budget_and_trade_protocol_are_independent(): void
    {
        foreach ([false, 'true', 1] as $flag) {
            config(['assistant_platform.staff_reports_enabled' => $flag]);
            $this->api('staff_reports/capabilities', self::VERSION)->assertNotFound();
        }
        config(['assistant_platform.staff_reports_enabled' => true, 'assistant_platform.statements_enabled' => false]);
        $this->api('staff_reports/search', $this->search())->assertNotFound();
        config(['assistant_platform.statements_enabled' => true]);
        $this->api('staff_reports/capabilities', self::VERSION)->assertOk()->assertJsonPath('kind', 'staff_report_capabilities')
            ->assertJsonPath('metrics', ['payroll.statement']);
        $this->api('statements/capabilities', ['statement_version' => 1])->assertOk()->assertJsonPath('metrics', StatementPolicy::TRADE_KEYS);
        $trade = $this->page();
        unset($trade['staff_report_version']);
        $this->api('statements/read', ['statement_version' => 1] + $trade)->assertBadRequest();
        $this->tenant();
        $this->allow(StatementPolicy::TRADE_KEYS);
        $this->api('staff_reports/capabilities', self::VERSION)->assertOk()->assertJsonPath('metrics', []);
        $this->api('staff_reports/search', $this->search())->assertForbidden()->assertJsonMissingPath('matches');
        $this->api('staff_reports/read', $this->page())->assertForbidden()->assertJsonMissingPath('rows');
        $this->tenant();
        $this->allow(['payroll.statement']);
        DB::table('assistant_platform')->where('id', 1)->update(['ceiling' => 0]);
        $this->api('staff_reports/search', $this->search())->assertStatus(503)->assertJsonMissingPath('matches');
        Http::assertNothingSent();
    }

    /** @return iterable<string,array{string}> */
    public static function permissions(): iterable
    {
        foreach (['employees.view', 'payroll.salary.view', 'reports.payroll.view', 'ai.assistant.use'] as $permission) {
            yield $permission => [$permission];
        }
    }

    #[DataProvider('permissions')]
    public function test_current_grants_are_required_after_selection(string $permission): void
    {
        $id = $this->api('staff_reports/search', $this->search())->assertOk()->json('matches.0.id');
        $this->tenant();
        $this->owner->roles()->firstOrFail()->revokePermissionTo($permission);
        $this->api('staff_reports/search', $this->search())->assertForbidden()->assertDontSee($id);
        $this->api('staff_reports/read', ['party_id' => $id] + $this->page())->assertForbidden()->assertJsonMissingPath('rows');
    }
}
