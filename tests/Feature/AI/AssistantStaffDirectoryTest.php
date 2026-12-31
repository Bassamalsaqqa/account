<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Payroll\CreateEmployeeAction;
use App\Actions\Payroll\UpdateEmployeeAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\StaffDirectory;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStaffDirectoryTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['protocol_version' => 1, 'staff_version' => 1];

    private const FORM = ['code' => '0007', 'name' => 'نور حسن', 'phone' => '00599', 'job_title' => 'Clerk', 'hire_date' => '2024-02-29'];

    private const GRANTS = ['employees.view', 'employees.manage', 'ai.assistant.use'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.staff_enabled' => true]);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    private function identity(): AssistantIdentity
    {
        $this->context();
        $request = Request::create('/api/assistant/v1/staff/prepare', 'POST');
        $request->setUserResolver(fn () => $this->owner);
        $request->setLaravelSession(app('session.store'));

        return AssistantIdentity::http($request);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return TestResponse<Response>
     */
    private function staff(string $verb, array $data = []): TestResponse
    {
        return $this->api('staff/'.$verb, self::VERSION + $data)
            ->assertDontSee('salary')->assertDontSee('currency')->assertDontSee('notes')
            ->assertDontSee('83761.25')->assertDontSee('private-marker');
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function parentOf(array $review): array
    {
        return ['request_key' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision']);
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function event(array $review): array
    {
        $data = self::VERSION + $this->parentOf($review) + ['client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['review_digest', 'action_ref']);

        return $data + ['payload_digest' => Json::computeDigest($data)];
    }

    /** @return array<string,mixed> */
    private function proposal(): array
    {
        return ['request_key' => (string) Str::uuid(), 'action' => 'employee.create', 'form' => self::FORM];
    }

    public function test_creation_requires_confirmation_and_replays_one_audited_result_with_view_only_recovery(): void
    {
        $this->context();
        $role = $this->assistantOwnerRole();
        $role->syncPermissions(self::GRANTS);
        $this->staff('capabilities')->assertOk()->assertJsonFragment(['employee.create'])->assertJsonFragment(['employee.edit']);
        $review = $this->staff('prepare', $this->proposal())->assertOk()->json();
        self::assertSame(['form' => self::FORM, 'code' => '0007', 'before' => null, 'after' => Arr::except(self::FORM, 'code')], $review['terms']);
        $this->assertDatabaseCount('employees', 0);
        $event = $this->event($review);
        $saved = $this->staff('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'active')->json();
        $this->staff('confirm', $event)->assertOk()->assertExactJson($saved);
        $row = DB::table('employees')->sole();
        self::assertSame(['id' => $row->public_id, 'number' => '0007'], $saved['record']);
        $this->assertDatabaseHas('employees', self::FORM + ['created_by' => $this->owner->id, 'active' => true, 'default_salary' => '0.000000']);
        self::assertSame(1, DB::table('audit_events')->where('event_key', 'employee.created')->count());
        $this->assertDatabaseCount('assistant_delivery_intents', 1);

        $this->context();
        $role->syncPermissions(['employees.view']);
        config(['assistant_platform.staff_enabled' => false, 'assistant_platform.enabled' => false]);
        $lookup = Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']) + ['lookup_id' => (string) Str::uuid()];
        $this->staff('status', $lookup)->assertOk()->assertExactJson($saved);
        DB::table('employees')->where('id', $row->id)->update(['name' => 'Later']);
        $this->staff('confirm', $event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'changed');
        DB::table('employees')->where('id', $row->id)->update(['deleted_at' => now()]);
        $this->staff('cancel', $this->parentOf($review))->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'inactive');
        $this->context();
        $role->revokePermissionTo('employees.view');
        $this->staff('status', $lookup)->assertForbidden()->assertDontSee($row->public_id);
    }

    private function assertPrivateFieldsAbsent(string $sealed): void
    {
        $payload = Crypt::decryptString($sealed);
        foreach (['salary', 'currency', 'notes', '83761.25', 'private-marker'] as $marker) {
            self::assertStringNotContainsString($marker, $payload);
        }
    }

    #[TestWith(['Lina'])]
    #[TestWith(['محمد أحمد'])]
    public function test_same_name_employees_are_created_and_edited_by_distinct_codes(string $name): void
    {
        $ids = [];
        foreach (['0007', '0008'] as $code) {
            $proposal = $this->proposal();
            $proposal['form'] = compact('code', 'name') + self::FORM;
            $review = $this->staff('prepare', $proposal)->assertOk()->assertJsonPath('terms.code', $code)->json();
            $ids[$code] = $this->staff('confirm', $this->event($review))->assertOk()
                ->assertJsonPath('record.number', $code)->json('record.id');
        }
        self::assertNotSame($ids['0007'], $ids['0008']);
        $review = $this->staff('prepare', [
            'request_key' => (string) Str::uuid(), 'action' => 'employee.edit',
            'form' => ['code' => '0008', 'changes' => ['phone' => '00999']],
        ])->assertOk()->assertJsonPath('terms.before.id', $ids['0008'])->json();
        $this->staff('confirm', $this->event($review))->assertOk()->assertJsonPath('record.id', $ids['0008']);
        $this->assertDatabaseHas('employees', ['public_id' => $ids['0007'], 'name' => $name] + self::FORM);
        $this->assertDatabaseHas('employees', ['public_id' => $ids['0008'], 'code' => '0008', 'name' => $name, 'phone' => '00999']);
    }

    public function test_edit_clears_optional_fields_without_salary_access_or_leaking_private_fields(): void
    {
        $this->context();
        $employee = app(CreateEmployeeAction::class)->execute($this->company, $this->owner, self::FORM + [
            'default_salary' => '83761.25', 'salary_currency_code' => 'USD', 'notes' => 'private-marker',
        ]);
        $this->assistantOwnerRole()->syncPermissions(self::GRANTS);
        $changes = ['name' => 'Nour', 'phone' => null, 'job_title' => null, 'hire_date' => null];
        $form = ['code' => '0007', 'changes' => $changes];
        $proposal = ['action' => 'employee.edit', 'form' => $form, 'request_key' => (string) Str::uuid()];
        $review = $this->staff('prepare', $proposal)->assertOk()->json();
        $operation = DB::table('assistant_operations')->where('operation_ref', $review['operation_ref']);
        $this->assertPrivateFieldsAbsent($operation->value('sealed_review'));
        $before = ['id' => $employee->public_id] + Arr::except(self::FORM, 'code');
        self::assertSame(['form' => $form, 'code' => '0007', 'before' => $before, 'after' => $changes], $review['terms']);
        $proposal['form']['changes']['name'] = 'نور';
        $next = $this->staff('revise', $this->parentOf($review) + $proposal)->assertOk()->assertJsonPath('revision', 2)->json();
        $this->staff('confirm', $this->event($review))->assertConflict();
        $this->staff('confirm', $this->event($next))->assertOk()->assertJsonPath('record.id', $employee->public_id);
        $this->assertDatabaseHas('employees', $proposal['form']['changes'] + [
            'id' => $employee->id, 'code' => '0007', 'default_salary' => '83761.250000', 'salary_currency_code' => 'USD', 'notes' => 'private-marker',
        ]);
        $this->assertPrivateFieldsAbsent($operation->value('sealed_receipt'));
        $audit = DB::table('audit_events')->where('event_key', 'employee.updated')->sole();
        self::assertSame(array_keys($changes), json_decode($audit->meta_json, true, flags: JSON_THROW_ON_ERROR)['changes']);
        $this->assertDatabaseCount('salary_entries', 0);
    }

    #[TestWith(['employees.manage'])]
    #[TestWith(['employees.view'])]
    #[TestWith(['ai.assistant.use'])]
    public function test_grant_loss_blocks_confirmation(string $grant): void
    {
        $review = $this->staff('prepare', $this->proposal())->assertOk()->json();
        $this->context();
        $this->assistantOwnerRole()->revokePermissionTo($grant);
        $this->staff('confirm', $this->event($review))->assertForbidden();
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_stopped_or_cancelled_work_cannot_create_an_employee(): void
    {
        $who = $this->identity();
        foreach ([false, null, 1, 'true'] as $flag) {
            config(['assistant_platform.staff_enabled' => $flag]);
            self::assertSame([], app(StaffDirectory::class)->available($who, self::GRANTS));
        }
        config(['assistant_platform.staff_enabled' => true]);
        $review = $this->staff('prepare', $this->proposal())->assertOk()->json();
        config(['assistant_platform.staff_enabled' => false]);
        $this->staff('cancel', $this->parentOf($review))->assertOk()->assertJsonPath('state', 'cancelled');
        config(['assistant_platform.staff_enabled' => true]);
        $this->staff('confirm', $this->event($review))->assertConflict();
        $this->assertDatabaseCount('employees', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_stale_identity_or_reassigned_code_blocks_confirmation_and_revision(bool $remap): void
    {
        $this->context();
        $employee = app(CreateEmployeeAction::class)->execute($this->company, $this->owner, self::FORM);
        $proposal = ['action' => 'employee.edit', 'form' => ['code' => '0007', 'changes' => ['phone' => null]]];
        $review = $this->staff('prepare', $proposal + ['request_key' => (string) Str::uuid()])->assertOk()->json();
        $this->context();
        app(UpdateEmployeeAction::class)->execute($employee, $this->owner, $remap ? ['code' => '0008'] : ['job_title' => 'Manager']);
        if ($remap) {
            app(CreateEmployeeAction::class)->execute($this->company, $this->owner, self::FORM);
        }
        $this->staff('confirm', $this->event($review))->assertConflict();
        $this->staff('revise', $this->parentOf($review) + $proposal)->assertConflict();
        $this->assertDatabaseMissing('employees', ['phone' => null]);
    }

    public function test_exact_codes_closed_fields_real_dates_and_actual_changes_are_required(): void
    {
        $who = $this->identity();
        $directory = app(StaffDirectory::class);
        $employee = app(CreateEmployeeAction::class)->execute($this->company, $this->owner, ['code' => 'Ab01', 'name' => 'Lina'] + self::FORM);
        $reject = function (string $action, array $form) use ($who, $directory): void {
            try {
                $directory->prepare($who, $action, $form);
                self::fail('Unexpected staff review');
            } catch (InvalidArgumentException $error) {
                self::assertSame('', $error->getMessage());
            }
        };
        foreach ([
            ['code' => 7], ['code' => 'ab01'], ['name' => 'AB01'], ['code' => 'lina'],
            ['code' => str_repeat('0', 33)], ['name' => str_repeat('س', 256)], ['phone' => str_repeat('0', 65)],
            ['job_title' => str_repeat('a', 256)], ['phone' => ' 0'], ['name' => "لينا\u{200f}"], ['job_title' => "a\nb"],
            ['code' => "A\u{200b}B"], ['phone' => "00\u{00ad}1"], ['job_title' => "A\u{2060}B"],
            ['hire_date' => '0999-12-31'], ['hire_date' => '2023-02-29'], ['hire_date' => '2024-2-01'], ['hire_date' => '2024-01-01 '],
            ['default_salary' => '1'], ['salary_currency_code' => 'USD'], ['notes' => null], ['active' => true],
        ] as $invalid) {
            $reject('employee.create', $invalid + self::FORM);
        }
        $reject('employee.create', Arr::except(self::FORM, 'phone'));
        foreach ([[], ['name' => null], ['job_title' => ''], ['code' => 'A'], ['phone' => '00599', 'name' => 'Changed'], ['notes' => null], ['default_salary' => '0']] as $changes) {
            $reject('employee.edit', ['code' => 'Ab01', 'changes' => $changes]);
        }
        $edit = ['code' => 'Ab01', 'changes' => ['phone' => null]];
        $reject('employee.edit', ['code' => 'ab01'] + $edit);
        $employee->update(['active' => false]);
        $reject('employee.edit', $edit);
        $employee->delete();
        $reject('employee.create', ['code' => 'Ab01'] + self::FORM);
    }

    public function test_matching_code_in_another_company_cannot_redirect_a_receipt(): void
    {
        $who = $this->identity();
        $directory = app(StaffDirectory::class);
        $terms = $directory->prepare($who, 'employee.create', self::FORM)['terms'];
        $employee = app(CreateEmployeeAction::class)->execute($this->company, $this->owner, self::FORM);
        app(CompanyContext::class)->clear();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'المتجر الثاني']);
        $other = $this->identity();
        self::assertSame($terms, $directory->prepare($other, 'employee.create', self::FORM)['terms']);
        app(CreateEmployeeAction::class)->execute($this->company, $this->owner, self::FORM);
        $this->expectException(InvalidArgumentException::class);
        $directory->lifecycle($other, 'employee.create', $terms, ['id' => $employee->public_id, 'number' => '0007']);
    }
}
