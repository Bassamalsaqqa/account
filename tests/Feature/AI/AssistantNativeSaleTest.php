<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\ExecuteImmediateOnlineCashSaleAction;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantNativeSaleTest extends TestCase
{
    use AssistantSaleFixture;
    use EnforcesDisposableDatabaseOwnership;

    private string $device;

    private string $bearer;

    private function signIn(): void
    {
        $this->bearer = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileAccessToken::create(['token_hash' => hash('sha256', $this->bearer), 'device_id' => $this->device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        auth()->forgetGuards();
        app(CompanyContext::class)->clear(true);
    }

    /** @param array<string,mixed> $data */
    private function api(string $action, array $data): TestResponse
    {
        return $this->withToken($this->bearer)->postJson('https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/'.$action,
            $data + ['protocol_version' => 1])->assertHeader('X-Assistant-Time');
    }

    public function test_bearer_authority_root_rollback_replay_and_lookup_after_reauthentication(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true, 'mobile.v2_cash_slice_enabled' => true]);
            $this->assistantSaleFixture();
            AssistantPlatformFixture::enable($this->company);
            $this->device = (string) Str::uuid();
            MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $this->device,
                'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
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
            $receipt = $this->api('confirm', $confirm)->assertOk()->assertJsonPath('state', 'committed')
                ->assertJsonPath('total', '168.00')->assertJsonPath('due', '68.00')->json();
            $this->api('confirm', $confirm)->assertExactJson($receipt);
            DB::table('assistant_platform')->update(['enabled' => false]);
            MobileAccessToken::where('device_id', $this->device)->update(['revoked_at' => now()]);
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertUnauthorized();
            $this->signIn();
            $this->api('status', $lookup + ['lookup_id' => (string) Str::uuid()])->assertOk()->assertExactJson($receipt);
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
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema(static function (): void {
                ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = null;
            });
        }
    }
}
