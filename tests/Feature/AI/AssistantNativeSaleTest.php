<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\ExecuteImmediateOnlineCashSaleAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Application\AI\Insights\StatementPolicy;
use App\Http\Middleware\MobileV2ApiBoundary;
use App\Models\AiCompanyPolicy;
use App\Models\CompanyMobileSetting;
use App\Models\CustomerPayment;
use App\Models\Employee;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Mobile\CatalogSnapshot;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Mobile\Receipt\MobileEventReceiptManager;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantNativeSaleTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantSaleFixture;
    use EnforcesDisposableDatabaseOwnership;

    private string $device;

    private string $bearer;

    private function nativeFixture(): void
    {
        config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true, 'mobile.v2_cash_slice_enabled' => true]);
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.workflows_enabled' => true]);
        $this->device = (string) Str::uuid();
        MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $this->device,
            'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
    }

    private function signIn(): void
    {
        $this->bearer = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileAccessToken::create(['token_hash' => hash('sha256', $this->bearer), 'device_id' => $this->device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        auth()->forgetGuards();
        app(CompanyContext::class)->clear(true);
    }

    /** @param array<string,mixed> $data
     * @return TestResponse<Response> */
    private function api(string $action, array $data): TestResponse
    {
        return $this->withToken($this->bearer)->postJson('https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/'.$action,
            $data + ['protocol_version' => 1])->assertHeader('X-Assistant-Time');
    }

    /** @return array<string,mixed> */
    private function cashApproval(string $eventId): array
    {
        $card = $this->api('workflows/prepare', ['workflow_version' => 1, 'request_key' => (string) Str::uuid(),
            'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'])
            ->assertOk()->assertJsonPath('action', 'customer.receipt')->json();
        $input = ['protocol_version' => 1, 'workflow_version' => 1, 'request_key' => (string) Str::uuid(), 'client_event_id' => $eventId]
            + Arr::only($card, ['review_ref', 'operation_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $sale
     * @param  array<string,mixed>  $lease
     * @return array<string,mixed>
     */
    private function offlineWire(array $sale, array $lease): array
    {
        $line = $sale['lines'][0];
        $event = array_replace($sale, [
            'event_version' => 2, 'company_id' => $this->company->public_id, 'actor_id' => $this->owner->public_id,
            'device_lease_id' => $lease['lease_id'], 'captured_at' => $lease['issued_at'],
            'catalog_snapshot_version' => $lease['catalog_snapshot_version'], 'local_receipt_number' => 'LOCAL-1',
            'cash_account_id' => $this->cash->public_id,
            'lines' => [$line + ['unit_id' => $line['product_unit_id'], 'tax_amount' => '0.000000', 'line_total' => '25.000000']],
            'payment' => ['mode' => 'full', 'payment_method' => 'cash', 'cash_account_id' => $this->cash->public_id,
                'amount_tendered' => '25.000000', 'amount_settled' => '25.000000', 'change_returned' => '0.000000'],
        ]);

        return Arr::only($event, ['client_event_id', 'device_id', 'captured_at'])
            + ['event' => $event, 'payload_digest' => Json::computeDigest($event)];
    }

    public function test_native_sales_follow_up_rechecks_the_policy_and_device_on_replay(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
                'assistant_platform.profiles_enabled' => true]);
            $policy = AiCompanyPolicy::where('company_id', $this->company->id)->sole();
            $policy->update(['follow_up_enabled' => true, 'settings' => [
                'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary']],
            ]]);
            $this->signIn();
            $version = ['profile_version' => 1];
            $ask = $version + ['request_key' => (string) Str::uuid(), 'text' => 'Sales last month after returns'];
            $header = 'X-Assistant-Follow-Up';
            $this->api('profiles/capabilities', $version)->assertOk()->assertHeaderMissing($header);
            $this->withHeader($header, '1');
            $this->api('workflows/prepare', ['workflow_version' => 1, 'request_key' => (string) Str::uuid(),
                'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'])->assertStatus(400);
            $this->api('profiles/capabilities', $version)->assertOk()->assertHeader($header, '1');
            $this->api('profiles/ask', $ask)->assertOk()->assertJsonPath('metric', 'sales.summary')->assertHeaderMissing($header);
            $this->api('profiles/ask', $version + ['request_key' => (string) Str::uuid(),
                'text' => 'كم بعنا الشهر الماضي USD بعد المرتجعات؟'])->assertOk()->assertJsonPath('metric', 'sales.summary');
            $policy->update(['follow_up_enabled' => false]);
            $this->api('profiles/capabilities', $version)->assertOk()->assertHeaderMissing($header);
            $this->api('profiles/ask', $ask)->assertForbidden()->assertJsonMissingPath('rows');
            $policy->update(['follow_up_enabled' => true]);
            $this->api('profiles/ask', $ask)->assertOk();
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('profiles/ask', $ask)->assertUnauthorized()->assertJsonMissingPath('rows');
            $this->assertDatabaseCount('assistant_operations', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_native_price_discovery_is_optional_and_rechecks_the_device_on_replay(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            config(['assistant_platform.profiles_enabled' => true, 'assistant_platform.catalogue_prices_enabled' => true]);
            $version = ['profile_version' => 1];
            $metric = 'catalogue.sale-price';
            $ask = $version + ['request_key' => (string) Str::uuid(), 'text' => 'Price of ST-301'];
            self::assertNotContains($metric, $this->api('profiles/capabilities', $version)->assertOk()->json('metrics'));
            $this->api('profiles/ask', $ask)->assertForbidden();
            $this->withHeader('X-Assistant-Catalogue-Price', '1');
            self::assertContains($metric, $this->api('profiles/capabilities', $version)->assertOk()->json('metrics'));
            $this->api('profiles/ask', $ask)->assertOk()->assertJsonPath('metric', $metric)
                ->assertJsonPath('rows.2.value', '25.00')->assertJsonPath('rows.2.currency', 'ILS');
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('profiles/ask', $ask)->assertUnauthorized()->assertJsonMissingPath('rows');
            $this->assertDatabaseCount('assistant_operations', 0);
            $this->assertDatabaseCount('sales_invoices', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_native_statement_discovery_and_customer_read_recheck_the_current_device_session(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
                'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true,
                'assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true,
                'assistant_platform.staff_reports_enabled' => true]);
            AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
                'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => StatementPolicy::KEYS],
            ]]);
            $this->customer->update(['code' => '001-Ab']);
            $employee = Employee::create(['company_id' => $this->company->id, 'created_by' => $this->owner->id, 'active' => true,
                'code' => '001-Ab', 'name' => 'Test Clerk', 'phone' => '5550103', 'default_salary' => '9401.23', 'salary_currency_code' => 'ILS']);
            $this->signIn();

            $version = ['statement_version' => 1];
            $this->api('statements/capabilities', $version)->assertOk()
                ->assertJsonPath('kind', 'statement_capabilities')->assertJsonPath('metrics', StatementPolicy::TRADE_KEYS)
                ->assertJsonPath('company.id', $this->company->public_id)->assertJsonPath('actor.id', $this->owner->public_id);

            $today = now($this->company->timezone);
            $read = $version + ['metric' => 'customers.statement', 'party_code' => '001-Ab', 'party_id' => null,
                'currency' => 'ILS', 'page' => 1, 'from' => $today->copy()->subDays(7)->toDateString(), 'to' => $today->toDateString()];
            $key = (string) Str::uuid();
            $this->api('statements/read', $read + ['request_key' => $key])->assertOk()
                ->assertJsonPath('kind', 'statement')->assertJsonPath('request_key', $key)
                ->assertJsonPath('company.id', $this->company->public_id)->assertJsonPath('actor.id', $this->owner->public_id)
                ->assertJsonPath('party_code', '001-Ab')->assertJsonPath('party.id', $this->customer->public_id)
                ->assertJsonPath('total', 1)->assertJsonPath('rows.0.type', 'invoice')
                ->assertJsonPath('rows.0.debit', '144.00')->assertJsonPath('summary.closing', '144.00');

            $this->api('payroll/capabilities', ['payroll_version' => 1])->assertOk()
                ->assertJsonPath('actions', ['employee.advance', 'salary.entry', 'salary.payment']);
            $staff = ['staff_report_version' => 1];
            $this->api('staff_reports/capabilities', $staff)->assertOk()->assertJsonPath('metrics', [StatementPolicy::STAFF_KEY]);
            $choice = $this->api('staff_reports/search', $staff + ['query' => 'Te', 'request_key' => (string) Str::uuid()])
                ->assertOk()->assertJsonPath('matches', [['id' => $employee->public_id, 'code' => '001-Ab', 'label' => 'Test Clerk']])
                ->assertDontSee('5550103')->assertDontSee('9401.23')->json('matches.0');
            $page = $staff + ['party_code' => $choice['code'], 'party_id' => $choice['id'], 'metric' => StatementPolicy::STAFF_KEY]
                + Arr::only($read, ['currency', 'page', 'from', 'to']);
            $this->api('staff_reports/read', $page + ['request_key' => (string) Str::uuid()])->assertOk()
                ->assertJsonPath('party.id', $employee->public_id)->assertJsonPath('total', 0)
                ->assertJsonPath('summary.salary_outstanding', '0.00')->assertJsonPath('summary.advance_outstanding', '0.00');
            $this->api('staff_reports/search', $staff + ['query' => '00', 'request_key' => (string) Str::uuid()])
                ->assertOk()->assertJsonPath('matches.0.id', $choice['id']);

            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('staff_reports/read', $page + ['request_key' => (string) Str::uuid()])->assertUnauthorized()
                ->assertJsonMissingPath('party')->assertJsonMissingPath('summary');
            $this->api('staff_reports/search', $staff + ['query' => 'Te', 'request_key' => (string) Str::uuid()])
                ->assertUnauthorized()->assertJsonMissingPath('matches');
            $this->api('payroll/capabilities', ['payroll_version' => 1])->assertUnauthorized()->assertJsonMissingPath('actions');
            $this->api('statements/capabilities', $version)->assertUnauthorized()->assertJsonMissingPath('metrics');
            $this->api('statements/read', $read + ['request_key' => (string) Str::uuid()])->assertUnauthorized()
                ->assertJsonMissingPath('party')->assertJsonMissingPath('rows')->assertJsonMissingPath('summary');
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_credit_invoice_requires_the_current_device_and_can_recover_after_a_funding_stop(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
                'assistant_platform.posting_enabled' => true]);
            $draft = $this->draft();
            $event = $this->event($this->posting($draft)->assertOk()->assertJsonPath('terms.amount_due', '50.00')->json());
            $before = DB::table('stock_movements')->count();
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('posting/confirm', $event)->assertUnauthorized()->assertJsonMissingPath('record');
            $this->signIn();
            $this->api('posting/confirm', $event)->assertConflict();
            $this->assertDatabaseCount('stock_movements', $before);
            $fresh = $this->event($this->posting($draft)->assertOk()->json());
            $saved = $this->api('posting/confirm', $fresh)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
                ->assertJsonPath('record.id', $draft['record']['id'])->assertJsonMissingPath('terms')->json();
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->lookup($fresh)->assertUnauthorized();
            $this->signIn();
            config(['assistant_platform.enabled' => false, 'assistant_platform.posting_enabled' => false]);
            $this->lookup($fresh)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($saved);
            $this->assertDatabaseCount('stock_movements', $before + 1);
            $this->assertDatabaseCount('customer_payments', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_bearer_stock_correction_rechecks_revocation_before_approval_and_recovery(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
                'assistant_platform.corrections_enabled' => true]);
            $version = ['protocol_version' => 1, 'correction_version' => 1];
            $prepare = fn () => $this->api('corrections/prepare', $version + ['action' => 'stock.damage',
                'request_key' => (string) Str::uuid(), 'form' => [
                    'product' => 'ST-302', 'warehouse' => $this->warehouse->code, 'expiry_date' => null,
                    'unit_code' => 'test-notebook', 'quantity' => '2', 'lot_number' => null,
                    'reason' => 'Dropped carton', 'unit_cost_base' => null,
                ]])->assertOk()->json();
            $approval = static function (array $card) use ($version): array {
                $event = $version + Arr::only($card, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref'])
                    + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];

                return $event + ['payload_digest' => Json::computeDigest($event)];
            };
            $before = DB::table('stock_movements')->count();
            $obsolete = $approval($prepare());
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('corrections/confirm', $obsolete)->assertUnauthorized()->assertJsonMissingPath('record');
            $this->signIn();
            $this->api('corrections/confirm', $obsolete)->assertConflict();
            $this->assertDatabaseCount('stock_movements', $before);
            $event = $approval($prepare());
            $receipt = $this->api('corrections/confirm', $event)->assertOk()
                ->assertHeader('X-Assistant-Record-Status', 'posted')->assertJsonMissingPath('terms')->json();
            $lookup = $version + Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']);
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('corrections/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertUnauthorized();
            $this->signIn();
            config(['assistant_platform.corrections_enabled' => false, 'assistant_platform.inventory_enabled' => false]);
            $this->api('corrections/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()
                ->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($receipt);
            $this->assertDatabaseCount('stock_movements', $before + 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_native_staff_review_is_private_and_recoverable_only_with_current_device_access(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            $version = ['protocol_version' => 1, 'staff_version' => 1];
            config(['assistant_platform.records_enabled' => true, 'assistant_platform.staff_enabled' => false]);
            $this->api('staff/capabilities', $version)->assertNotFound();
            config(['assistant_platform.staff_enabled' => true]);
            $this->api('staff/capabilities', $version)->assertOk()->assertJsonFragment(['employee.create']);
            $request = $version + ['action' => 'employee.create', 'request_key' => (string) Str::uuid(),
                'form' => ['code' => '0012', 'name' => 'نور', 'phone' => null, 'job_title' => null, 'hire_date' => null]];
            $this->api('staff/prepare', ['form' => ['default_salary' => '100.00'] + $request['form']] + $request)
                ->assertUnprocessable()->assertJsonMissingPath('terms');
            $review = $this->api('staff/prepare', $request)->assertOk()->assertJsonPath('terms.code', '0012')
                ->assertJsonMissingPath('terms.after.default_salary')->assertJsonMissingPath('terms.after.salary_currency_code')->json();
            $event = $version + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref'])
                + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
            $event['payload_digest'] = Json::computeDigest($event);
            $this->assertDatabaseMissing('employees', ['company_id' => $this->company->id, 'code' => '0012']);
            $receipt = $this->api('staff/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'active')
                ->assertJsonPath('record.number', '0012')->assertJsonMissingPath('terms')->json();
            self::assertEqualsCanonicalizing(['id', 'number'], array_keys($receipt['record']));
            self::assertStringNotContainsString('نور', json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $this->api('staff/confirm', $event)->assertOk()->assertExactJson($receipt);
            $lookup = $version + Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']);
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('staff/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertUnauthorized()
                ->assertJsonMissingPath('record');
            $this->signIn();
            config(['assistant_platform.staff_enabled' => false, 'assistant_platform.enabled' => false]);
            $this->api('staff/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()->assertExactJson($receipt);
            $this->assertDatabaseHas('employees', ['public_id' => $receipt['record']['id'],
                'company_id' => $this->company->id, 'code' => '0012', 'name' => 'نور']);
            self::assertSame(1, DB::table('audit_events')->where('company_id', $this->company->id)->where('event_key', 'employee.created')->count());
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_bearer_record_approval_is_scoped_idempotent_and_recoverable_while_disabled(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            $version = ['protocol_version' => 1, 'record_version' => 1];
            $this->api('records/capabilities', $version)->assertNotFound();
            config(['assistant_platform.records_enabled' => true]);
            $this->api('records/capabilities', $version)->assertOk()->assertJsonFragment(['vendor.create']);
            $form = $version + ['action' => 'vendor.create', 'form' => [
                'name_ar' => 'ورّاق', 'name_en' => 'Book supplier', 'phone' => null, 'code' => 'V-01',
                'currency' => 'ILS', 'preferred_locale' => 'ar',
            ]];
            $review = $this->api('records/prepare', $form + ['request_key' => (string) Str::uuid()])->assertOk()->json();
            $parent = Arr::only($review, ['review_ref', 'operation_ref', 'revision']);
            $confirm = $version + $parent + Arr::only($review, ['review_digest', 'action_ref'])
                + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
            $confirm['payload_digest'] = Json::computeDigest($confirm);
            $lookup = $version + Arr::only($confirm, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']);
            $this->api('records/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('state', 'known_absent');
            $result = $this->api('records/confirm', $confirm)->assertOk()->assertHeader('X-Assistant-Record-Status', 'active')
                ->assertJsonPath('record.number', 'V-01')->assertJsonPath('action', 'vendor.create')->json();
            $this->api('records/confirm', $confirm)->assertOk()->assertExactJson($result);
            $this->api('workflows/confirm', $this->cashApproval($confirm['client_event_id']))->assertConflict();
            $second = $this->api('records/prepare', $version + ['action' => 'vendor.create', 'request_key' => (string) Str::uuid(),
                'form' => array_replace($form['form'], ['name_ar' => 'آخر', 'name_en' => null, 'code' => 'V-02'])])->assertOk()->json();
            $other = $version + Arr::only($second, ['review_ref', 'operation_ref', 'revision', 'review_digest', 'action_ref'])
                + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
            $this->signIn();
            $this->api('records/confirm', $other + ['payload_digest' => Json::computeDigest($other)])->assertConflict();
            config(['mobile.merchant_api_enabled' => false, 'assistant_platform.records_enabled' => false]);
            $this->api('records/capabilities', $version)->assertNotFound();
            $this->api('records/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()
                ->assertHeader('X-Assistant-Record-Status', 'active')->assertExactJson($result);
            $this->api('records/cancel', $version + Arr::only($second, ['review_ref', 'operation_ref', 'revision'])
                + ['request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('state', 'cancelled');
            self::assertSame(1, DB::table('vendors')->where('company_id', $this->company->id)->where('code', 'V-01')->count());
            $this->assertDatabaseMissing('vendors', ['code' => 'V-02']);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('assistant_charge_attempts', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_bearer_update_rejects_cross_profile_parents_and_recovers_only_the_selected_contact(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            config(['assistant_platform.records_enabled' => true]);
            $version = ['protocol_version' => 1, 'update_version' => 1];
            $this->api('updates/capabilities', $version)->assertNotFound();
            config(['assistant_platform.updates_enabled' => true]);
            $this->api('updates/capabilities', $version)->assertOk()->assertJsonFragment(['customer.edit']);
            $review = $this->api('updates/prepare', $version + ['action' => 'customer.edit', 'request_key' => (string) Str::uuid(),
                'form' => ['party' => 'الندى', 'changes' => ['phone' => '00503']]])->assertOk()
                ->assertJsonPath('terms.party.id', $this->customer->public_id)->json();
            $parent = Arr::only($review, ['operation_ref', 'review_ref', 'revision']);
            $this->api('records/cancel', ['record_version' => 1, 'request_key' => (string) Str::uuid()] + $parent)->assertForbidden();
            $event = $version + $parent + Arr::only($review, ['review_digest', 'action_ref'])
                + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
            $event['payload_digest'] = Json::computeDigest($event);
            $saved = $this->api('updates/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'active')
                ->assertJsonPath('record.id', $this->customer->public_id)->json();
            $this->api('updates/confirm', $event)->assertOk()->assertExactJson($saved);
            $this->api('workflows/confirm', $this->cashApproval($event['client_event_id']))->assertConflict();
            $this->signIn();
            config(['mobile.merchant_api_enabled' => false, 'assistant_platform.updates_enabled' => false, 'assistant_platform.enabled' => false]);
            $lookup = $version + Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']);
            $this->api('updates/status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()->assertExactJson($saved);
            $this->assertDatabaseHas('customers', ['id' => $this->customer->id, 'company_id' => $this->company->id, 'phone' => '00503']);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_charge_attempts', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_cash_approvals_and_ordinary_online_and_offline_sales_share_company_event_ids(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            config(['assistant_platform.workflows_enabled' => true, 'mobile.v2_offline_sales_enabled' => true]);
            if (! Route::has('mobile.v2.offline-sale-lease')) {
                Route::prefix('api/mobile/v2')->middleware(MobileV2ApiBoundary::class)->group(base_path('routes/mobile-v2.php'));
            }
            CompanyMobileSetting::updateOrCreate(['company_id' => $this->company->id], [
                'walk_in_customer_id' => $this->customer->id, 'default_warehouse_id' => $this->warehouse->id,
                'approved_cash_account_id' => $this->cash->id, 'default_tax_rate_id' => null,
                'offline_policy_enabled' => true, 'offline_cash_only' => true, 'max_offline_hours' => 1,
                'max_offline_sales_count' => 1, 'max_offline_total_amount' => '25.000000',
            ]);
            $sale = [
                'device_id' => $this->device, 'customer_id' => $this->customer->public_id,
                'warehouse_id' => $this->warehouse->public_id, 'currency' => 'ILS',
                'lines' => [['product_id' => $this->products[0]->public_id, 'product_unit_id' => $this->products[0]->baseUnit()->sole()->public_id,
                    'conversion_to_base' => '1.000000', 'quantity' => '1.000000', 'unit_price' => '25.000000',
                    'tax_rate_id' => null, 'tax_rate' => '0.000000', 'tax_inclusive' => false]],
                'payment' => ['settlement_mode' => 'full', 'payment_method' => 'cash',
                    'cash_account_id' => $this->cash->public_id, 'amount' => '25.000000'],
            ];
            $this->signIn();
            $root = 'https://localhost/api/mobile/v2/companies/'.$this->company->public_id;
            $lease = $this->withToken($this->bearer)->postJson($root.'/offline-sale-lease', [
                'catalog_snapshot_version' => CatalogSnapshot::version($this->company),
            ])->assertOk()->json();

            $approval = $this->cashApproval((string) Str::uuid());
            $receipt = $this->api('workflows/confirm', $approval)->assertOk()->assertJsonPath('state', 'committed')
                ->assertJsonPath('terms.amount', '50.00')->json();
            $this->assertDatabaseCount('mobile_event_receipts', 0);
            $batches = DB::table('posting_batches')->count();
            $movements = DB::table('stock_movements')->count();
            config(['assistant_platform.enabled' => false, 'assistant_platform.workflows_enabled' => false]);
            $collision = $sale + ['client_event_id' => $approval['client_event_id']];
            $this->postJson($root.'/sales/online-cash', $collision)->assertConflict()
                ->assertExactJson(['error' => ['code' => 'CONFLICT', 'message' => 'Resource state conflict.']]);
            $invalidLease = ['lease_id' => (string) Str::uuid()] + $lease;
            $this->postJson($root.'/offline-events', $this->offlineWire($collision, $invalidLease))->assertConflict()
                ->assertJsonPath('error.conflict_evidence.reason', 'LEASE_INVALID');
            $this->postJson($root.'/offline-events', $this->offlineWire($collision, $lease))->assertConflict()
                ->assertJsonPath('error.conflict_evidence.reason', 'EVENT_PAYLOAD_CHANGED');
            $this->get($root.'/offline-events/'.$approval['client_event_id'].'/status', ['Accept' => 'application/json'])->assertOk()
                ->assertJsonPath('status', 'unknown')->assertJsonPath('payload_digest', null)->assertJsonPath('official_invoice', null);
            $this->assertDatabaseCount('mobile_event_receipts', 0);
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('posting_batches', $batches);
            $this->assertDatabaseCount('stock_movements', $movements);
            $this->assertDatabaseHas('mobile_offline_sale_leases', ['id' => $lease['lease_id'], 'posted_sales_count' => 0, 'posted_total_amount' => '0.000000']);

            config(['assistant_platform.enabled' => true, 'assistant_platform.workflows_enabled' => true]);
            $this->api('workflows/confirm', $approval)->assertOk()->assertExactJson($receipt);
            foreach (['/sales/online-cash' => 201, '/offline-events' => 200] as $path => $status) {
                $eventId = (string) Str::uuid();
                $intent = $sale + ['client_event_id' => $eventId];
                $wire = $path === '/offline-events' ? $this->offlineWire($intent, $lease) : $intent;
                $posted = $this->postJson($root.$path, $wire)->assertStatus($status)->assertJsonPath('status', 'posted')->json();
                $other = $this->cashApproval($eventId);
                $this->api('workflows/confirm', $other)->assertConflict()->assertJsonPath('code', 'CONFLICT');
                $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $other['request_key']]);
                $this->postJson($root.$path, $wire)->assertOk()->assertExactJson($posted);
            }
            $this->assertDatabaseCount('mobile_event_receipts', 2);
            $this->assertDatabaseCount('sales_invoices', 3);
            $this->assertDatabaseCount('customer_payments', 3);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseHas('mobile_offline_sale_leases', ['id' => $lease['lease_id'], 'posted_sales_count' => 1, 'posted_total_amount' => '25.000000']);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_bearer_authority_root_rollback_replay_and_lookup_after_reauthentication(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            $this->signIn();
            $this->api('capabilities', ['card_versions' => [1]])->assertOk()->assertJsonFragment(['sale.cash.partial']);
            $proposal = $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_EN]])
                ->assertOk()->assertJsonPath('terms.total', '172.00')->json();
            $revised = $this->api('revise', ['request_key' => (string) Str::uuid(),
                'change' => ['kind' => 'choose', 'choice_ref' => $proposal['terms']['lines'][0]['offer']['choice_ref']]]
                + Arr::only($proposal, ['review_ref', 'operation_ref', 'revision']))->assertOk()->assertJsonPath('terms.total', '168.00')->json();
            $confirm = ['protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
                + Arr::only($revised, ['review_ref', 'operation_ref', 'revision', 'review_digest', 'action_ref']);
            $confirm['payload_digest'] = Json::computeDigest($confirm);
            $lookup = Arr::only($confirm, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
            $paymentWritten = false;
            DB::listen(static function ($query) use (&$paymentWritten): void {
                if (str_starts_with(strtolower($query->sql), 'insert into `customer_payments`')) {
                    $paymentWritten = true;
                }
            });
            ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = 'after_payment';
            $this->api('confirm', $confirm)->assertStatus(500)->assertJsonPath('code', 'UNAVAILABLE');
            ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = null;
            self::assertTrue($paymentWritten, 'The injected failure must follow both financial legs.');
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('mobile_event_receipts', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('state', 'known_absent');
            $receipt = $this->api('confirm', $confirm)->assertOk()->assertHeader('X-Assistant-Document-Status', 'posted')->assertJsonPath('state', 'committed')
                ->assertJsonPath('total', '168.00')->assertJsonPath('due', '68.00')->json();
            $this->api('confirm', $confirm)->assertExactJson($receipt);
            $event = DB::table('mobile_event_receipts')->where('company_id', $this->company->id)
                ->where('client_event_id', $confirm['client_event_id'])->sole();
            $replay = app(MobileEventReceiptManager::class)->recordOrReplay($this->company->id, $confirm['client_event_id'],
                hash('sha256', $this->bearer), 2, 'v2_online_sale_intent', $event->original_canonical_bytes);
            self::assertSame('replay', $replay['outcome']);
            self::assertSame($receipt['invoice_id'], $replay['sales_invoice_public_id']);
            self::assertSame($receipt['payment_id'], $replay['customer_payment_public_id']);
            DB::table('assistant_platform')->update(['enabled' => false]);
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertUnauthorized();
            $this->signIn();
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()
                ->assertHeader('X-Assistant-Document-Status', 'posted')->assertExactJson($receipt);
            $this->assertDatabaseCount('sales_invoices', 2);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('mobile_event_receipts', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
            self::assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::query()->sole(), $this->owner, reason: 'Synthetic correction');
            app(CompanyContext::class)->clearSessionless();
            auth()->forgetGuards();
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()
                ->assertHeader('X-Assistant-Document-Status', 'reversed')->assertExactJson($receipt);
            $this->assertDatabaseCount('mobile_event_receipts', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('customer_payments', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema(static function (): void {
                ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = null;
            });
        }
    }

    public function test_native_alias_requires_live_memory_and_device(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->nativeFixture();
            config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
                'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true, 'assistant_platform.aliases_enabled' => true]);
            AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
                'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => ['customers.statement']],
            ]]);
            $this->customer->update(['code' => '001']);
            $this->signIn();
            $version = ['profile_version' => 1];
            $options = $this->api('profiles/capabilities', $version)->assertOk()->json('consent');
            $this->assertIsArray($options);
            $memory = collect($options)->firstWhere('purpose', 'memory');
            $grant = $this->api('profiles/consent', $version + ['allowed' => true, 'request_key' => (string) Str::uuid()] + $memory)->assertOk()->json('revision');
            $day = now($this->company->timezone)->toDateString();
            $label = $this->api('statements/read', ['statement_version' => 1, 'metric' => 'customers.statement',
                'request_key' => (string) Str::uuid(), 'party_code' => '001', 'party_id' => null,
                'currency' => 'ILS', 'page' => 1, 'from' => $day, 'to' => $day])
                ->assertOk()->assertJsonPath('party.id', $this->customer->public_id)->json('party.label');
            $this->assertContains($label, ['الندى', 'Al Nada Books']);
            $input = ['alias_version' => 1, 'nickname' => 'Store'];
            $this->api('aliases/remember', $input + ['request_key' => (string) Str::uuid(), 'party_code' => '001', 'party_id' => $this->customer->public_id, 'party_label' => $label, 'memory_revision' => $grant])->assertOk();
            $lookup = $input + ['request_key' => (string) Str::uuid()];
            $this->api('aliases/lookup', $lookup)->assertOk()->assertJsonPath('match.party.id', $this->customer->public_id)->assertJsonPath('match.source', 'native');
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('aliases/lookup', $lookup)->assertUnauthorized()->assertJsonMissingPath('match')->assertJsonMissingPath('revision');
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
