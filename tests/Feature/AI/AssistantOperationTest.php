<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantOperationTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private string $sessionId;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config(['session.driver' => 'database', 'session.connection' => null]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
        $this->sessionId = Str::random(40);
        $this->token = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $this->sessionId, 'user_id' => $this->owner->id, 'last_activity' => now()->timestamp,
            'payload' => base64_encode(serialize([
                auth()->guard('web')->getName() => $this->owner->id, 'password_hash_web' => $this->owner->getAuthPassword(),
                '_token' => $this->token, 'active_company_id' => $this->company->id, 'phase11_session_started_at' => now()->timestamp,
            ])),
        ]);
    }

    /** @param array<string,mixed> $input
     * @param  array<string,string>  $headers
     */
    private function api(string $action, array $input, array $headers = []): TestResponse
    {
        auth()->forgetGuards();

        return $this->withCredentials()->withCookie(config('session.cookie'), $this->sessionId)
            ->json('POST', 'https://localhost/api/assistant/v1/'.$action, $input + ['protocol_version' => 1],
                $headers + ['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => $this->token])
            ->assertHeader('X-Assistant-Time')->assertHeader('X-Assistant-Started-At');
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
        app(\App\Support\Tenancy\CompanyContext::class)->setCompany($this->company, $this->owner);
        $stock = app(\App\Services\Inventory\InventoryReconciliationService::class)->auditCompany($this->company);
        self::assertSame([], $stock->discrepancies);
        self::assertTrue($stock->isHealthy);
    }

    public function test_untrusted_requests_and_missing_membership_cannot_resolve_cards(): void
    {
        $turn = $this->turn();
        $this->api('turn', $turn, ['Origin' => 'https://example.invalid'])->assertForbidden();
        $this->api('turn', $turn, ['Authorization' => 'Bearer mixed'])->assertUnauthorized();
        $this->api('turn', $turn + ['company_id' => 1])->assertStatus(400);
        $this->api('turn', $turn, ['X-CSRF-TOKEN' => 'bad'])->assertForbidden();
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
        $this->api('cancel', $this->parentOf($refreshed))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->api('confirm', $this->confirm($refreshed))->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
    }
}
