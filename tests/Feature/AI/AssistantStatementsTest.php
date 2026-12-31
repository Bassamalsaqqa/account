<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\Insights\StatementPolicy;
use App\Models\AiCompanyPolicy;
use App\Models\Customer;
use App\Models\Vendor;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStatementsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['statement_version' => 1];

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->parse('2026-12-29 10:00:00 UTC'));
        $this->startWebAssistant();
        $this->tenant();
        $this->customer->update(['code' => '001', 'phone' => '5550000000']);
        $this->today = now($this->company->timezone)->toDateString();
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true,
            'assistant_platform.profiles_enabled' => true, 'assistant_platform.statements_enabled' => true]);
        $this->allow(StatementPolicy::KEYS);
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @param list<string> $keys */
    private function allow(array $keys): void
    {
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update(['settings' => [
            'questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary'], 'statement_reports' => $keys],
        ]]);
    }

    /** @return array<string,mixed> */
    private function requestPage(): array
    {
        return self::VERSION + ['request_key' => (string) Str::uuid(), 'metric' => 'customers.statement',
            'party_code' => '001', 'party_id' => null, 'page' => 1, 'currency' => 'ILS',
            'from' => $this->today, 'to' => $this->today];
    }

    private function revokeOwnerPermission(string $permission): void
    {
        $role = $this->owner->roles()->firstOrFail();
        $this->assertInstanceOf(Role::class, $role);
        $role->revokePermissionTo($permission);
    }

    public function test_statement_sharing_handoff_requires_current_share_permission(): void
    {
        $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->assertSee('statementReviewUrl()', false);
        $this->tenant();
        $this->revokeOwnerPermission('sales.document.share');
        $this->startAssistantSession();
        $this->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->assertDontSee('statementReviewUrl()', false);
        $this->api('statements/read', $this->requestPage())->assertOk();
    }

    public function test_customer_pages_carry_opening_value_and_match_the_current_party_without_disclosing_private_fields(): void
    {
        $numbers = [];
        for ($i = 1; $i <= 6; $i++) {
            $numbers[] = $this->invoice('1.0'.$i, '1', 'ILS', ['issue_date' => $this->today])->invoice_number;
        }
        $this->invoice('33.90', '3.50', 'USD', ['issue_date' => $this->today]);
        $this->api('statements/capabilities', self::VERSION)->assertOk()->assertHeader('X-Assistant-Shop-Date', $this->today)
            ->assertJsonPath('metrics', StatementPolicy::TRADE_KEYS)->assertJsonPath('kind', 'statement_capabilities');
        $request = $this->requestPage();
        $first = $this->api('statements/read', $request)->assertOk()->assertJsonPath('kind', 'statement')
            ->assertJsonPath('actor.id', $this->owner->public_id)->assertJsonPath('company.id', $this->company->public_id)
            ->assertJsonPath('party.id', $this->customer->public_id)->assertJsonPath('party_code', '001')
            ->assertJsonPath('total', 6)->assertJsonCount(5, 'rows')->assertJsonPath('rows.0.balance', '145.01')
            ->assertJsonPath('rows.4.balance', '149.15')->assertJsonPath('summary.opening', '144.00')
            ->assertJsonPath('summary.debits', '6.21')->assertJsonPath('summary.credits', '0.00')
            ->assertJsonPath('summary.closing', '150.21')->assertJsonMissingPath('rows.0.description')
            ->assertJsonMissingPath('rows.0.reference')->assertDontSee('5550000000')->assertDontSee('33.90')->json();
        self::assertSame(array_slice($numbers, 0, 5), array_column($first['rows'], 'number'));
        $second = ['page' => 2, 'party_id' => $first['party']['id']] + $this->requestPage();
        $this->api('statements/read', $second)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.number', $numbers[5])->assertJsonPath('rows.0.balance', '150.21')
            ->assertJsonPath('summary.closing', '150.21');
        $this->api('statements/read', ['currency' => 'USD'] + $request)->assertConflict();
        $this->api('statements/read', ['party_id' => (string) Str::ulid(), 'page' => 2] + $this->requestPage())
            ->assertUnprocessable()->assertJsonMissingPath('party');
        $this->tenant();
        $this->allow(['vendors.statement']);
        $this->api('statements/read', $second)->assertForbidden()->assertJsonMissingPath('rows');
        $this->api('statements/capabilities', self::VERSION)->assertJsonPath('metrics', ['vendors.statement']);
        Http::assertNothingSent();
    }

    public function test_reassigned_or_wrong_case_code_does_not_reveal_a_replacement_party(): void
    {
        $this->customer->update(['code' => 'Ab-001']);
        $this->api('statements/read', ['party_code' => 'ab-001'] + $this->requestPage())
            ->assertUnprocessable()->assertJsonMissingPath('party');
        $original = $this->api('statements/read', ['party_code' => 'Ab-001'] + $this->requestPage())
            ->assertOk()->json('party.id');
        $this->tenant();
        $this->customer->update(['code' => 'RETIRED']);
        $replacement = Customer::create(['code' => 'Ab-001', 'company_id' => $this->company->id,
            'name_ar' => 'عميل آخر', 'name_en' => 'Replacement', 'created_by' => $this->owner->id]);
        $this->api('statements/read', ['party_code' => 'Ab-001', 'party_id' => $original] + $this->requestPage())
            ->assertUnprocessable()->assertDontSee($replacement->public_id)->assertJsonMissingPath('summary');

        $this->tenant();
        $this->revokeOwnerPermission('customers.view');
        $this->api('statements/capabilities', self::VERSION)->assertOk()->assertJsonPath('metrics', ['vendors.statement']);
        $this->api('statements/read', ['party_code' => 'Ab-001'] + $this->requestPage())->assertForbidden()
            ->assertDontSee($replacement->public_id)->assertJsonMissingPath('rows');
    }

    public function test_vendor_credits_increase_the_payable_and_access_stops_immediately_with_cost_permission(): void
    {
        $vendor = Vendor::create(['code' => 'م-٠١', 'company_id' => $this->company->id,
            'name_en' => 'Paper', 'name_ar' => 'الورق', 'status' => 'active', 'created_by' => $this->owner->id]);
        app(PostOpeningTradeItemAction::class)->execute($this->company, 'vendor', $vendor->id, $this->today, '3.25', 'ILS',
            actor: $this->owner, idempotencyKey: (string) Str::uuid(), originalReference: '00042', notes: 'PRIVATE_NOTE');
        $request = ['metric' => 'vendors.statement', 'party_code' => $vendor->code] + $this->requestPage();
        $this->api('statements/read', $request)->assertOk()->assertJsonPath('party.id', $vendor->public_id)
            ->assertJsonPath('rows.0.type', 'opening_balance')->assertJsonPath('rows.0.credit', '3.25')
            ->assertJsonPath('rows.0.balance', '3.25')->assertJsonPath('summary.closing', '3.25')
            ->assertDontSee('PRIVATE_NOTE');
        $this->tenant();
        $this->revokeOwnerPermission('purchasing.cost.view');
        $this->api('statements/read', $request)->assertForbidden()->assertJsonMissingPath('summary');
        $this->api('statements/capabilities', self::VERSION)->assertOk()->assertJsonPath('metrics', ['customers.statement']);
    }

    public function test_empty_period_distinguishes_carried_balances_from_a_currency_with_no_data(): void
    {
        $this->api('statements/read', $this->requestPage())->assertOk()->assertJsonPath('summary.opening', '144.00')
            ->assertJsonPath('summary.closing', '144.00')->assertJsonPath('rows', [])->assertJsonPath('total', 0);
        $this->api('statements/read', ['currency' => 'USD'] + $this->requestPage())->assertOk()
            ->assertJsonPath('summary', null)->assertJsonPath('rows', []);
        $this->api('statements/read', ['from' => '2025-12-01'] + $this->requestPage())
            ->assertBadRequest()->assertJsonMissingPath('rows');
        foreach ([['currency' => 'ZZZ'], ['party_code' => '1'],
            ['to' => '2026-12-30'], ['page' => 2, 'party_id' => $this->customer->public_id]] as $change) {
            $this->api('statements/read', $change + $this->requestPage())->assertUnprocessable()->assertJsonMissingPath('rows');
        }
        $this->tenant();
        $this->customer->update(['status' => 'inactive']);
        $this->api('statements/read', $this->requestPage())->assertUnprocessable()->assertJsonMissingPath('party');
    }

    public function test_only_explicit_shop_opt_in_and_current_gates_grant_access_without_widening_the_provider_catalog(): void
    {
        self::assertSame([], array_intersect(AssistantReportCatalog::KEYS, StatementPolicy::KEYS));
        $this->allow([]);
        $this->api('statements/capabilities', self::VERSION)->assertOk()->assertJsonPath('metrics', []);
        $this->api('statements/read', $this->requestPage())->assertForbidden();
        $this->tenant();
        $this->allow(StatementPolicy::KEYS);
        config(['ai_assistant.disabled_company_ids' => [(string) $this->company->id]]);
        $this->api('statements/read', $this->requestPage())->assertStatus(503);
        config(['ai_assistant.disabled_company_ids' => [], 'assistant_platform.statements_enabled' => false]);
        $this->api('statements/capabilities', self::VERSION)->assertNotFound();
        config(['assistant_platform.statements_enabled' => true]);
        DB::table('assistant_platform')->where('id', 1)->update(['ceiling' => 0]);
        $this->api('statements/read', $this->requestPage())->assertStatus(503)->assertJsonMissingPath('rows');
        Http::assertNothingSent();
    }
}
