<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Models\Employee;
use App\Models\SalaryPayment;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPayrollCorrectionsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true,
            'assistant_platform.payroll_reversals_enabled' => true]);
        $this->context();
        $this->today = now($this->company->timezone)->toDateString();
        Employee::create(['company_id' => $this->company->id, 'created_by' => $this->owner->id, 'active' => true,
            'code' => 'E01', 'name' => 'Test Clerk', 'default_salary' => '100.00', 'salary_currency_code' => 'ILS']);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private function event(array $review): array
    {
        $input = ['protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['payroll_version', 'payroll_reversal_version', 'operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @return array<string,mixed> */
    private function original(string $action, string $base = '100.00'): array
    {
        $cash = ['account' => $this->cash->name_ar, 'amount' => '20.01'];
        $form = match ($action) {
            'employee.advance' => $cash,
            'salary.entry' => ['period_start' => $this->today, 'period_end' => $this->today, 'base_salary' => $base,
                'bonus' => '0.00', 'deduction' => '0.00', 'advance_number' => DB::table('employee_advances')->sole()->advance_number,
                'advance_amount' => '20.01'],
            'salary.payment' => $cash + ['salary_number' => DB::table('salary_entries')->sole()->salary_number],
        };
        $review = $this->api('payroll/prepare', ['payroll_version' => 1, 'action' => $action,
            'request_key' => (string) Str::uuid(), 'form' => ['employee_code' => 'E01'] + $form])->assertOk()->json();

        return $this->api('payroll/confirm', $this->event($review))->assertOk()->json();
    }

    /** @param array<string,mixed> $source
     * @param array<string,mixed> $parent */
    private function review(array $source, string $reason = 'تصحيح القيد', array $parent = []): TestResponse
    {
        return $this->api('payroll_reversals/'.($parent ? 'revise' : 'prepare'), ['payroll_reversal_version' => 1,
            'request_key' => (string) Str::uuid(), 'action' => $source['action'].'.reverse',
            'form' => ['number' => $source['record']['number'], 'reason' => $reason]]
            + Arr::only($parent, ['operation_ref', 'review_ref', 'revision']));
    }

    /** @param array<string,mixed> $proof */
    private function lookup(array $proof): TestResponse
    {
        return $this->api((isset($proof['payroll_version']) ? 'payroll' : 'payroll_reversals').'/status',
            ['lookup_id' => (string) Str::uuid()] + Arr::only($proof, ['payroll_version', 'payroll_reversal_version',
                'operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_reversal_cannot_reuse_identifiers_from_original_receipt(): void
    {
        $source = $this->original('employee.advance');
        $event = $this->event($this->review($source)->assertOk()->json());
        $prepareKey = DB::table('assistant_operation_requests')->where('operation_ref', $source['operation_ref'])
            ->where('request_key', '!=', $source['request_key'])->sole()->request_key;
        foreach ([$source['request_key'], $source['client_event_id'], $source['operation_ref'], $source['review_ref'], $prepareKey] as $id) {
            $changed = ['client_event_id' => $id] + Arr::except($event, 'payload_digest');
            $this->api('payroll_reversals/confirm', $changed + ['payload_digest' => Json::computeDigest($changed)])
                ->assertConflict()->assertJsonMissingPath('record');
        }
        $this->assertDatabaseMissing('posting_batches', ['source_type' => 'reversal']);
        $this->api('payroll_reversals/confirm', $event)->assertOk();
        foreach ([$source['review_ref'], $prepareKey] as $id) {
            $this->api('payroll_reversals/status', ['lookup_id' => $id] + Arr::only($event, [
                'payroll_reversal_version', 'operation_ref', 'request_key', 'client_event_id', 'payload_digest',
            ]))->assertConflict()->assertJsonMissingPath('record');
        }
        $this->lookup($event)->assertOk();
    }

    public function test_each_release_requires_its_own_approval_and_preserves_both_histories(): void
    {
        $advance = $this->original('employee.advance');
        $salary = $this->original('salary.entry');
        $pending = $this->event($this->review($salary)->assertOk()->json());
        $payment = $this->original('salary.payment');
        $this->review($advance)->assertUnprocessable();
        $this->review($salary)->assertUnprocessable();
        $review = $this->review($payment)->assertOk()->assertJsonPath('terms.allocation', $salary['record'] + ['amount' => '20.01'])
            ->assertJsonPath('terms.account.id', $this->cash->public_id)->assertJsonMissingPath('private')->json();
        $revised = $this->review($payment, 'Duplicate payment', $review)->assertOk()->json();
        $this->api('payroll_reversals/confirm', $this->event($review))->assertConflict();
        $event = $this->event($revised);
        $receipt = $this->api('payroll_reversals/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonPath('record.number', $payment['record']['number'])->json();
        $this->api('payroll_reversals/confirm', $event)->assertOk()->assertExactJson($receipt);
        $inverse = DB::table('posting_batches')->where('public_id', $receipt['record']['id'])->sole();
        self::assertSame(DB::table('salary_payments')->sole()->reversal_posting_batch_id, $inverse->id);
        self::assertSame('Reversal: Duplicate payment', $inverse->description);
        $this->assertDatabaseHas('posting_lines', ['posting_batch_id' => $inverse->id, 'ledger_account_id' => $this->cash->ledger_account_id,
            'debit_base' => '20.010000']);
        $this->assertDatabaseHas('salary_payment_allocations', ['status' => 'reversed']);
        $this->api('payroll_reversals/confirm', $pending)->assertConflict();
        $entry = $this->review($salary)->assertOk()->assertJsonPath('terms.amount', '79.99')->assertJsonPath('terms.period.earned', '100.00')
            ->assertJsonPath('terms.allocation', $advance['record'] + ['amount' => '20.01'])->json();
        $this->api('payroll_reversals/confirm', $this->event($entry))->assertOk();
        $this->assertDatabaseHas('salary_advance_allocations', ['status' => 'reversed']);
        $this->api('payroll_reversals/confirm', $this->event($this->review($advance)->assertOk()->json()))->assertOk();
        foreach ([$payment, $salary, $advance] as $original) {
            $this->lookup($original)->assertOk()->assertHeader('X-Assistant-Record-Status', 'reversed');
        }
        $this->context();
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
        DB::table('employees')->where('code', 'E01')->update(['name' => 'Renamed']);
        DB::table('money_accounts')->where('id', $this->cash->id)->update(['name_ar' => 'Renamed']);
        $this->lookup($event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'posted');
        DB::table('posting_lines')->where('posting_batch_id', $inverse->id)->where('line_number', 2)->update(['transaction_amount' => '20.010001']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_delivery_failure_rolls_back_a_full_offset_and_retry_recovers_after_stop(): void
    {
        $this->original('employee.advance');
        $salary = $this->original('salary.entry', '20.01');
        $event = $this->event($this->review($salary)->assertOk()->assertJsonPath('terms.amount', '0.00')->json());
        $before = DB::table('posting_batches')->count();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->api('payroll_reversals/confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        $this->assertDatabaseCount('posting_batches', $before);
        $this->assertDatabaseHas('salary_entries', ['status' => 'posted', 'reversal_posting_batch_id' => null]);
        $this->assertDatabaseHas('salary_advance_allocations', ['status' => 'active', 'reversed_at' => null]);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $receipt = $this->api('payroll_reversals/confirm', $event)->assertOk()->json();
        $this->context();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('payroll.salary.reverse');
        $role->revokePermissionTo('ai.assistant.use');
        config(['assistant_platform.payroll_reversals_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->lookup($event)->assertOk()->assertExactJson($receipt);
        $this->context();
        $role->revokePermissionTo('payroll.salary.view');
        $this->lookup($event)->assertForbidden();
    }

    public function test_no_adoption_of_an_ordinary_reversal_or_future_release(): void
    {
        $this->original('employee.advance');
        $salary = $this->original('salary.entry');
        $payment = $this->original('salary.payment');
        $event = $this->event($this->review($payment)->assertOk()->json());
        $this->context();
        app(ReverseSalaryPaymentAction::class)->execute(SalaryPayment::query()->sole(), $this->owner, 'تصحيح القيد',
            now($this->company->timezone)->addDay()->toDateString());
        $this->api('payroll_reversals/confirm', $event)->assertConflict();
        $this->review($salary)->assertStatus(503)->assertJsonMissingPath('review_ref');
        $this->assertDatabaseHas('salary_entries', ['status' => 'posted']);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
    }

    public function test_requires_original_workspace_seal_and_unchanged_labels(): void
    {
        $advance = $this->original('employee.advance');
        $event = $this->event($this->review($advance)->assertOk()->json());
        DB::table('employees')->where('code', 'E01')->update(['name' => 'Changed']);
        $this->api('payroll_reversals/confirm', $event)->assertConflict();
        DB::table('employees')->where('code', 'E01')->update(['name' => 'Test Clerk']);
        $operation = DB::table('assistant_operations')->where('operation_ref', $advance['operation_ref']);
        $workspace = $operation->value('workspace');
        $operation->update(['workspace' => str_repeat('0', 64)]);
        $this->review($advance)->assertUnprocessable()->assertJsonMissingPath('terms');
        $operation->update(['workspace' => $workspace, 'sealed_receipt' => 'invalid']);
        $this->review($advance)->assertStatus(503)->assertJsonMissingPath('terms');
        $this->assertDatabaseHas('employee_advances', ['status' => 'posted']);
    }

    public function test_reverse_grants_cash_visibility_and_currency_are_independent_of_posting_grants(): void
    {
        $this->original('employee.advance');
        $salary = $this->original('salary.entry');
        $payment = $this->original('salary.payment');
        $this->context();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('payroll.salary.pay');
        $role->revokePermissionTo('payroll.salary.post');
        $this->review($payment)->assertOk();
        $this->context();
        $role->revokePermissionTo('money.cash.view');
        $this->review($payment)->assertForbidden()->assertJsonMissingPath('terms');
        $this->api('payroll_reversals/capabilities', ['payroll_reversal_version' => 1])->assertOk()
            ->assertJsonPath('actions', ['salary.entry.reverse']);
        DB::table('currencies')->where('code', 'ILS')->update(['minor_units' => 3]);
        $this->api('payroll_reversals/capabilities', ['payroll_reversal_version' => 1])->assertOk()->assertJsonPath('actions', []);
        DB::table('currencies')->where('code', 'ILS')->update(['minor_units' => 2]);
        $this->context();
        $role->revokePermissionTo('payroll.salary.reverse');
        $this->review($salary)->assertForbidden()->assertJsonMissingPath('terms');
        $this->assertDatabaseMissing('posting_batches', ['source_type' => 'reversal']);
    }

    public function test_competing_confirmations_and_changed_cash_label_cannot_reuse_the_same_inverse(): void
    {
        $advance = $this->original('employee.advance');
        $one = $this->event($this->review($advance)->assertOk()->json());
        $two = $this->event($this->review($advance)->assertOk()->json());
        $receipt = $this->api('payroll_reversals/confirm', $one)->assertOk()->json();
        $this->api('payroll_reversals/confirm', $two)->assertConflict();
        self::assertSame(1, DB::table('posting_batches')->where('source_type', 'reversal')->count());
        $next = $this->original('employee.advance');
        $review = $this->review($next)->assertOk()->json();
        $this->review($advance, 'Another reason', $review)->assertConflict();
        DB::table('money_accounts')->where('id', $this->cash->id)->update(['name_ar' => 'Changed']);
        $this->api('payroll_reversals/confirm', $this->event($review))->assertConflict();
        $this->lookup($one)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseHas('employee_advances', ['public_id' => $next['record']['id'], 'status' => 'posted']);
    }
}
