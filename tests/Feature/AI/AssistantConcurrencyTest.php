<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Platform\AssistantBudget;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class AssistantConcurrencyTest extends TestCase
{
    use AssistantSaleFixture;
    use EnforcesDisposableDatabaseOwnership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterIsolatedDisposableSchema();
    }

    protected function tearDown(): void
    {
        try {
            $this->exitAndVerifyIsolatedDisposableSchema();
        } finally {
            parent::tearDown();
        }
    }

    public function test_three_channels_contend_for_the_last_unit_and_late_usage_settles_once(): void
    {
        $this->salesFixtures();
        AssistantPlatformFixture::enable($this->company, global: 1, limit: 1);
        AssistantPlatformFixture::providers();
        $jobs = [];
        foreach (['web', 'messaging', 'native'] as $channel) {
            $jobs[$channel] = ['channel' => $channel, 'company' => $this->company->id, 'actor' => $this->owner->id,
                'profiles' => config('assistant_platform.profiles')];
        }
        $results = $this->race('assistant_platform', 1, $jobs);
        self::assertEqualsCanonicalizing(['HELD', 'STOPPED', 'STOPPED'], array_values($results));
        $winner = array_search('HELD', $results, true);
        $attempt = 'attempt-'.$winner;
        $this->assertDatabaseHas('assistant_charge_attempts', ['channel' => $winner, 'attempt' => hash('sha256', $attempt),
            'company_id' => $this->company->id, 'actor_id' => $this->owner->id, 'reserved' => 1, 'state' => 'held', 'charged' => null]);
        $this->assertCounters(1, 0);

        $budget = app(AssistantBudget::class);
        self::assertSame('UNCERTAIN', $budget->uncertain($this->company, $attempt));
        self::assertSame('NO_PROOF', $budget->release($this->company, $attempt));
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'uncertain', 'charged' => null]);
        $this->assertCounters(1, 0);

        DB::table('assistant_platform')->where('id', 1)->update(['enabled' => false]);
        self::assertSame('SETTLED', $budget->settle($this->company, $attempt, 1));
        self::assertSame('DUPLICATE', $budget->settle($this->company, $attempt, 1));
        $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'succeeded', 'charged' => 1]);
        $this->assertCounters(0, 1);
    }

    private function assertCounters(int $held, int $settled): void
    {
        $this->assertDatabaseCount('assistant_charge_attempts', 1);
        $this->assertDatabaseHas('assistant_platform', ['id' => 1] + compact('held', 'settled'));
        $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $this->company->id] + compact('held', 'settled'));
    }

    public function test_concurrent_identical_web_approvals_post_one_partial_cash_sale(): void
    {
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.workflows_enabled' => true, 'session.driver' => 'database', 'session.connection' => null]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
        $session = Str::random(40);
        $csrf = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $session, 'user_id' => $this->owner->id, 'last_activity' => now()->timestamp,
            'payload' => base64_encode(serialize([
                auth()->guard('web')->getName() => $this->owner->id, 'password_hash_web' => $this->owner->getAuthPassword(),
                '_token' => $csrf, 'active_company_id' => $this->company->id, 'phase11_session_started_at' => now()->timestamp,
            ])),
        ]);
        $workspace = WorkspaceContext::proof($session, $this->owner->public_id, $this->company->public_id, '');
        $headers = ['Origin' => 'https://localhost', 'X-CSRF-TOKEN' => $csrf, 'X-Assistant-Workspace' => $workspace];
        $this->withCredentials()->withCookie(config('session.cookie'), $session);
        $review = $this->postJson('https://localhost/api/assistant/v1/turn', [
            'protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_AR],
        ], $headers)->assertOk()->assertJsonPath('terms.total', '172.00')->json();
        $confirm = ['protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'action_ref', 'review_digest']);
        $confirm['payload_digest'] = Json::computeDigest($confirm);
        $job = compact('confirm', 'csrf', 'workspace') + ['cookies' => $this->prepareCookiesForRequest()];
        $batches = DB::table('posting_batches')->count();
        $movements = DB::table('stock_movements')->count();
        $results = $this->race('companies', $this->company->id, [$job, $job]);

        auth()->forgetGuards();
        $status = $this->postJson('https://localhost/api/assistant/v1/status', [
            'protocol_version' => 1, 'lookup_id' => (string) Str::uuid(),
        ] + Arr::only($confirm, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']), $headers)
            ->assertOk()->assertJsonPath('state', 'committed')->assertJsonPath('cash_received', '100.00')
            ->assertJsonPath('total', '172.00')->assertJsonPath('due', '72.00')->assertJsonPath('invoice_number', 'INV-1033');
        $expected = '200:'.hash('sha256', $status->getContent());
        self::assertSame([$expected, $expected], $results);

        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('assistant_operations', 1);
        $this->assertDatabaseCount('assistant_operation_requests', 2);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $confirm['operation_ref'], 'channel' => 'web']);
        $this->assertDatabaseHas('document_sequences', ['document_type' => 'sales_invoice', 'year' => 0, 'next_number' => 1034]);
        $this->assertDatabaseHas('document_sequences', ['document_type' => 'customer_payment', 'next_number' => 2]);
        $this->assertDatabaseCount('posting_batches', $batches + 2);
        $this->assertDatabaseCount('stock_movements', $movements + 3);
        $invoice = DB::table('sales_invoices')->where('public_id', $status->json('invoice_id'))->sole();
        $this->assertDatabaseCount('command_receipts', 3);
        self::assertEqualsCanonicalizing(['sales_invoice.create', 'sales_invoice.execute', 'sales_invoice.immediate_settlement'],
            DB::table('command_receipts')->where('sales_invoice_id', $invoice->id)->where('user_id', $this->owner->id)
                ->pluck('action')->all());
        $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $invoice->id,
            'customer_payment_id' => DB::table('customer_payments')->where('public_id', $status->json('payment_id'))->sole()->id,
            'allocated_amount' => '100.00']);
        foreach (['-4', '-3', '-2'] as $index => $quantity) {
            $this->assertDatabaseHas('stock_movements', ['source_type' => 'sales_invoice', 'source_id' => $invoice->id,
                'product_id' => $this->products[$index]->id, 'quantity_delta_base' => $quantity]);
        }
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
    }

    /**
     * Hold the first common row until every independent connection reaches its locking query.
     *
     * @param  array<array-key,array<string,mixed>>  $jobs
     * @return array<array-key,string>
     */
    private function race(string $table, int $id, array $jobs): array
    {
        $environment = array_replace($this->requireIsolatedDisposableSchema()->environment(), [
            'APP_KEY' => config('app.key'), 'SESSION_DRIVER' => 'database', 'LOG_CHANNEL' => 'null',
        ]);
        $workers = [];
        try {
            DB::beginTransaction();
            DB::table($table)->where('id', $id)->lockForUpdate()->sole();
            foreach ($jobs as $key => $job) {
                $workers[$key] = new Process([PHP_BINARY, base_path('tests/Support/assistant-race-worker.php')],
                    base_path(), $environment, json_encode($job, JSON_THROW_ON_ERROR), 45);
                $workers[$key]->start();
            }
            StrictBarrier::await(
                static fn () => array_all($workers, static fn (Process $worker) => str_contains($worker->getOutput(), "\n")),
                static fn () => array_all($workers, static fn (Process $worker) => $worker->isRunning()),
                20000,
            );
            $connections = [];
            foreach ($workers as $worker) {
                self::assertTrue($worker->isRunning());
                self::assertTrue(ctype_digit(trim($worker->getOutput())));
                $connections[] = trim($worker->getOutput());
            }
            self::assertCount(count($jobs), array_unique($connections));
            DB::commit();

            $results = [];
            foreach ($workers as $key => $worker) {
                self::assertSame(0, $worker->wait(), 'Assistant contention worker failed.');
                $results[$key] = explode("\n", $worker->getOutput(), 2)[1];
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
            }
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
}
