<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Models\AiCompanyPolicy;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantFollowUpTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const HEADER = ['X-Assistant-Follow-Up' => '1'];

    private AiCompanyPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->parse('2026-11-30 23:15:00 UTC'));
        $this->startWebAssistant();
        $this->tenant();
        $this->company->update(['timezone' => 'Asia/Hebron']);
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
            'assistant_platform.profiles_enabled' => true]);
        $this->policy = AiCompanyPolicy::where('company_id', $this->company->id)->sole();
        $this->policy->update(['follow_up_enabled' => true, 'settings' => [
            'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary']],
        ]]);
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,string|int> */
    private function ask(string $text = 'Sales last month after returns'): array
    {
        return ['profile_version' => 1, 'request_key' => (string) Str::uuid(), 'text' => $text];
    }

    public function test_fresh_bilingual_sales_follow_shop_time_returns_and_explicit_currency(): void
    {
        $ask = $this->ask();
        $read = fn (array $input) => $this->api('profiles/ask', $input, self::HEADER)->assertOk()
            ->assertJsonPath('kind', 'insight')->assertJsonPath('metric', 'sales.summary')
            ->assertJsonMissingPath('operation_ref')->json('rows');
        self::assertContains('144.00', array_column($read($ask), 'value'));
        $this->tenant();
        $return = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $this->priorInvoice->id, 'issue_date' => '2026-11-30',
            'lines' => [['sales_invoice_line_id' => $this->priorInvoice->lines()->sole()->id, 'quantity' => '1']],
        ]);
        app(PostSalesReturnAction::class)->execute($return, $this->owner);
        foreach ([$ask, $this->ask('كم بعنا الشهر الماضي بعد المرتجعات؟')] as $input) {
            $values = array_column($read($input), 'value');
            self::assertContains('2026-11-01 - 2026-11-30', $values);
            self::assertContains('120.00', $values);
        }
        $this->tenant();
        $this->invoice('30.25', '2', 'USD', ['issue_date' => '2026-11-30']);
        foreach (['Sales last month in USD after returns', 'كم بعنا الشهر الماضي USD بعد المرتجعات؟'] as $text) {
            $rows = $read($this->ask($text));
            self::assertContains('30.25', array_column(array_filter($rows, fn ($row) => $row['currency'] === 'USD'), 'value'));
            self::assertContains('60.50', array_column(array_filter($rows, fn ($row) => $row['currency'] === 'ILS'), 'value'));
            self::assertNotContains('120.00', array_column($rows, 'value'));
        }
        $this->assertDatabaseCount('assistant_operations', 0);
        Http::assertNothingSent();
    }

    public function test_web_claim_is_not_reusable_by_an_authenticated_device(): void
    {
        config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true, 'mobile.v2_cash_slice_enabled' => true]);
        $device = (string) Str::uuid();
        $bearer = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $device,
            'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
        MobileAccessToken::create(['token_hash' => hash('sha256', $bearer), 'device_id' => $device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        $ask = $this->ask();
        $this->api('profiles/ask', $ask, self::HEADER)->assertOk();
        auth()->forgetGuards();
        $this->withCredentials = false;
        app(CompanyContext::class)->clear(true);
        $url = 'https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/profiles/ask';
        $this->withToken($bearer)->postJson($url, $ask + ['protocol_version' => 1], self::HEADER)
            ->assertConflict()->assertJsonMissingPath('rows');
        $this->postJson($url, $this->ask() + ['protocol_version' => 1], self::HEADER)->assertOk();
    }

    public function test_replay_checks_mode_policy_and_live_grants(): void
    {
        $version = ['profile_version' => 1];
        $header = 'X-Assistant-Follow-Up';
        $this->api('profiles/capabilities', $version)->assertOk()->assertHeaderMissing($header);
        $this->api('profiles/capabilities', $version, [$header => '1, 1'])->assertStatus(400);
        $this->api('profiles/capabilities', $version, self::HEADER)->assertOk()->assertHeader($header, '1');
        $ask = $this->ask();
        $this->api('profiles/ask', $ask, self::HEADER)->assertOk();
        $this->api('profiles/ask', $ask)->assertConflict();
        $this->tenant();
        $this->policy->update(['follow_up_enabled' => false]);
        $this->api('profiles/ask', $ask, self::HEADER)->assertForbidden()->assertJsonMissingPath('rows');
        $this->tenant();
        $this->policy->update(['follow_up_enabled' => true]);
        $role = $this->owner->roles()->firstOrFail();
        self::assertInstanceOf(Role::class, $role);
        $role->revokePermissionTo('reports.sales.view');
        $this->api('profiles/capabilities', $version, self::HEADER)->assertOk()->assertHeaderMissing($header);
        $this->api('profiles/ask', $ask, self::HEADER)->assertForbidden()->assertJsonMissingPath('rows');
    }

    public function test_follow_up_cannot_replay_an_attached_sale(): void
    {
        $ask = $this->ask(self::SALE_AR);
        $this->api('profiles/ask', $ask)->assertOk()->assertJsonStructure(['operation_ref']);
        $this->api('profiles/ask', $ask, self::HEADER)->assertConflict()->assertJsonMissingPath('operation_ref');
        $this->assertDatabaseCount('assistant_operations', 1);
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_follow_up_cannot_start_an_operation_or_use_context_or_other_verbs(): void
    {
        $this->api('workflows/prepare', ['workflow_version' => 1, 'request_key' => (string) Str::uuid(),
            'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'], self::HEADER)->assertStatus(400);
        foreach (['0', '1, 1'] as $value) {
            $this->api('profiles/ask', $this->ask(), ['X-Assistant-Follow-Up' => $value])->assertStatus(400);
        }
        $this->api('profiles/ask', $this->ask() + ['context_ref' => (string) Str::uuid()], self::HEADER)->assertStatus(400);
        $this->api('profiles/ask', $this->ask() + ['operation_ref' => (string) Str::uuid()], self::HEADER)->assertStatus(400);
        $this->api('profiles/forget', ['profile_version' => 1, 'request_key' => (string) Str::uuid()], self::HEADER)->assertStatus(400);
        $this->api('profiles/ask', $this->ask(self::SALE_EN), self::HEADER)->assertForbidden();
        foreach (['Purchases last month', 'Sales this month', 'Sales last month in XXX after returns',
            'Sales last month after returns and sell A4'] as $text) {
            $this->api('profiles/ask', $this->ask($text), self::HEADER)->assertForbidden()->assertJsonMissingPath('rows');
        }
        $this->assertDatabaseCount('assistant_operations', 0);
        $this->assertDatabaseCount('assistant_operation_requests', 0);
        $this->assertDatabaseCount('sales_invoices', 1);
        Http::assertNothingSent();
    }
}
