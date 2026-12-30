<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Actions\Payroll\ReverseEmployeeAdvanceAction;
use App\Actions\Payroll\ReverseSalaryEntryAction;
use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Records\PayrollHistory;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPayrollReversalsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private Employee $employee;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true]);
        $this->context();
        $this->today = now($this->company->timezone)->toDateString();
        $this->employee = Employee::create(['company_id' => $this->company->id, 'created_by' => $this->owner->id,
            'active' => true, 'code' => 'E01', 'name' => 'Test Clerk', 'default_salary' => '100.00', 'salary_currency_code' => 'ILS']);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    private function prepare(string $action): TestResponse
    {
        $form = $action === 'employee.advance'
            ? ['account' => $this->cash->name_ar, 'amount' => '20.00']
            : ['period_start' => $this->today, 'period_end' => $this->today, 'base_salary' => '100.00',
                'bonus' => '0.00', 'deduction' => '0.00', 'advance_number' => DB::table('employee_advances')->sole()->advance_number,
                'advance_amount' => '20.00'];

        return $this->api('payroll/prepare', ['payroll_version' => 1, 'request_key' => (string) Str::uuid(),
            'action' => $action, 'form' => ['employee_code' => 'E01'] + $form]);
    }

    /** @return array<string,mixed> */
    private function confirm(string $action): array
    {
        $review = $this->prepare($action)->assertOk()->json();
        $input = ['protocol_version' => 1, 'payroll_version' => 1, 'request_key' => (string) Str::uuid(),
            'client_event_id' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);
        $event = $input + ['payload_digest' => Json::computeDigest($input)];
        $this->api('payroll/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->context();

        return Arr::only($event, ['payroll_version', 'operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
    }

    /** @param array<string,mixed> $proof */
    private function lookup(array $proof): TestResponse
    {
        return $this->api('payroll/status', ['lookup_id' => (string) Str::uuid()] + $proof);
    }

    private function pay(SalaryEntry $entry): SalaryPayment
    {
        return app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'payment_date' => $this->today, 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'amount' => '1.00', 'payment_method' => 'cash', 'money_account_id' => $this->cash->id,
            'allocations' => [['salary_entry_id' => $entry->id, 'allocated_amount' => '1.00']], 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_surviving_salary_blocks_reversed_advance_recovery_and_duplicate_review(): void
    {
        $advance = $this->confirm('employee.advance');
        $this->confirm('salary.entry');
        // Simulate inconsistent imported evidence with an otherwise canonical posted consumer.
        $rows = DB::table('salary_advance_allocations');
        $allocation = (array) $rows->sole();
        $rows->where('id', $allocation['id'])->delete();
        app(ReverseEmployeeAdvanceAction::class)->execute(EmployeeAdvance::query()->sole(), $this->owner, 'Correction', $this->today);
        $rows->insert($allocation);

        $this->lookup($advance)->assertStatus(503)->assertJsonMissingPath('record');
        $this->prepare('employee.advance')->assertStatus(503)->assertJsonMissingPath('review_ref');
        $this->assertDatabaseCount('employee_advances', 1);
    }

    public function test_surviving_payment_and_late_same_day_release_both_block_salary_recovery(): void
    {
        $this->confirm('employee.advance');
        $salary = $this->confirm('salary.entry');
        $entry = SalaryEntry::query()->sole();
        $payment = $this->pay($entry);
        $rows = DB::table('salary_payment_allocations');
        $allocation = (array) $rows->sole();
        $rows->where('id', $allocation['id'])->delete();
        app(ReverseSalaryEntryAction::class)->execute($entry, $this->owner, 'Correction', $this->today);
        $rows->insert($allocation);
        $this->lookup($salary)->assertStatus(503)->assertJsonMissingPath('record');

        $this->context();
        app(ReverseSalaryPaymentAction::class)->execute($payment, $this->owner, 'Late release', $this->today);
        $this->lookup($salary)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_reversed_chain_requires_ordered_business_dates_and_canonical_payment_evidence(): void
    {
        $advance = $this->confirm('employee.advance');
        $salary = $this->confirm('salary.entry');
        $entry = SalaryEntry::query()->sole();
        $payment = app(ReverseSalaryPaymentAction::class)->execute($this->pay($entry), $this->owner, 'Correction', $this->today);
        app(ReverseSalaryEntryAction::class)->execute($entry, $this->owner, 'Correction', $this->today);
        app(ReverseEmployeeAdvanceAction::class)->execute(EmployeeAdvance::query()->sole(), $this->owner, 'Correction', $this->today);
        $this->lookup($advance)->assertOk()->assertHeader('X-Assistant-Record-Status', 'reversed');
        $this->lookup($salary)->assertOk()->assertHeader('X-Assistant-Record-Status', 'reversed');
        $this->prepare('employee.advance')->assertOk();

        $inverse = DB::table('posting_batches')->where('id', $payment->reversal_posting_batch_id);
        $this->context();
        $tomorrow = now($this->company->timezone)->addDay()->toDateString();
        $inverse->update(['posting_date' => $tomorrow]);
        try {
            PayrollHistory::validate($entry->refresh(), $tomorrow);
            self::fail('A later business date cannot release an already reversed salary.');
        } catch (AssistantFault $fault) {
            self::assertSame(503, $fault->status);
        }
        $key = $inverse->value('idempotency_key');
        $inverse->update(['posting_date' => $this->today, 'idempotency_key' => 'wrong-release-key']);
        $this->lookup($salary)->assertStatus(503)->assertJsonMissingPath('record');
        $inverse->update(['idempotency_key' => $key]);
        $this->lookup($salary)->assertOk()->assertHeader('X-Assistant-Record-Status', 'reversed');
        DB::table('salary_payments')->where('id', $payment->id)->update(['request_hash' => str_repeat('0', 64)]);
        $this->lookup($advance)->assertStatus(503)->assertJsonMissingPath('record');
        $this->prepare('employee.advance')->assertStatus(503)->assertJsonMissingPath('review_ref');
    }

    public function test_selection_parent_queries_grow_linearly_with_payments(): void
    {
        $this->confirm('employee.advance');
        $this->confirm('salary.entry');
        $entry = SalaryEntry::query()->sole();
        for ($i = 0; $i < 4; $i++) {
            $this->pay($entry);
        }
        $small = $this->parentQueries($entry, '76.00');
        for ($i = 0; $i < 4; $i++) {
            $this->pay($entry);
        }
        $large = $this->parentQueries($entry, '72.00');
        self::assertGreaterThan(0, $small);
        self::assertLessThanOrEqual(2 * $small, $large);
        self::assertLessThanOrEqual(9, $large);
    }

    private function parentQueries(SalaryEntry $entry, string $expected): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            [, $terms] = PayrollHistory::selection($this->employee, ['salary_number' => $entry->salary_number, 'amount' => '1.00'], $this->today);
            self::assertSame($expected, $terms['outstanding']);

            return count(array_filter(DB::getQueryLog(), static fn ($query) => str_contains($query['query'], 'from `salary_payments`')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
