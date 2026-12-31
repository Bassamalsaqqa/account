<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Models\Employee;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPayrollInverseHistoryTest extends TestCase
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

    /**
     * @param  array<string,string|null>  $form
     * @return array<string,mixed>
     */
    private function postPayroll(string $action, array $form): array
    {
        $review = $this->api('payroll/prepare', ['payroll_version' => 1, 'action' => $action,
            'request_key' => (string) Str::uuid(), 'form' => ['employee_code' => 'E01'] + $form])->assertOk()->json();

        return $this->api('payroll/confirm', $this->event($review))->assertOk()->json();
    }

    /** @return array<string,mixed> */
    private function salary(?string $advance = null, ?string $day = null): array
    {
        return $this->postPayroll('salary.entry', ['period_start' => $day ?? $this->today, 'period_end' => $day ?? $this->today,
            'base_salary' => '100.00', 'bonus' => '0.00', 'deduction' => '0.00', 'advance_number' => $advance,
            'advance_amount' => $advance === null ? null : '10.00']);
    }

    /** @return array<string,mixed> */
    private function payment(string $salary, string $amount): array
    {
        return $this->postPayroll('salary.payment', ['account' => $this->cash->name_ar, 'salary_number' => $salary, 'amount' => $amount]);
    }

    /**
     * @param  array<string,mixed>  $source
     * @return array<string,mixed>
     */
    private function reversePayroll(array $source): array
    {
        $review = $this->api('payroll_reversals/prepare', ['payroll_reversal_version' => 1, 'request_key' => (string) Str::uuid(),
            'action' => $source['action'].'.reverse', 'form' => ['number' => $source['record']['number'], 'reason' => 'Correction']])->assertOk()->json();
        $event = $this->event($review);
        $this->api('payroll_reversals/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');

        return $event;
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event): TestResponse
    {
        return $this->api('payroll_reversals/status', ['lookup_id' => (string) Str::uuid()] + Arr::only($event,
            ['payroll_reversal_version', 'operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_payment_inverse_requires_intervening_allocations_and_allows_later_reuse_and_release(): void
    {
        $salary = $this->salary()['record']['number'];
        $first = $this->payment($salary, '60.00');
        $second = $this->payment($salary, '40.00');
        $inverse = $this->reversePayroll($first);
        $this->payment($salary, '55.00');
        $this->lookup($inverse)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');

        $id = DB::table('salary_payments')->where('payment_number', $second['record']['number'])->sole()->id;
        $row = DB::table('salary_payment_allocations')->where('salary_payment_id', $id);
        self::assertSame(1, $row->update(['status' => 'reversed', 'reversed_at' => now()]));
        $this->lookup($inverse)->assertStatus(503)->assertJsonMissingPath('record');

        $row->update(['status' => 'active', 'reversed_at' => null]);
        $this->reversePayroll($second);
        $this->lookup($inverse)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
    }

    public function test_salary_inverse_requires_intervening_consumers_of_the_same_advance(): void
    {
        $advance = $this->postPayroll('employee.advance', ['account' => $this->cash->name_ar, 'amount' => '20.00'])['record']['number'];
        $first = $this->salary($advance);
        $second = $this->salary($advance, now($this->company->timezone)->subDay()->toDateString());
        $inverse = $this->reversePayroll($first);
        $this->lookup($inverse)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');

        $id = DB::table('salary_entries')->where('salary_number', $second['record']['number'])->sole()->id;
        self::assertSame(1, DB::table('salary_advance_allocations')->where('salary_entry_id', $id)->update(['reversed_at' => now()]));
        $this->lookup($inverse)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_salary_inverse_requires_prior_period_release_but_permits_same_day_replacement(): void
    {
        $prior = $this->salary();
        $this->reversePayroll($prior);
        $inverse = $this->reversePayroll($this->salary());
        $this->salary();
        $this->lookup($inverse)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');

        self::assertSame(1, DB::table('salary_entries')->where('salary_number', $prior['record']['number'])
            ->update(['reversal_reason' => 'Changed']));
        $this->lookup($inverse)->assertStatus(503)->assertJsonMissingPath('record');
    }
}
