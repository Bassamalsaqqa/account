<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Payroll\CreateEmployeeAction;
use App\Actions\Payroll\ReverseSalaryEntryAction;
use App\Actions\Payroll\ReverseSalaryPaymentAction;
use App\Actions\Payroll\UpdateEmployeeAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Application\AI\Records\PayrollForm;
use App\Models\Employee;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPayrollRecordsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true]);
        $this->context();
        $this->today = now($this->company->timezone)->toDateString();
        Employee::create(['company_id' => $this->company->id, 'created_by' => $this->owner->id, 'active' => true,
            'code' => 'E01', 'name' => 'Test Clerk', 'phone' => '5550123', 'default_salary' => '9182.21', 'salary_currency_code' => 'ILS']);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @param array<string,mixed> $input */
    private function payroll(string $verb, array $input = []): TestResponse
    {
        return $this->api('payroll/'.$verb, ['payroll_version' => 1] + $input);
    }

    /** @param array<string,mixed> $changes
     * @param array<string,mixed> $parent */
    private function review(string $action, array $changes = [], array $parent = []): TestResponse
    {
        $cash = ['account' => $this->cash->name_ar, 'amount' => '20.01'];
        $form = ['employee_code' => 'E01'] + match ($action) {
            'employee.advance' => $cash,
            'salary.payment' => $cash + ['salary_number' => DB::table('salary_entries')->sole()->salary_number],
            'salary.entry' => ['period_start' => $this->today, 'period_end' => $this->today,
                'base_salary' => '100.00', 'bonus' => '1.23', 'deduction' => '0.22', 'advance_number' => null, 'advance_amount' => null],
        };

        return $this->payroll($parent ? 'revise' : 'prepare', ['action' => $action, 'request_key' => (string) Str::uuid(),
            'form' => $changes + $form] + Arr::only($parent, ['operation_ref', 'review_ref', 'revision']));
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private function event(array $review): array
    {
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $input = ['protocol_version' => 1, 'payroll_version' => 1, 'request_key' => (string) Str::uuid(),
            'client_event_id' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event): TestResponse
    {
        return $this->payroll('status', ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_each_cash_movement_and_salary_requires_its_own_confirmation_and_exact_allocation(): void
    {
        $this->payroll('capabilities')->assertOk()->assertJsonPath('actions', ['employee.advance', 'salary.entry', 'salary.payment']);
        $review = $this->review('employee.advance')->assertOk()->assertJsonPath('terms.employee.label', 'Test Clerk')
            ->assertJsonPath('terms.account.id', $this->cash->public_id)->assertJsonMissingPath('private')
            ->assertDontSee('5550123')->assertDontSee('9182.21')->json();
        $old = $this->event($review);
        $this->lookup($old)->assertOk()->assertJsonPath('state', 'known_absent');
        $event = $this->event($this->review('employee.advance', ['amount' => '21.01'], $review)->assertOk()->json());
        $this->payroll('confirm', $old)->assertConflict();
        $this->assertDatabaseCount('employee_advances', 0);
        $advance = $this->payroll('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->json('record');
        $this->assertDatabaseHas('employee_advances', ['public_id' => $advance['id'], 'amount' => '21.010000', 'money_account_id' => $this->cash->id]);
        $this->review('employee.advance', ['amount' => '21.01'])->assertUnprocessable();
        $entry = $this->review('salary.entry', ['advance_number' => $advance['number'], 'advance_amount' => '20.01'])
            ->assertOk()->assertJsonPath('terms.advance.outstanding', '21.01')->assertJsonPath('terms.advance.remaining', '1.00')
            ->assertJsonPath('terms.earned', '101.01')->assertJsonPath('terms.net', '81.00')->assertJsonPath('terms.account', null)->json();
        $this->review('salary.entry', [], $entry)->assertConflict();
        $entryEvent = $this->event($entry);
        $salary = $this->payroll('confirm', $entryEvent)->assertOk()->json('record');
        $this->assertDatabaseHas('salary_advance_allocations', ['allocated_amount' => '20.010000', 'status' => 'active']);
        $this->assertDatabaseCount('salary_payments', 0);
        $this->review('salary.entry')->assertUnprocessable();
        $payment = $this->review('salary.payment')->assertOk()->assertJsonPath('terms.salary.id', $salary['id'])
            ->assertJsonPath('terms.salary.outstanding', '81.00')->assertJsonPath('terms.salary.remaining', '60.99')->json();
        $pay = $this->event($payment);
        $racing = $this->review('salary.payment')->assertOk()->json();
        $receipt = $this->payroll('confirm', $pay)->assertOk()->assertJsonMissingPath('terms')->json();
        $this->payroll('confirm', $pay)->assertOk()->assertExactJson($receipt);
        $this->payroll('confirm', $this->event($racing))->assertConflict();
        $this->review('salary.payment', ['amount' => '1.00'], $racing)->assertConflict();
        $this->review('salary.payment', ['amount' => '61.00'])->assertUnprocessable();
        $this->assertDatabaseCount('salary_payments', 1);
        $this->assertDatabaseHas('salary_payment_allocations', ['allocated_amount' => '20.010000', 'status' => 'active']);
        $this->assertDatabaseHas('posting_lines', ['posting_batch_id' => DB::table('salary_payments')->sole()->posting_batch_id,
            'ledger_account_id' => $this->cash->ledger_account_id, 'credit_base' => '20.010000']);
        $final = $this->event($this->review('salary.payment', ['amount' => '60.99'])->assertOk()->assertJsonPath('terms.salary.remaining', '0.00')->json());
        $this->payroll('confirm', $final)->assertOk();
        $this->lookup($pay)->assertOk()->assertExactJson($receipt);
        $this->lookup($entryEvent)->assertOk()->assertJsonPath('record.id', $salary['id']);
        $this->context();
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
        DB::table('salary_payment_allocations')->where('allocated_amount', '20.01')->update(['salary_book_relief_base' => '20.010001']);
        $this->lookup($pay)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_salary_period_stays_reserved_until_its_canonical_reversal_date(): void
    {
        $event = $this->event($this->review('salary.entry')->assertOk()->json());
        $receipt = $this->payroll('confirm', $event)->assertOk()->json();
        $this->context();
        $tomorrow = now($this->company->timezone)->addDay();
        app(ReverseSalaryEntryAction::class)->execute(SalaryEntry::query()->sole(), $this->owner, 'Correction', $tomorrow->toDateString());
        $this->lookup($event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'reversed');
        $this->review('salary.entry')->assertStatus(503)->assertJsonMissingPath('review_ref');
        $this->assertDatabaseCount('salary_entries', 1);

        $this->travelTo($tomorrow);
        DB::table('assistant_platform')->where('id', 1)->update(['verified_at' => now()]);
        $this->startAssistantSession();
        $replacement = $this->review('salary.entry')->assertOk()->assertJsonPath('terms.date', $tomorrow->toDateString())->json();
        $this->payroll('confirm', $this->event($replacement))->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('salary_entries', 2);
    }

    public function test_future_dated_canonical_reversal_is_immediately_recoverable_without_allowing_early_reuse(): void
    {
        $this->payroll('confirm', $this->event($this->review('salary.entry')->assertOk()->json()))->assertOk();
        $event = $this->event($this->review('salary.payment')->assertOk()->json());
        $receipt = $this->payroll('confirm', $event)->assertOk()->json();
        $this->context();
        $tomorrow = now($this->company->timezone)->addDay()->toDateString();
        app(ReverseSalaryPaymentAction::class)->execute(SalaryPayment::query()->sole(), $this->owner, 'Correction', $tomorrow);
        $this->lookup($event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'reversed');
        $this->review('salary.payment')->assertStatus(503)->assertJsonMissingPath('review_ref');
        $this->assertDatabaseCount('salary_payments', 1);
    }

    public function test_historical_reversal_and_stopped_recovery_still_require_read_grants(): void
    {
        $this->payroll('confirm', $this->event($this->review('salary.entry')->assertOk()->json()))->assertOk();
        $event = $this->event($this->review('salary.payment')->assertOk()->json());
        $receipt = $this->payroll('confirm', $event)->assertOk()->json();
        $pending = $this->review('salary.payment')->assertOk()->json();
        $this->context();
        $payment = app(ReverseSalaryPaymentAction::class)->execute(SalaryPayment::query()->sole(), $this->owner, 'Test correction', $this->today);
        $this->payroll('confirm', $this->event($pending))->assertConflict();
        $this->context();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('payroll.salary.pay');
        $this->payroll('confirm', $this->event($pending))->assertForbidden();
        $this->context();
        $role->revokePermissionTo('ai.assistant.use');
        config(['assistant_platform.payroll_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->payroll('cancel', ['request_key' => (string) Str::uuid()] + Arr::only($pending, ['operation_ref', 'review_ref', 'revision']))
            ->assertOk()->assertJsonPath('state', 'cancelled');
        $this->lookup($event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'reversed');
        DB::table('posting_lines')->where('posting_batch_id', $payment->reversal_posting_batch_id)
            ->where('line_number', 2)->update(['transaction_amount' => '20.010001']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->context();
        $role->revokePermissionTo('money.cash.view');
        $this->lookup($event)->assertForbidden();
    }

    public function test_new_work_requires_enabled_two_place_ils_but_existing_receipts_remain_readable(): void
    {
        $event = $this->event($this->review('employee.advance')->assertOk()->json());
        $receipt = $this->payroll('confirm', $event)->assertOk()->json();
        $menu = ['record_version' => 1, 'menu_version' => 1, 'profiles' => ['records', 'payroll']];
        $currency = DB::table('company_currencies')->where(['company_id' => $this->company->id, 'currency_code' => 'ILS']);
        $currency->update(['enabled' => false]);
        $this->payroll('capabilities')->assertOk()->assertJsonPath('actions', []);
        $this->api('records/menu', $menu)->assertOk()->assertJsonPath('cards.1.actions', []);
        $this->lookup($event)->assertOk()->assertExactJson($receipt);
        $currency->update(['enabled' => true]);
        DB::table('currencies')->where('code', 'ILS')->update(['minor_units' => 3]);
        $this->payroll('capabilities')->assertOk()->assertJsonPath('actions', []);
        $this->api('records/menu', $menu)->assertOk()->assertJsonPath('cards.1.actions', []);
    }

    public function test_advance_without_salary_access_and_ambiguous_cash_alias_fail_closed(): void
    {
        $this->owner->roles()->firstOrFail()->revokePermissionTo('payroll.salary.view');
        $this->payroll('capabilities')->assertOk()->assertJsonPath('actions', ['employee.advance']);
        $this->review('salary.entry')->assertForbidden()->assertJsonMissingPath('terms');
        $first = $this->event($this->review('employee.advance')->assertOk()->json());
        $duplicate = $this->event($this->review('employee.advance')->assertOk()->json());
        $this->payroll('confirm', $first)->assertOk();
        $this->payroll('confirm', $duplicate)->assertConflict();
        $this->lookup($first)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $pending = $this->event($this->review('employee.advance', ['amount' => '20.02'])->assertOk()->json());
        $this->context();
        app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, ['currency_code' => 'ILS',
            'account_type' => 'cash', 'name_en' => $this->cash->name_ar, 'name_ar' => 'درج إضافي']);
        $this->payroll('confirm', $pending)->assertConflict();
        $this->review('employee.advance', ['amount' => '20.02'])->assertUnprocessable();
        $this->assertDatabaseCount('employee_advances', 1);
        $this->assertDatabaseCount('salary_entries', 0);
    }

    public function test_full_offset_uses_no_cash_and_original_journal_drift_blocks_readback(): void
    {
        $advance = $this->event($this->review('employee.advance', ['amount' => '101.01'])->assertOk()->json());
        $number = $this->payroll('confirm', $advance)->assertOk()->json('record.number');
        $entry = $this->event($this->review('salary.entry', ['advance_number' => $number, 'advance_amount' => '101.01'])
            ->assertOk()->assertJsonPath('terms.advance.remaining', '0.00')->assertJsonPath('terms.net', '0.00')->json());
        $this->payroll('confirm', $entry)->assertOk();
        $this->review('salary.payment', ['amount' => '0.01'])->assertUnprocessable();
        $batch = DB::table('salary_entries')->sole()->posting_batch_id;
        $this->assertDatabaseMissing('posting_lines', ['posting_batch_id' => $batch, 'ledger_account_id' => $this->cash->ledger_account_id]);
        $this->assertDatabaseCount('salary_payments', 0);
        DB::table('posting_lines')->where('posting_batch_id', $batch)->where('line_number', 1)->update(['debit_base' => '101.010001']);
        $this->lookup($entry)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_an_employee_code_cannot_redirect_a_review_or_a_historical_advance(): void
    {
        $posted = $this->event($this->review('employee.advance')->assertOk()->json());
        $receipt = $this->payroll('confirm', $posted)->assertOk()->json();
        $previous = now($this->company->timezone)->subDay()->toDateString();
        $entry = $this->review('salary.entry', ['period_start' => $previous, 'period_end' => $previous])->assertOk()->json();
        $this->payroll('confirm', $this->event($entry))->assertOk();
        $offset = ['advance_number' => $receipt['record']['number'], 'advance_amount' => '1.00'];
        $salary = $this->review('salary.entry', $offset)->assertOk()->json();
        $payment = $this->review('salary.payment')->assertOk()->json();
        $review = $this->review('employee.advance', ['amount' => '25.00'])->assertOk()->json();
        $this->context();
        $former = Employee::where('company_id', $this->company->id)->where('code', 'E01')->sole();
        app(UpdateEmployeeAction::class)->execute($former, $this->owner, ['code' => 'E02']);
        $this->review('salary.payment', ['amount' => '1.00'], $payment)->assertConflict();
        $this->context();
        $other = app(CreateEmployeeAction::class)->execute($this->company, $this->owner, [
            'code' => 'E01', 'name' => $former->name,
        ]);
        $this->review('salary.entry', ['bonus' => '1.00'] + $offset, $salary)->assertConflict();
        $this->review('salary.payment', ['amount' => '1.00'], $payment)->assertConflict();
        $this->payroll('confirm', $this->event($salary))->assertConflict();
        $this->payroll('confirm', $this->event($payment))->assertConflict();
        $this->assertDatabaseCount('salary_entries', 1);
        $this->assertDatabaseCount('salary_payments', 0);
        $this->assertDatabaseCount('salary_advance_allocations', 0);
        $this->review('employee.advance', ['amount' => '24.99'], $review)->assertConflict();
        $this->payroll('confirm', $this->event($review))->assertConflict();
        $this->lookup($posted)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('employee_advances', 1);
        $this->assertDatabaseHas('employee_advances', ['employee_id' => $former->id, 'public_id' => $receipt['record']['id']]);
        $this->assertDatabaseMissing('employee_advances', ['employee_id' => $other->id]);
    }

    public function test_form_rejects_noncanonical_money_dates_hidden_text_extra_and_implicit_fields(): void
    {
        $form = ['employee_code' => 'E01', 'period_start' => '2024-02-29', 'period_end' => '2024-02-29',
            'base_salary' => '999999999999.99', 'bonus' => '0.00', 'deduction' => '0.00', 'advance_number' => null, 'advance_amount' => null];
        self::assertSame($form, PayrollForm::normalize('salary.entry', $form));
        foreach ([['employee_code' => "E\u{2060}01"], ['employee_code' => ' E01'], ['employee_code' => "E\u{2028}01"],
            ['bonus' => '0.01'], ['base_salary' => '0.00'], ['base_salary' => '01.00'], ['deduction' => '0.001'],
            ['period_start' => '0999-01-01'], ['period_end' => '2025-02-29'], ['period_end' => '2024-02-28'],
            ['base_salary' => 15], ['advance_number' => 'ADV-1'], ['advance_amount' => '1.00'], ['notes' => 'private'],
            ['base_salary' => '1.00', 'deduction' => '1.00'], ['advance_amount' => '0.00', 'advance_number' => 'ADV-1']] as $change) {
            try {
                PayrollForm::normalize('salary.entry', $change + $form);
                self::fail('Invalid payroll terms accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->review('salary.entry', ['period_end' => now($this->company->timezone)->addDay()->toDateString()])->assertUnprocessable();
        $this->review('employee.advance', ['employee_code' => 'e01'])->assertUnprocessable();
        $this->assertDatabaseCount('employee_advances', 0);
    }

    public function test_failed_delivery_rolls_back_cash_journal_allocation_and_claim_before_retry(): void
    {
        $this->payroll('confirm', $this->event($this->review('salary.entry')->assertOk()->json()))->assertOk();
        $event = $this->event($this->review('salary.payment')->assertOk()->json());
        $before = DB::table('posting_lines')->count();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->payroll('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        $this->assertDatabaseCount('salary_payments', 0);
        $this->assertDatabaseCount('salary_payment_allocations', 0);
        $this->assertDatabaseCount('posting_lines', $before);
        $this->assertDatabaseMissing('posting_batches', ['source_type' => 'salary_payment']);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->payroll('confirm', $event)->assertOk();
    }
}
