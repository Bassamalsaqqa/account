<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\ReverseExpenseAction;
use App\Actions\Money\ReverseMoneyTransferAction;
use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Application\AI\Messaging\MessageCards;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Messaging\Outbox;
use App\Models\Company;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\MoneyTransfer;
use App\Models\User;
use App\Models\VendorPayment;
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
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantOperationTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
    }

    /** @return array<string,mixed> */
    private function turn(): array
    {
        return ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_AR]];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    private function parentOf(array $review): array
    {
        return ['request_key' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision']);
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    private function confirm(array $review): array
    {
        $data = $this->parentOf($review) + ['protocol_version' => 1, 'client_event_id' => (string) Str::uuid()] + Arr::only($review, ['action_ref', 'review_digest']);

        return $data + ['payload_digest' => Json::computeDigest($data)];
    }

    /** @param array<string,mixed> $confirm
     * @return array<string,mixed>
     */
    private function lookup(array $confirm): array
    {
        return Arr::only($confirm, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']) + ['lookup_id' => (string) Str::uuid()];
    }

    public function test_edited_sale_is_atomic_and_recoverable_during_full_stop(): void
    {
        $this->api('capabilities', ['card_versions' => [1]])->assertOk()->assertJsonFragment(['sale.cash.partial']);
        $turn = $this->turn();
        $review = $this->api('turn', $turn)->assertOk()->assertJsonPath('terms.total', '172.00')->json();
        self::assertSame(Json::computeDigest($review['terms']), $review['review_digest']);
        $this->api('turn', $turn)->assertExactJson($review);
        $edit = $this->parentOf($review) + ['change' => ['kind' => 'choose', 'choice_ref' => $review['terms']['lines'][0]['offer']['choice_ref']]];
        $revised = $this->api('revise', $edit)->assertOk()->assertJsonPath('terms.total', '168.00')->assertJsonPath('terms.due', '68.00')->json();
        $this->api('revise', $edit)->assertExactJson($revised);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->api('confirm', $this->confirm($review))->assertStatus(409)->assertJsonPath('code', 'STALE_REVIEW');
        $confirm = $this->confirm($revised);
        $this->api('status', $this->lookup($confirm))->assertOk()->assertJsonPath('state', 'known_absent');
        DB::table('assistant_platform')->update(['held' => 1000]);
        $this->api('turn', $turn)->assertStatus(503)->assertJsonPath('code', 'STOPPED');
        $this->api('confirm', $confirm)->assertStatus(503)->assertJsonPath('code', 'STOPPED');
        $this->assertDatabaseCount('customer_payments', 0);
        DB::table('assistant_platform')->update(['held' => 0]);
        $receipt = $this->api('confirm', $confirm)->assertOk()->assertJsonPath('state', 'committed')->assertJsonPath('cash_received', '100.00')->json();
        $this->api('confirm', $confirm)->assertExactJson($receipt);
        $this->api('confirm', $this->confirm($revised))->assertStatus(409);
        $this->api('cancel', $this->parentOf($revised))->assertExactJson($receipt);
        DB::table('assistant_platform')->update(['enabled' => false]);
        $this->api('status', $this->lookup($confirm))->assertExactJson($receipt);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $stock = app(InventoryReconciliationService::class)->auditCompany($this->company);
        self::assertSame([], $stock->discrepancies);
        self::assertTrue($stock->isHealthy);
    }

    public function test_sale_recovery_reports_the_reversed_payment_without_changing_the_original_receipt(): void
    {
        $header = 'X-Assistant-Document-Status';
        $review = $this->api('turn', $this->turn())->assertOk()->assertHeaderMissing($header)->json();
        $confirm = $this->confirm($review);
        $this->api('status', $this->lookup($confirm))->assertOk()->assertJsonPath('state', 'known_absent')->assertHeaderMissing($header);
        $original = $this->api('confirm', $confirm)->assertOk()->assertHeader($header, 'posted')
            ->assertJsonPath('kind', 'receipt')->assertJsonPath('state', 'committed')->assertJsonMissingPath('document_status')
            ->assertJsonPath('cash_received', '100.00')->assertJsonPath('due', '72.00');
        $this->api('status', $this->lookup($confirm))->assertOk()->assertHeader($header, 'posted')->assertContent($original->getContent());

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $payment = CustomerPayment::where('public_id', $original->json('payment_id'))->sole();
        app(ReverseCustomerPaymentAction::class)->execute($payment, $this->owner, reason: 'Synthetic correction');
        DB::table('assistant_platform')->update(['enabled' => false]);

        foreach (['status' => $this->lookup($confirm), 'confirm' => $confirm, 'cancel' => $this->parentOf($review)] as $action => $input) {
            $this->api($action, $input)->assertOk()->assertHeader($header, 'reversed')->assertContent($original->getContent());
        }
        $this->api('status', ['client_event_id' => (string) Str::uuid()] + $this->lookup($confirm))
            ->assertConflict()->assertHeaderMissing($header)->assertJsonMissingPath('payment_id');
        $this->assertDatabaseHas('sales_invoices', ['public_id' => $original->json('invoice_id'), 'status' => 'posted']);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('money.receipt.view');
        $this->api('status', $this->lookup($confirm))->assertForbidden()->assertHeaderMissing($header)->assertJsonMissingPath('payment_id');
    }

    public function test_company_switch_stops_new_turns_and_both_financial_approvals_but_preserves_recovery(): void
    {
        config(['assistant_platform.workflows_enabled' => true, 'assistant_platform.profiles_enabled' => true]);
        $memory = collect($this->profile('capabilities')->assertOk()->json('consent'))->firstWhere('purpose', 'memory');
        $grant = $this->profile('consent', ['allowed' => true] + $memory)->assertOk()->json();
        $sale = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $payment = $this->workApproval($this->work('prepare', ['request_key' => (string) Str::uuid(),
            'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'])->assertOk()->json());
        $posted = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $result = $this->api('confirm', $posted)->assertOk()->json();
        $policy = DB::table('ai_company_policies')->where('company_id', $this->company->id);
        $policy->update(['enabled' => false, 'revision' => 2]);
        $this->api('turn', $this->turn())->assertStatus(503);
        $this->api('confirm', $sale)->assertStatus(503);
        $this->work('confirm', $payment)->assertStatus(503);
        $this->api('status', $this->lookup($posted))->assertExactJson($result);
        $this->profile('consent', ['purpose' => 'memory', 'allowed' => false, 'revision' => $grant['revision']])->assertOk();
        $policy->update(['enabled' => true, 'revision' => 3]);
        $this->api('confirm', $sale)->assertStatus(409);
        $this->work('confirm', $payment)->assertStatus(409);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    public function test_cheque_guidance_only_links_to_the_register_with_current_access(): void
    {
        $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->assertSee('data-assistant-checks', false);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('money.check.view');
        $this->startAssistantSession();
        $this->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->assertDontSee('data-assistant-checks', false);
    }

    public function test_workflow_stop_also_disables_the_original_sale_profile(): void
    {
        config(['assistant_platform.workflows_enabled' => true]);
        $sale = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        config(['assistant_platform.workflows_enabled' => false]);
        $this->api('capabilities', ['card_versions' => [1]])->assertOk()->assertJsonMissing(['sale.cash.partial']);
        $this->api('turn', $this->turn())->assertForbidden();
        $this->api('confirm', $sale)->assertForbidden();
        $this->api('status', $this->lookup($sale))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_pending_receipt_is_recoverable_after_a_real_login_but_an_old_review_cannot_post(): void
    {
        config(['assistant_platform.workflows_enabled' => true]);
        $unposted = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $payment = $this->workApproval($this->work('prepare', ['request_key' => (string) Str::uuid(),
            'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'])->assertOk()->json());
        $before = $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->viewData('assistantWorkspace');
        $result = $this->work('confirm', $payment)->assertOk()->json();
        $expired = $this->sessionId;
        DB::table('sessions')->where('id', $expired)->update(['last_activity' => now()->subDays(3)->timestamp]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
        app(CompanyContext::class)->clearSessionless();
        $this->withCookie(config('session.cookie'), $expired)
            ->post('/login', ['email' => $this->owner->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->owner);
        $this->sessionId = session()->getId();
        self::assertNotSame($expired, $this->sessionId);
        $after = $this->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->viewData('assistantWorkspace');
        $this->token = session()->token();
        $this->selection = (string) session('assistant_company_generation');
        self::assertSame($before['key'], $after['key']);
        self::assertNotSame($before['proof'], $after['proof']);
        $this->api('confirm', $unposted, ['X-Assistant-Workspace' => $before['proof']])->assertForbidden();
        $this->api('confirm', $unposted)->assertStatus(409);
        DB::table('assistant_platform')->where('id', 1)->update(['enabled' => false]);
        $this->api('status', $this->lookup($unposted))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->work('status', $this->lookup($payment))->assertExactJson($result);
        $this->api('cancel', $this->parentOf($unposted))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $unposted['operation_ref'], 'state' => 'cancelled']);
        $this->work('status', $this->lookup($payment))->assertExactJson($result);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    public function test_disabled_profiles_cannot_accumulate_fresh_forget_requests(): void
    {
        config(['assistant_platform.profiles_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->profile('forget')->assertNotFound();
        $this->profile('forget')->assertNotFound();
        $this->assertDatabaseCount('assistant_operation_requests', 0);
        config(['assistant_platform.enabled' => true, 'assistant_platform.workflows_enabled' => true]);
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        config(['assistant_platform.enabled' => false]);
        $forget = ['request_key' => (string) Str::uuid()];
        $this->profile('forget', $forget)->assertOk();
        $this->profile('forget', $forget)->assertOk();
        $this->profile('forget')->assertNotFound();
        $this->assertDatabaseCount('assistant_operation_requests', 2);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $review['operation_ref'], 'state' => 'cancelled']);
    }

    public function test_effective_company_budget_and_permission_stops_refuse_empty_erasure_but_keep_scoped_replay(): void
    {
        config(['assistant_platform.profiles_enabled' => true, 'assistant_platform.enabled' => true]);
        $policy = DB::table('ai_company_policies')->where('company_id', $this->company->id);
        $policy->update(['enabled' => false]);
        $this->profile('forget')->assertNotFound();
        $policy->update(['enabled' => true]);
        DB::table('assistant_platform')->update(['held' => 1000]);
        $this->profile('forget')->assertNotFound();
        DB::table('assistant_platform')->update(['held' => 0]);
        $this->assertDatabaseCount('assistant_operation_requests', 0);
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('ai.assistant.use');
        $forget = ['request_key' => (string) Str::uuid()];
        $this->profile('forget', $forget)->assertOk();
        $this->profile('forget', $forget)->assertOk();
        $this->profile('forget')->assertNotFound();
        $this->assertDatabaseCount('assistant_operation_requests', 2);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $review['operation_ref'], 'state' => 'cancelled']);
    }

    public function test_untrusted_requests_and_missing_membership_cannot_resolve_cards(): void
    {
        $turn = $this->turn();
        $this->api('turn', $turn, ['Origin' => 'https://example.invalid'])->assertForbidden();
        $this->api('turn', $turn, ['Authorization' => 'Bearer mixed'])->assertUnauthorized();
        $this->api('turn', $turn + ['company_id' => 1])->assertStatus(400);
        $this->api('turn', $turn, ['X-CSRF-TOKEN' => 'bad'])->assertForbidden();
        $this->api('turn', $turn, ['X-Assistant-Workspace' => 'bad'])->assertForbidden();
        $this->api('turn', $turn, ['Accept' => '*/*'])->assertStatus(406);
        DB::table('sessions')->where('id', $this->sessionId)->delete();
        $this->api('turn', $turn)->assertUnauthorized();
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_expiry_and_cancel_invalidate_actions_without_losing_recovery(): void
    {
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        $first = $this->confirm($review);
        $this->travel(12)->minutes();
        $this->api('confirm', $first)->assertStatus(409);
        $this->api('status', $this->lookup($first))->assertOk()->assertJsonPath('state', 'known_absent');
        $refreshed = $this->api('revise', $this->parentOf($review) + ['change' => ['kind' => 'refresh']])->assertOk()->assertJsonPath('revision', 2)->json();
        self::assertNotSame($review['action_ref'], $refreshed['action_ref']);
        $this->api('status', $this->lookup($first))->assertOk()->assertJsonPath('state', 'cancelled')
            ->assertJsonMissingPath('action_ref')->assertJsonMissingPath('review_ref');
        $this->api('status', ['payload_digest' => 'sha256:'.str_repeat('a', 64)] + $this->lookup($first))
            ->assertOk()->assertJsonPath('state', 'unknown');
        $this->api('cancel', $this->parentOf($refreshed))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->api('confirm', $this->confirm($refreshed))->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    /** @param array<string,mixed> $fields */
    private function profile(string $verb, array $fields = []): TestResponse
    {
        return $this->api('profiles/'.$verb, $fields + ['profile_version' => 1] +
            (in_array($verb, ['workspace', 'capabilities'], true) ? [] : ['request_key' => (string) Str::uuid()]));
    }

    public function test_customer_balance_questions_keep_priority_over_price_keywords(): void
    {
        config(['assistant_platform.profiles_enabled' => true]);
        $this->customer->update(['name_en' => 'Price Brothers']);
        foreach ([false, true] as $enabled) {
            config(['assistant_platform.catalogue_prices_enabled' => $enabled]);
            $this->api('profiles/ask', ['profile_version' => 1, 'request_key' => (string) Str::uuid(),
                'text' => 'How much does Price Brothers owe us?'], $enabled ? ['X-Assistant-Catalogue-Price' => '1'] : [])
                ->assertOk()->assertJsonPath('metric', 'record.balance')->assertJsonPath('record.id', $this->customer->public_id);
        }
    }

    public function test_catalogue_price_requires_negotiation_and_never_starts_a_sale(): void
    {
        config(['assistant_platform.profiles_enabled' => true, 'ai_assistant.questions.enabled' => true]);
        $this->products[0]->update(['name_ar' => 'الورق']);
        $header = ['X-Assistant-Catalogue-Price' => '1'];
        $version = ['profile_version' => 1];
        $ask = $version + ['request_key' => (string) Str::uuid(), 'text' => 'طلّعلي سعر الورق من غير فاتورة'];
        $caps = fn (array $headers) => $this->api('profiles/capabilities', $version, $headers)->assertOk()->json('metrics');
        $metric = 'catalogue.sale-price';
        self::assertNotContains($metric, $caps($header));
        $this->api('profiles/ask', $ask, $header)->assertForbidden();
        config(['assistant_platform.catalogue_prices_enabled' => true]);
        self::assertNotContains($metric, $caps([]));
        self::assertNotContains($metric, $caps(['X-Assistant-Catalogue-Price' => '2']));
        self::assertContains($metric, $caps($header));
        $this->api('profiles/ask', $ask)->assertForbidden();
        $read = fn () => $this->api('profiles/ask', $ask, $header)->assertOk()
            ->assertJsonPath('kind', 'insight')->assertJsonPath('metric', $metric);
        $read()->assertJsonFragment(['value' => '25.00', 'currency' => 'ILS']);
        $this->products[0]->update(['default_sale_price_base' => '29.99']);
        $read()->assertJsonFragment(['value' => '29.99', 'currency' => 'ILS']);
        config(['assistant_platform.catalogue_prices_enabled' => false]);
        $this->api('profiles/ask', $ask, $header)->assertForbidden();
        config(['assistant_platform.catalogue_prices_enabled' => true]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo(['inventory.stock.view', 'inventory.product.manage']);
        self::assertNotContains($metric, $caps($header));
        $this->api('profiles/ask', $ask, $header)->assertForbidden();
        $this->assertDatabaseCount('assistant_operations', 0);
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_private_workspace_is_optional_and_cannot_reuse_a_review_after_handoff(): void
    {
        $this->profile('capabilities')->assertNotFound();
        config(['assistant_platform.profiles_enabled' => true]);
        $this->profile('capabilities', ['company_id' => 'forged'])->assertStatus(400);
        $this->profile('capabilities', ['profile_version' => 2])->assertStatus(422);
        $caps = $this->profile('capabilities')->assertOk()->assertJsonPath('kind', 'profiles')->json();
        $memory = collect($caps['consent'])->firstWhere('purpose', 'memory');
        self::assertFalse($memory['allowed']);
        $this->profile('workspace')->assertForbidden();
        $accept = ['allowed' => true, 'request_key' => (string) Str::uuid()] + $memory;
        $accepted = $this->profile('consent', $accept)->assertOk()->assertJsonPath('allowed', true)->json();
        $this->profile('consent', $accept)->assertExactJson($accepted);
        $this->profile('consent', ['allowed' => false] + $accept)->assertStatus(409);
        $this->profile('consent', ['request_key' => (string) Str::uuid()] + $accept)->assertStatus(409);
        $ask = ['request_key' => (string) Str::uuid(), 'text' => self::SALE_AR];
        $review = $this->profile('ask', $ask)->assertOk()->assertJsonPath('terms.total', '172.00')->json();
        $this->profile('ask', $ask)->assertExactJson($review);
        $this->api('turn', ['request_key' => $ask['request_key']] + $this->turn())->assertStatus(409);
        $pending = $this->profile('workspace')->assertOk()->assertJsonCount(1, 'pending')->json('pending.0');
        self::assertSame($review['operation_ref'], $pending['operation_ref']);
        self::assertArrayNotHasKey('action_ref', $pending);
        $this->profile('handoff', $this->parentOf($review) + ['destination' => 'native'])->assertForbidden();
        $ticket = $this->profile('handoff', $this->parentOf($review) + ['destination' => 'web'])->assertOk()->json();
        $resume = ['request_key' => (string) Str::uuid()] + Arr::only($ticket, ['operation_ref', 'handoff_ref']);
        $this->profile('resume', ['handoff_ref' => str_repeat('X', 43)] + $resume)->assertStatus(409);
        $new = $this->profile('resume', $resume)->assertOk()->assertJsonPath('revision', 2)->json();
        self::assertNotSame($review['action_ref'], $new['action_ref']);
        self::assertSame($review['operation_ref'], $new['operation_ref']);
        $this->profile('resume', $resume)->assertExactJson($new);
        $this->profile('resume', ['request_key' => (string) Str::uuid()] + $resume)->assertStatus(409);
        $this->api('confirm', $this->confirm($review))->assertStatus(409);
        $posted = $this->api('confirm', $this->confirm($new))->assertOk()->assertJsonPath('state', 'committed')->json();
        $this->profile('workspace')->assertOk()->assertJsonCount(0, 'pending');
        $this->profile('forget')->assertOk();
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $posted['operation_ref'], 'state' => 'committed']);
        $this->assertDatabaseCount('customer_payments', 1);
    }

    public function test_stop_permits_only_withdrawal_and_forgetting_without_reactivating_stale_requests(): void
    {
        config(['assistant_platform.profiles_enabled' => true]);
        $memory = collect($this->profile('capabilities')->assertOk()->json('consent'))->firstWhere('purpose', 'memory');
        $grant = $this->profile('consent', ['allowed' => true] + $memory)->assertOk()->json();
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        $this->profile('handoff', $this->parentOf($review) + ['destination' => 'web'])->assertOk();
        DB::table('assistant_platform')->where('id', 1)->update(['held' => 1000]);
        $caps = $this->profile('capabilities')->assertOk()->json();
        self::assertEqualsCanonicalizing(['consent', 'forget'], $caps['actions']);
        self::assertSame([], $caps['metrics']);
        $this->profile('ask', ['text' => self::SALE_AR])->assertStatus(503);
        $this->profile('workspace')->assertStatus(503);
        $forget = ['request_key' => (string) Str::uuid()];
        $this->profile('forget', $forget)->assertOk()->assertJsonPath('kind', 'forgotten');
        $this->assertDatabaseCount('assistant_handoffs', 0);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $review['operation_ref'], 'state' => 'cancelled', 'sealed_review' => null]);
        $this->profile('capabilities')->assertOk()->assertJsonPath('actions', ['consent']);
        $this->profile('forget')->assertNotFound();
        $this->profile('forget', $forget)->assertOk()->assertJsonPath('kind', 'forgotten');
        $withdrawn = $this->profile('consent', ['purpose' => 'memory', 'allowed' => false, 'revision' => $grant['revision']])->assertOk()->json();
        $this->profile('consent', ['purpose' => 'memory', 'allowed' => true, 'revision' => $withdrawn['revision']])->assertStatus(503);
        $this->profile('forget')->assertNotFound();
        $this->profile('forget', $forget)->assertOk()->assertJsonPath('kind', 'forgotten');
        DB::table('assistant_platform')->where('id', 1)->update(['held' => 0]);
        $this->api('confirm', $this->confirm($review))->assertStatus(409);
        $new = $this->api('turn', $this->turn())->assertOk()->json();
        $this->profile('forget', $forget)->assertOk();
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $new['operation_ref'], 'state' => 'awaiting_confirmation']);
    }

    public function test_memory_withdrawal_removes_the_review_without_requiring_a_second_erasure(): void
    {
        config(['assistant_platform.profiles_enabled' => true]);
        $memory = collect($this->profile('capabilities')->assertOk()->json('consent'))->firstWhere('purpose', 'memory');
        $grant = $this->profile('consent', ['allowed' => true] + $memory)->assertOk()->json();
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        $this->profile('handoff', $this->parentOf($review) + ['destination' => 'web'])->assertOk();
        DB::table('assistant_platform')->where('id', 1)->update(['held' => 1000]);
        $this->profile('consent', ['purpose' => 'memory', 'allowed' => false, 'revision' => $grant['revision']])->assertOk();
        $this->assertDatabaseCount('assistant_handoffs', 0);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $review['operation_ref'], 'state' => 'cancelled', 'sealed_review' => null]);
        $this->profile('forget')->assertNotFound();
        $this->assertDatabaseCount('assistant_operation_requests', 4);
    }

    #[TestWith(['forget'])]
    #[TestWith(['consent'])]
    public function test_profile_erasure_removes_messaging_reviews_but_keeps_unresolved_lookups(string $verb): void
    {
        config(['assistant_platform.profiles_enabled' => true]);
        $memory = collect($this->profile('capabilities')->assertOk()->json('consent'))->firstWhere('purpose', 'memory');
        $grant = $this->profile('consent', ['allowed' => true] + $memory)->assertOk()->json();
        $review = $this->api('turn', $this->turn())->assertOk()->json();
        $binding = hash('sha256', 'private sender');
        $operation = ['operation_ref' => $review['operation_ref']];
        DB::table('assistant_operations')->where($operation)->update(['channel' => 'messaging', 'binding' => $binding, 'workspace' => $binding]);
        $expires = now()->addMinutes(5)->toDateTimeString();
        Outbox::enqueue($binding, 'reply', 'queued', ['card' => $review], $expires);
        $queued = DB::table('assistant_message_outbox')->sole();
        $recipient = (object) ['private_device' => true, 'last_inbound_at' => now()->toDateTimeString()];
        [, $retained] = app(MessageCards::class)->render($queued, $recipient, ['card' => $review]);
        self::assertSame($review['terms']['customer']['label'], $retained['correction']['customer']);
        self::assertSame($review['terms']['lines'][0]['quantity'], $retained['correction']['lines'][0]['quantity']);
        self::assertNotEmpty($retained['actions']);
        $reply = Arr::only((array) $queued, ['kind', 'binding', 'operation', 'created_at', 'expires_at']);
        foreach (['sending', 'sent'] as $state) {
            DB::table('assistant_message_outbox')->insert($reply + ['state' => $state, 'revision' => $queued->revision,
                'delivery' => hash('sha256', $state), 'payload' => MessagingChannel::seal($retained)]);
        }
        $status = ['action' => 'status', 'data' => Outbox::lookup($this->confirm($review))];
        $checking = ['binding' => $binding, 'state' => 'checking', 'payload' => MessagingChannel::seal($status)];
        DB::table('assistant_message_inbox')->insert($checking + ['provider_id' => hash('sha256', 'inbound'),
            'fingerprint' => hash('sha256', 'status'), 'created_at' => now(), 'expires_at' => $expires]);
        $lookup = $reply + ['state' => 'sent', 'delivery' => hash('sha256', 'result'),
            'payload' => MessagingChannel::seal(['actions' => [hash('sha256', 'button') => $status]])];
        DB::table('assistant_message_outbox')->insert($lookup);

        DB::table('assistant_platform')->update(['held' => 1000]);
        $this->profile($verb, $verb === 'forget' ? [] : ['purpose' => 'memory', 'allowed' => false, 'revision' => $grant['revision']])->assertOk();
        $this->assertDatabaseHas('assistant_operations', $operation + ['state' => 'cancelled', 'sealed_review' => null]);
        self::assertSame(3, DB::table('assistant_message_outbox')->where('operation', $review['operation_ref'])
            ->where('state', 'invalidated')->whereNull('payload')->count());
        Outbox::enqueue($binding, 'reply', 'late', ['card' => $review], $expires);
        $this->assertDatabaseCount('assistant_message_outbox', 4);
        $this->assertDatabaseHas('assistant_message_outbox', $lookup);
        $this->assertDatabaseHas('assistant_message_inbox', $checking);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_forget_preserves_messaging_replies_for_other_actors_shops_and_claimed_decisions(): void
    {
        config(['assistant_platform.profiles_enabled' => true]);
        $confirm = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $base = (array) DB::table('assistant_operations')->sole();
        $receipt = $this->api('confirm', $confirm)->assertOk()->assertJsonPath('state', 'committed')->json();
        Outbox::enqueue(hash('sha256', 'private sender'), 'reply', 'receipt', ['card' => $receipt], now()->addMinutes(5)->toDateTimeString());
        foreach ([
            ['actor_id' => User::factory()->create()->id],
            ['company_id' => Company::factory()->create()->id],
            ['request_key' => (string) Str::uuid()],
        ] as $scope) {
            $ref = (string) Str::uuid();
            $binding = hash('sha256', $ref);
            DB::table('assistant_operations')->insert($scope + ['operation_ref' => $ref, 'review_ref' => (string) Str::uuid(),
                'channel' => 'messaging', 'binding' => $binding, 'workspace' => $binding, 'sealed_review' => MessagingChannel::seal(['fixture' => $ref])] + $base);
            DB::table('assistant_message_outbox')->insert(['operation' => $ref, 'binding' => $binding, 'kind' => 'reply',
                'revision' => 1, 'delivery' => hash('sha256', 'reply'.$ref), 'state' => 'sent', 'payload' => MessagingChannel::seal(['handoff' => true]),
                'created_at' => now(), 'expires_at' => now()->addMinutes(5)]);
        }
        $before = DB::table('assistant_message_outbox')->orderBy('id')->get();
        $this->profile('forget')->assertOk();
        self::assertEquals($before, DB::table('assistant_message_outbox')->orderBy('id')->get());
        self::assertSame(3, DB::table('assistant_operations')->where('state', 'awaiting_confirmation')->whereNotNull('sealed_review')->count());
        $this->api('status', $this->lookup($confirm))->assertExactJson($receipt);
        $this->assertDatabaseCount('customer_payments', 1);
    }

    /** @param array<string,mixed> $fields */
    private function work(string $verb, array $fields = []): TestResponse
    {
        return $this->api('workflows/'.$verb, $fields + ['workflow_version' => 1]);
    }

    /** @param array<string,mixed> $card
     * @return array<string,mixed> */
    private function workApproval(array $card): array
    {
        $confirm = $this->confirm($card) + ['workflow_version' => 1];
        unset($confirm['payload_digest']);

        return $confirm + ['payload_digest' => Json::computeDigest($confirm)];
    }

    public function test_cash_workflow_requires_the_exact_current_human_decision_and_recovers_the_official_document(): void
    {
        config(['assistant_platform.workflows_enabled' => false]);
        $this->work('capabilities')->assertNotFound();
        config(['assistant_platform.workflows_enabled' => true]);
        $this->work('capabilities')->assertOk()->assertJsonFragment(['customer.receipt']);
        $this->work('capabilities', ['actor' => 'forged'])->assertStatus(400);
        $input = ['request_key' => (string) Str::uuid(), 'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'];
        $first = $this->work('prepare', $input)->assertOk()->assertJsonPath('terms.amount', '50.00')->assertJsonPath('terms.direction', 'in')->json();
        self::assertSame(Json::computeDigest(Arr::only($first, ['action', 'terms'])), $first['review_digest']);
        $this->work('prepare', $input)->assertExactJson($first);
        $this->work('prepare', ['text' => 'changed'] + $input)->assertStatus(409);
        $this->api('confirm', $this->confirm($first))->assertForbidden();
        $this->work('confirm', $this->confirm($first))->assertStatus(409);
        $retired = $this->workApproval($first);
        $this->work('status', $this->lookup($retired))->assertOk()->assertJsonPath('state', 'known_absent');
        $edit = $this->parentOf($first) + ['text' => str_replace('50', '40', $input['text'])];
        $card = $this->work('revise', $edit)->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('terms.unallocated', '40.00')->json();
        $this->work('revise', $edit)->assertExactJson($card);
        $this->work('status', $this->lookup($retired))->assertOk()->assertJsonPath('state', 'cancelled')
            ->assertJsonMissingPath('action_ref')->assertJsonMissingPath('review_ref');
        $this->work('status', ['payload_digest' => 'sha256:'.str_repeat('e', 64)] + $this->lookup($retired))
            ->assertOk()->assertJsonPath('state', 'unknown');
        $this->work('confirm', $this->workApproval($first))->assertStatus(409);
        $approval = $this->workApproval($card);
        $this->work('status', $this->lookup($approval))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->work('confirm', ['action_ref' => str_repeat('z', 43)] + $approval)->assertStatus(409);
        $this->assertDatabaseCount('customer_payments', 0);
        $receipt = $this->work('confirm', $approval)->assertOk()->assertJsonPath('state', 'committed')
            ->assertJsonPath('action', 'customer.receipt')->assertJsonPath('terms.amount', '40.00')->json();
        $this->work('confirm', $approval)->assertExactJson($receipt);
        $this->work('confirm', $this->workApproval($card))->assertStatus(409);
        config(['assistant_platform.workflows_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->work('status', $this->lookup($approval))->assertExactJson($receipt);
        $this->work('cancel', $this->parentOf($first))->assertStatus(409)->assertJsonMissingPath('document');
        $this->work('cancel', $this->parentOf($card))->assertExactJson($receipt);
        $this->assertDatabaseHas('customer_payments', ['public_id' => $receipt['document']['id'], 'payment_number' => $receipt['document']['number'], 'amount' => '40.00']);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    public function test_returning_to_the_same_company_cannot_revive_an_approval_or_a_stale_tab(): void
    {
        config(['assistant_platform.workflows_enabled' => true, 'assistant_platform.profiles_enabled' => true]);
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'المحل الآخر', 'name_en' => 'Other shop', 'base_currency_code' => 'ILS',
        ]);
        $approval = $this->workApproval($this->work('prepare', ['request_key' => (string) Str::uuid(),
            'text' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated'])->assertOk()->json());
        $sale = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $context = app(CompanyContext::class);
        $context->switchCompany($this->owner, $other);
        $context->switchCompany($this->owner, $this->company);
        session()->save();
        $this->profile('forget')->assertForbidden();
        $this->selection = (string) session('assistant_company_generation');
        self::assertNotEmpty($this->selection);
        $this->work('confirm', $approval)->assertStatus(409);
        $this->api('confirm', $sale)->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_automatic_company_fallback_also_invalidates_previously_bound_reviews(): void
    {
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'المحل الآخر', 'name_en' => 'Other shop', 'base_currency_code' => 'ILS',
        ]);
        $sale = $this->confirm($this->api('turn', $this->turn())->assertOk()->json());
        $member = DB::table('company_user')->where('user_id', $this->owner->id);
        foreach ([[$this->company, $other], [$other, $this->company]] as [$removed, $remaining]) {
            $previous = session('assistant_company_generation');
            (clone $member)->where('company_id', $removed->id)->update(['status' => 'inactive']);
            (clone $member)->where('company_id', $remaining->id)->update(['status' => 'active']);
            self::assertSame($remaining->id, $context->resolveForUser($this->owner)?->id);
            self::assertNotSame($previous, session('assistant_company_generation'));
        }
        session()->save();
        $this->api('confirm', $sale)->assertForbidden();
        $this->selection = session('assistant_company_generation');
        $this->api('confirm', $sale)->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_recovering_a_transfer_or_allocation_requires_every_referenced_view_grant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        AssistantPlatformFixture::cashWorkflows($this->company, $this->owner);
        foreach ([
            'money.bank.view' => 'Internal transfer 20 ILS from "Cash - ILS" to "Main Bank" today',
            'sales.invoice.view' => 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today invoice "INV-1032"',
        ] as $grant => $text) {
            $approval = $this->workApproval($this->work('prepare', ['request_key' => (string) Str::uuid(), 'text' => $text])->assertOk()->json());
            $this->work('status', $this->lookup($approval))->assertOk()->assertJsonPath('state', 'known_absent');
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $this->owner->roles()->firstOrFail()->revokePermissionTo($grant);
            $this->work('status', $this->lookup($approval))->assertForbidden()->assertJsonMissingPath('review_ref');
        }
    }

    public function test_arabic_cash_expense_is_distinct_from_a_supplier_payment(): void
    {
        config(['assistant_platform.workflows_enabled' => true]);
        $this->work('prepare', ['request_key' => (string) Str::uuid(),
            'text' => 'دفعت مصروف نقدي ٣٠٫٢٥ شيكل لفئة "Electricity" من "Cash - ILS" اليوم'])
            ->assertOk()->assertJsonPath('action', 'expense.cash')->assertJsonPath('terms.amount', '30.25');
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('vendor_payments', 0);
    }

    public function test_expense_has_a_scoped_stale_check_and_a_cancellable_review(): void
    {
        config(['assistant_platform.workflows_enabled' => true]);
        $input = ['request_key' => (string) Str::uuid(), 'text' => 'Record cash expense 30.25 ILS for "Electricity" from "Cash - ILS" today'];
        $review = $this->work('prepare', $input)->assertOk()->assertJsonPath('action', 'expense.cash')->json();
        $this->work('cancel', $this->parentOf($review))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->work('confirm', $this->workApproval($review))->assertStatus(409);
        $this->assertDatabaseCount('expenses', 0);
        $review = $this->work('prepare', ['request_key' => (string) Str::uuid()] + $input)->assertOk()->json();
        $confirm = $this->workApproval($review);
        DB::table('assistant_platform')->update(['held' => 1000]);
        $this->work('confirm', $confirm)->assertStatus(503);
        $this->assertDatabaseCount('expenses', 0);
        DB::table('assistant_platform')->update(['held' => 0]);
        $receipt = $this->work('confirm', $confirm)->assertOk()->assertJsonPath('terms.amount', '30.25')->json();
        $this->work('status', $this->lookup($confirm))->assertExactJson($receipt);
        $this->assertDatabaseHas('expenses', ['public_id' => $receipt['document']['id'], 'amount' => '30.25']);
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_all_four_cash_actions_commit_once_or_roll_back_together_with_their_outcome(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        AssistantPlatformFixture::cashWorkflows($this->company, $this->owner);
        $fault = false;
        DB::listen(static function ($query) use (&$fault): void {
            if ($fault && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $fault = false;
                throw new \RuntimeException('Synthetic post-outcome failure');
            }
        });
        foreach ([
            'customer.receipt' => ['Receive 50.00 ILS cash from customer "Al Nada Books" into "Cash - ILS" today invoice "INV-1032"', 'customer_payments', '50.00'],
            'vendor.payment' => ['دفعت ٢٥ شيكل نقدا للمورد "الورق" من "الصندوق - ILS" اليوم على الحساب', 'vendor_payments', '25.00'],
            'expense.cash' => ['Record cash expense 30.25 ILS for "Electricity" from "Cash - ILS" today', 'expenses', '30.25'],
            'account.transfer' => ['سجّل تحويل داخلي ٢٠ شيكل من "الصندوق - ILS" إلى "البنك الرئيسي" اليوم', 'money_transfers', '20.00'],
        ] as $action => [$text,$table,$amount]) {
            $review = $this->work('prepare', ['request_key' => (string) Str::uuid(), 'text' => $text])->assertOk()
                ->assertJsonPath('action', $action)->assertJsonPath('terms.amount', $amount)->json();
            if ($action === 'customer.receipt') {
                self::assertSame('144.00', $review['terms']['allocations'][0]['outstanding']);
                self::assertSame('0.00', $review['terms']['unallocated']);
            }
            $input = $this->workApproval($review);
            $fault = true;
            $this->work('confirm', $input)->assertStatus(500);
            self::assertFalse($fault, 'The canonical writer and outcome insert must both have run before failure.');
            $this->assertDatabaseCount($table, 0);
            $this->assertDatabaseMissing('assistant_delivery_intents', ['operation_ref' => $review['operation_ref']]);
            $this->work('status', $this->lookup($input))->assertOk()->assertJsonPath('state', 'known_absent');
            $result = $this->work('confirm', $input)->assertOk()->assertJsonPath('state', 'committed')
                ->assertHeader('X-Assistant-Shop-Date', now($this->company->timezone)->toDateString())
                ->assertHeader('X-Assistant-Document-Status', 'posted')->json();
            $this->work('confirm', $input)->assertExactJson($result);
            $this->work('status', $this->lookup($input))->assertExactJson($result);
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['public_id' => $result['document']['id'], 'idempotency_key' => 'assistant-work:'.$input['request_key']]);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            [$reverse, $model] = match ($action) {
                'customer.receipt' => [ReverseCustomerPaymentAction::class, CustomerPayment::class],
                'vendor.payment' => [ReverseVendorPaymentAction::class, VendorPayment::class],
                'expense.cash' => [ReverseExpenseAction::class, Expense::class],
                'account.transfer' => [ReverseMoneyTransferAction::class, MoneyTransfer::class],
            };
            app($reverse)->execute($model::where('public_id', $result['document']['id'])->firstOrFail(), $this->owner, reason: 'Synthetic correction');
            $this->work('status', $this->lookup($input))->assertExactJson($result)->assertHeader('X-Assistant-Document-Status', 'reversed');
            $this->work('confirm', $input)->assertExactJson($result)->assertHeader('X-Assistant-Document-Status', 'reversed');
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertDatabaseCount('assistant_delivery_intents', 4);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('vendor_payment_allocations', 0);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
    }
}
