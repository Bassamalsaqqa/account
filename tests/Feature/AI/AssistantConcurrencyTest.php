<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Platform\AssistantBudget;
use App\Application\Reporting\Queries\CustomerBalancesReportQuery;
use App\Application\Reporting\Queries\MoneyBalanceReportQuery;
use App\Models\SalesInvoice;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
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
        $this->freezeTime();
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
        $lookup = function () use ($confirm, $headers) {
            auth()->forgetGuards();

            return $this->postJson('https://localhost/api/assistant/v1/status', [
                'protocol_version' => 1, 'lookup_id' => (string) Str::uuid(),
            ] + Arr::only($confirm, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']), $headers)->assertOk();
        };
        $before = $this->saleSnapshot();
        $interrupted = false;
        DB::listen(static function ($query) use (&$interrupted): void {
            if (! $interrupted && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $interrupted = true;
                throw new \RuntimeException('Synthetic interruption after delivery intent');
            }
        });
        auth()->forgetGuards();
        $this->postJson('https://localhost/api/assistant/v1/confirm', $confirm, $headers)->assertStatus(500);
        self::assertTrue($interrupted);
        $lookup()->assertJsonPath('state', 'known_absent');
        self::assertSame($before, $this->saleSnapshot());

        $job = compact('confirm', 'csrf', 'workspace') + ['cookies' => $this->prepareCookiesForRequest()];
        $batches = DB::table('posting_batches')->count();
        $movements = DB::table('stock_movements')->count();
        $results = $this->race('companies', $this->company->id, [$job, $job]);

        $status = $lookup()->assertJsonPath('state', 'committed')->assertJsonPath('cash_received', '100.00')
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
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $invoice = SalesInvoice::where('public_id', $status->json('invoice_id'))->sole();
        $payment = DB::table('customer_payments')->where('public_id', $status->json('payment_id'))->sole();
        self::assertSame($this->customer->id, $invoice->customer_id);
        self::assertSame($this->cash->id, $payment->money_account_id);
        self::assertTrue($invoice->calculateOutstanding()->isEqualTo('72'));
        $cash = app(MoneyBalanceReportQuery::class)->execute($this->company, ['money_account_id' => $this->cash->id], $this->owner);
        self::assertCount(1, $cash->rows);
        self::assertSame('ILS', $cash->rows[0]['currency_code']);
        self::assertTrue(BigDecimal::of($cash->rows[0]['balance_currency'])->isEqualTo('100'));
        $dues = app(CustomerBalancesReportQuery::class)->execute($this->company, ['customer_id' => $this->customer->id], $this->owner);
        self::assertCount(1, $dues->rows);
        self::assertSame('ILS', $dues->rows[0]['currency_code']);
        // The earlier six reams at 24 remain due alongside the new sale's 72.
        self::assertTrue(BigDecimal::of($dues->rows[0]['outstanding_balance'])->isEqualTo('216'));
        $this->assertDatabaseCount('command_receipts', 3);
        self::assertEqualsCanonicalizing(['sales_invoice.create', 'sales_invoice.execute', 'sales_invoice.immediate_settlement'],
            DB::table('command_receipts')->where('sales_invoice_id', $invoice->id)->where('user_id', $this->owner->id)
                ->pluck('action')->all());
        $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $invoice->id,
            'customer_payment_id' => $payment->id, 'allocated_amount' => '100.00']);
        $cost = BigDecimal::zero();
        self::assertCount(3, $invoice->lines);
        foreach ([['4', '25'], ['3', '12'], ['2', '18']] as $index => [$quantity, $price]) {
            $product = $this->products[$index];
            $line = $invoice->lines->sole('product_id', $product->id);
            self::assertTrue(BigDecimal::of($line->quantity)->isEqualTo($quantity));
            self::assertTrue(BigDecimal::of($line->unit_price)->isEqualTo($price));
            $lineCost = BigDecimal::of($quantity)->multipliedBy('4');
            $cost = $cost->plus($lineCost);
            $this->assertDatabaseHas('stock_movements', ['source_type' => 'sales_invoice', 'source_id' => $invoice->id,
                'warehouse_id' => $this->warehouse->id, 'product_id' => $product->id,
                'quantity_delta_base' => '-'.$quantity, 'value_delta_base' => (string) $lineCost->negated()]);
        }
        $accounts = DB::table('ledger_accounts')->where('company_id', $this->company->id)
            ->whereNotNull('system_key')->pluck('id', 'system_key');
        $this->assertJournal($invoice->posting_batch_id, [
            $accounts['accounts_receivable'] => ['172', '0'], $accounts['sales_revenue'] => ['0', '172'],
            $accounts['cogs'] => [(string) $cost, '0'], $accounts['inventory'] => ['0', (string) $cost],
        ]);
        $this->assertJournal($payment->posting_batch_id, [
            $this->cash->ledger_account_id => ['100', '0'], $accounts['accounts_receivable'] => ['0', '100'],
        ]);
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
    }

    /** @return array<string,string> */
    private function saleSnapshot(): array
    {
        $snapshot = [];
        foreach (['document_sequences', 'sales_invoices', 'sales_invoice_lines', 'customer_payments',
            'customer_payment_allocations', 'command_receipts', 'posting_batches', 'posting_lines', 'stock_movements',
            'inventory_operations', 'inventory_balances', 'inventory_cost_states', 'assistant_operations',
            'assistant_operation_requests', 'assistant_delivery_intents'] as $table) {
            $key = in_array($table, ['assistant_operations', 'assistant_delivery_intents'], true) ? 'operation_ref' : 'id';
            $snapshot[$table] = hash('sha256', serialize(DB::table($table)->orderBy($key)->get()->all()));
        }

        return $snapshot;
    }

    /** @param array<int,array{string,string}> $expected */
    private function assertJournal(int $batch, array $expected): void
    {
        $lines = DB::table('posting_lines')->where('company_id', $this->company->id)->where('posting_batch_id', $batch)->get();
        self::assertCount(count($expected), $lines);
        foreach ($expected as $account => [$debit, $credit]) {
            $line = $lines->sole('ledger_account_id', $account);
            self::assertTrue(BigDecimal::of($line->debit_base)->isEqualTo($debit));
            self::assertTrue(BigDecimal::of($line->credit_base)->isEqualTo($credit));
        }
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
                $job['test_timestamp'] = now()->timestamp;
                $workers[$key] = new Process([PHP_BINARY, base_path('tests/Support/assistant-race-worker.php')],
                    base_path(), $environment, json_encode($job, JSON_THROW_ON_ERROR), 45);
                $workers[$key]->start();
            }
            $database = $this->requireIsolatedDisposableSchema()->schemaName();
            $alive = static fn () => array_all($workers, static fn (Process $worker) => $worker->isRunning());
            StrictBarrier::await(static function () use ($workers, $database, $table): bool {
                $pending = [];
                foreach ($workers as $worker) {
                    $output = $worker->getOutput();
                    if (! str_ends_with($output, "\n") || ! ctype_digit(trim($output))) {
                        return false;
                    }
                    $pending[trim($output)] = true;
                }
                self::assertCount(count($workers), $pending);
                // All IDs must be executing SELECT ... FOR UPDATE in the same server snapshot.
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    if (isset($pending[$row->Id]) && $row->db === $database
                        && in_array($row->Command, ['Query', 'Execute'], true) && $row->Time >= 1
                        && (new StrictBarrier)->observe((string) $row->Info, $table)) {
                        unset($pending[$row->Id]);
                    }
                }

                return $pending === [];
            }, $alive, 20000);
            self::assertTrue($alive());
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
