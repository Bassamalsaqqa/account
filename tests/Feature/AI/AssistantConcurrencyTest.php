<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Platform\AssistantBudget;
use App\Application\AI\Records\RecordWorkflows;
use App\Application\Reporting\Queries\CustomerBalancesReportQuery;
use App\Application\Reporting\Queries\MoneyBalanceReportQuery;
use App\Models\Employee;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\Vendor;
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
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantWebFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class AssistantConcurrencyTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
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

    public function test_cash_approval_racing_credit_handoff_has_one_winner(): void
    {
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
        $review = $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_AR]])->assertOk()->json();
        $parent = ['protocol_version' => 1] + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest']);
        $confirm = $parent + ['request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid(), 'action_ref' => $review['action_ref']];
        $confirm['payload_digest'] = Json::computeDigest($confirm);
        $job = ['csrf' => $this->token, 'cookies' => $this->prepareCookiesForRequest(),
            'workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, '')];
        $before = $this->draftEffectsSnapshot();
        $results = $this->race('companies', $this->company->id, [
            'cash' => $job + compact('confirm'),
            'credit' => $job + ['handoff' => true, 'confirm' => $parent + ['request_key' => (string) Str::uuid()]],
        ]);
        self::assertStringStartsWith('200:', $results['credit']);
        if (str_starts_with($results['cash'], '200:')) {
            self::assertSame($results['cash'], $results['credit']);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('sales_invoices', 2);
            $this->assertDatabaseMissing('assistant_operations', ['action_family' => 'sale.draft']);
        } else {
            self::assertStringStartsWith('409:', $results['cash']);
            $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $review['operation_ref'], 'state' => 'cancelled']);
            $this->assertDatabaseHas('assistant_operations', ['action_family' => 'sale.draft', 'state' => 'awaiting_confirmation']);
            $this->assertDatabaseCount('sales_invoices', 1);
            self::assertSame($before, $this->draftEffectsSnapshot());
        }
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

    public function test_approval_of_a_credit_invoice_and_an_edit_cannot_both_consume_the_same_draft(): void
    {
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
        $draft = $this->draft();
        $posting = $this->posting($draft)->assertOk()->json();
        $proposed = $posting['terms']['invoice']['form'];
        $proposed['lines'][0]['quantity'] = '3';
        $edit = $this->review('drafts', 'sale.edit', ['source' => $draft['operation_ref'], 'proposed' => $proposed])->assertOk()->json();
        $job = ['csrf' => $this->token, 'cookies' => $this->prepareCookiesForRequest(),
            'workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, '')];
        $issue = $this->event($posting);
        $revise = $this->event($edit, 'drafts');
        $batches = DB::table('posting_batches')->count();
        $movements = DB::table('stock_movements')->count();
        $results = $this->race('companies', $this->company->id,
            ['issue' => $job + ['confirm' => $issue], 'edit' => $job + ['confirm' => $revise]]);
        $codes = array_map(static fn (string $result): string => explode(':', $result)[0], $results);
        self::assertEqualsCanonicalizing(['200', '409'], array_values($codes));
        $posted = $codes['issue'] === '200';
        $invoice = DB::table('sales_invoices')->where('public_id', $draft['record']['id'])->sole();
        self::assertSame($posted ? 'posted' : 'draft', $invoice->status);
        self::assertSame($posted, $invoice->invoice_number !== null);
        self::assertSame($posted ? '50.000000' : '75.000000', $invoice->grand_total_currency);
        $this->assertDatabaseCount('stock_movements', $movements + (int) $posted);
        $this->assertDatabaseCount('posting_batches', $batches + (int) $posted);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => ($posted ? $issue : $revise)['operation_ref'],
            'state' => 'committed', 'draft_source_ref' => $draft['operation_ref']]);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => ($posted ? $revise : $issue)['request_key']]);
        if ($posted) {
            $result = $this->lookup($issue)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
            self::assertSame('200:'.hash('sha256', $result->getContent()).':posted', $results['issue']);
        } else {
            $this->lookup($issue)->assertOk()->assertJsonPath('state', 'known_absent');
        }
    }

    #[TestWith(['replay'])]
    #[TestWith(['edit'])]
    public function test_unpaid_purchase_receiving_races_a_replay_or_edit_of_the_same_draft(string $contender): void
    {
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.purchases_enabled' => true,
            'assistant_platform.amendments_enabled' => true, 'assistant_platform.receiving_enabled' => true]);
        Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper', 'name_ar' => 'Paper',
            'status' => 'active', 'created_by' => $this->owner->id]);
        $form = ['vendor' => 'Paper', 'vendor_invoice_number' => '00023', 'warehouse' => null,
            'document_locale' => 'en', 'due_date' => null, 'lines' => [
                ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null],
            ]];
        $create = $this->review('purchases', 'purchase.draft', $form)->assertOk()->json();
        $draft = $this->api('purchases/confirm', $this->event($create, 'purchases'))->assertOk()->json();
        $source = ['source' => $draft['operation_ref']];
        $review = $this->review('receiving', 'purchase.receive_unpaid', $source + ['received_in_full' => true])
            ->assertOk()->assertJsonPath('terms.settlement', 'unpaid')->assertJsonPath('terms.amount_due', '2.04')->json();
        $receive = $this->event($review, 'receiving');
        $other = $receive;
        if ($contender === 'edit') {
            $form['lines'][0]['quantity'] = '3';
            $edit = $this->review('amendments', 'purchase.edit', $source + ['proposed' => $form])->assertOk()->json();
            $other = $this->event($edit, 'amendments');
        }

        $job = ['csrf' => $this->token, 'cookies' => $this->prepareCookiesForRequest(),
            'workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, '')];
        $before = $this->draftEffectsSnapshot();
        $movements = DB::table('stock_movements')->count();
        $batches = DB::table('posting_batches')->count();
        $results = $this->race('companies', $this->company->id,
            ['receive' => $job + ['confirm' => $receive], $contender => $job + ['confirm' => $other]]);
        $posted = str_starts_with($results['receive'], '200:');
        if ($contender === 'replay') {
            self::assertTrue($posted);
            self::assertSame($results['receive'], $results['replay']);
        } else {
            self::assertStringStartsWith('409:', $results[$posted ? 'edit' : 'receive']);
            $loser = $posted ? $other : $receive;
            $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $loser['request_key']]);
            $this->lookup($loser, $posted ? 'amendments' : 'receiving')->assertOk()->assertJsonPath('state', 'known_absent');
        }
        $winner = $posted ? $receive : $other;
        $status = $posted ? 'posted' : 'draft';
        $saved = $this->lookup($winner, $posted ? 'receiving' : 'amendments')->assertOk()
            ->assertHeader('X-Assistant-Record-Status', $status)->assertJsonPath('record.id', $draft['record']['id']);
        self::assertSame('200:'.hash('sha256', $saved->getContent()).':'.$status, $results[$posted ? 'receive' : 'edit']);
        $successor = DB::table('assistant_operations')->where('draft_source_ref', $draft['operation_ref'])->sole();
        self::assertSame($winner['operation_ref'], $successor->operation_ref);
        self::assertSame('committed', $successor->state);
        $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $winner['operation_ref'], 'channel' => 'web']);
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertDatabaseCount('vendor_payment_allocations', 0);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $purchase = Purchase::sole();
        self::assertSame($draft['record']['id'], $purchase->public_id);
        self::assertSame($status, $purchase->status);
        self::assertSame($saved->json('record.number'), $purchase->purchase_number);
        self::assertTrue(BigDecimal::of($purchase->grand_total_currency)->isEqualTo($posted ? '2.04' : '3.06'));
        $commands = DB::table('command_receipts')->where('action', 'purchasing.purchase.immediate_settlement');
        if (! $posted) {
            self::assertNull($purchase->purchase_number);
            self::assertNull($purchase->posting_batch_id);
            self::assertFalse($commands->exists());
            self::assertSame($before, $this->draftEffectsSnapshot());

            return;
        }

        self::assertNotEmpty($purchase->purchase_number);
        self::assertNotNull($purchase->posting_batch_id);
        $this->assertDatabaseHas('document_sequences', ['company_id' => $this->company->id,
            'document_type' => 'purchase', 'year' => $purchase->purchase_date->year, 'next_number' => 2]);
        self::assertSame('assistant-record:'.$receive['request_key'], $commands->sole()->idempotency_key);
        self::assertTrue($purchase->calculateOutstanding()->isEqualTo('2.04'));
        $this->assertDatabaseCount('stock_movements', $movements + 1);
        $this->assertDatabaseCount('posting_batches', $batches + 1);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'purchase', 'source_id' => $purchase->id,
            'warehouse_id' => $this->warehouse->id, 'product_id' => $this->products[0]->id,
            'quantity_delta_base' => '2', 'value_delta_base' => '2.04']);
        $accounts = DB::table('ledger_accounts')->where('company_id', $this->company->id)
            ->whereNotNull('system_key')->pluck('id', 'system_key');
        $this->assertJournal($purchase->posting_batch_id, [
            $accounts['inventory'] => ['2.04', '0'], $accounts['accounts_payable'] => ['0', '2.04'],
        ]);
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
    }

    public function test_concurrent_identical_employee_advance_approvals_post_once(): void
    {
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.payroll_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $employee = Employee::create(['company_id' => $this->company->id, 'created_by' => $this->owner->id,
            'code' => 'E01', 'name' => 'Test Clerk', 'active' => true, 'salary_currency_code' => 'ILS']);
        $version = ['protocol_version' => 1, 'payroll_version' => 1];
        $review = $this->api('payroll/prepare', $version + ['action' => 'employee.advance',
            'request_key' => (string) Str::uuid(), 'form' => [
                'employee_code' => $employee->code, 'account' => $this->cash->name_ar, 'amount' => '20.01',
            ]])->assertOk()->json();
        $confirm = $version + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref'])
            + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
        $confirm['payload_digest'] = Json::computeDigest($confirm);
        $job = ['confirm' => $confirm, 'csrf' => $this->token, 'cookies' => $this->prepareCookiesForRequest(),
            'workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, '')];
        $batches = DB::table('posting_batches')->count();
        $results = $this->race('companies', $this->company->id, [$job, $job]);

        $proof = Arr::only($confirm, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
        $status = $this->api('payroll/status', $version + $proof + ['lookup_id' => (string) Str::uuid()])
            ->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertJsonPath('state', 'saved')
            ->assertJsonPath('action', 'employee.advance');
        $expected = '200:'.hash('sha256', $status->getContent()).':posted';
        self::assertSame([$expected, $expected], $results);
        $this->assertDatabaseCount('assistant_operations', 1);
        $this->assertDatabaseHas('assistant_operations', $proof + ['company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'action_family' => 'employee.advance', 'state' => 'committed', 'sealed_review' => null]);
        $this->assertDatabaseCount('assistant_operation_requests', 2);
        $this->assertDatabaseHas('assistant_operation_requests', ['company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'request_key' => $confirm['request_key'], 'operation_ref' => $confirm['operation_ref']]);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $confirm['operation_ref'], 'channel' => 'web']);

        $advance = DB::table('employee_advances')->sole();
        self::assertSame($advance->public_id, $status->json('record.id'));
        self::assertSame($advance->advance_number, $status->json('record.number'));
        $this->assertDatabaseHas('employee_advances', ['company_id' => $this->company->id, 'employee_id' => $employee->id,
            'posted_by' => $this->owner->id, 'status' => 'posted', 'idempotency_key' => 'assistant-record:'.$confirm['request_key'],
            'money_account_id' => $this->cash->id, 'amount' => '20.010000']);
        $this->assertDatabaseCount('posting_batches', $batches + 1);
        $this->assertDatabaseHas('posting_batches', ['id' => $advance->posting_batch_id,
            'company_id' => $this->company->id, 'source_type' => 'employee_advance', 'source_id' => $advance->id]);
        $ledger = DB::table('ledger_accounts')->where('company_id', $this->company->id)->where('system_key', 'employee_advances')->sole();
        $this->assertJournal($advance->posting_batch_id, [
            $ledger->id => ['20.01', '0'], $this->cash->ledger_account_id => ['0', '20.01'],
        ]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $cash = app(MoneyBalanceReportQuery::class)->execute($this->company, ['money_account_id' => $this->cash->id], $this->owner);
        self::assertCount(1, $cash->rows);
        self::assertTrue(BigDecimal::of($cash->rows[0]['balance_currency'])->isEqualTo('-20.01'));
    }

    public function test_identical_stock_correction_approvals_return_one_posted_movement_and_journal(): void
    {
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
            'assistant_platform.corrections_enabled' => true]);
        $version = ['protocol_version' => 1, 'correction_version' => 1];
        $review = $this->api('corrections/prepare', $version + ['action' => 'stock.damage',
            'request_key' => (string) Str::uuid(), 'form' => [
                'product' => 'ST-302', 'warehouse' => $this->warehouse->code, 'expiry_date' => null,
                'unit_code' => 'test-notebook', 'quantity' => '2', 'lot_number' => null,
                'reason' => 'Damaged carton', 'unit_cost_base' => null,
            ]])->assertOk()->json();
        $confirm = $version + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref'])
            + ['client_event_id' => (string) Str::uuid(), 'request_key' => (string) Str::uuid()];
        $confirm['payload_digest'] = Json::computeDigest($confirm);
        $job = ['confirm' => $confirm, 'csrf' => $this->token, 'cookies' => $this->prepareCookiesForRequest(),
            'workspace' => WorkspaceContext::proof($this->sessionId, $this->owner->public_id, $this->company->public_id, '')];
        $batches = DB::table('posting_batches')->count();
        $movements = DB::table('stock_movements')->count();
        $results = $this->race('companies', $this->company->id, [$job, $job]);
        $status = $this->api('corrections/status', $version + ['lookup_id' => (string) Str::uuid()]
            + Arr::only($confirm, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']))
            ->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertJsonPath('state', 'saved');
        $expected = '200:'.hash('sha256', $status->getContent()).':posted';
        self::assertSame([$expected, $expected], $results);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->assertDatabaseCount('stock_movements', $movements + 1);
        $this->assertDatabaseCount('posting_batches', $batches + 1);
        $movement = DB::table('stock_movements')->where('public_id', $status->json('record.id'))->sole();
        self::assertSame('-2.000000', $movement->quantity_delta_base);
        self::assertSame('-8.000000', $movement->value_delta_base);
        $batch = DB::table('posting_batches')->where('idempotency_key', 'assistant-record:'.$confirm['request_key'].':gl')->sole();
        self::assertSame($movement->id, $batch->source_id);
        self::assertSame(2, DB::table('posting_lines')->where('posting_batch_id', $batch->id)->count());
    }

    public function test_concurrent_draft_edit_approvals_commit_one_successor_and_mark_other_stale(): void
    {
        $this->assistantSaleFixture();
        AssistantPlatformFixture::enable($this->company);
        config([
            'assistant_platform.workflows_enabled' => true,
            'assistant_platform.records_enabled' => true,
            'assistant_platform.drafts_enabled' => true,
            'session.driver' => 'database',
            'session.connection' => null,
        ]);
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
        $today = now($this->company->timezone)->toDateString();

        $post = function (string $path, array $payload) use ($headers) {
            auth()->forgetGuards();

            return $this->postJson('https://localhost/api/assistant/v1/'.$path, $payload, $headers);
        };
        $confirmEvent = static function (string $versionField, array $review): array {
            $input = ['protocol_version' => 1, $versionField => 1,
                'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
                + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

            return $input + ['payload_digest' => Json::computeDigest($input)];
        };
        $lookup = static fn (string $profile, string $versionField, array $event) => $post($profile.'/status', [
            'protocol_version' => 1, $versionField => 1, 'lookup_id' => (string) Str::uuid(),
        ] + Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']));

        $form = [
            'customer' => 'Al Nada Books', 'document_locale' => 'en', 'warehouse' => null, 'due_date' => null,
            'lines' => [[
                'product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => null, 'tax_code' => null,
            ]],
        ];
        $draftReview = $post('records/prepare', [
            'protocol_version' => 1, 'record_version' => 1, 'action' => 'sale.draft',
            'request_key' => (string) Str::uuid(), 'form' => $form,
        ])->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)->assertJsonPath('kind', 'record_review')->json();
        $originalEvent = $confirmEvent('record_version', $draftReview);
        $created = $post('records/confirm', $originalEvent)
            ->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)->assertHeader('X-Assistant-Record-Status', 'draft')
            ->assertJsonPath('kind', 'record_result')->assertJsonPath('state', 'saved')->json();
        $record = $created['record'];
        self::assertNull($record['number']);
        $creationReceipt = DB::table('assistant_operations')->where('operation_ref', $created['operation_ref'])
            ->where('request_key', $originalEvent['request_key'])->value('sealed_receipt');
        self::assertNotNull($creationReceipt);
        $draftEffects = $this->draftEffectsSnapshot();
        $invoiceCount = DB::table('sales_invoices')->count();
        $commandReceiptCount = DB::table('command_receipts')->count();

        $opened = $post('drafts/open', [
            'protocol_version' => 1, 'draft_version' => 1, 'action' => 'sale.edit', 'source' => $created['operation_ref'],
        ])->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)
            ->assertJsonPath('kind', 'draft_source')->assertJsonPath('source.id', $record['id'])
            ->assertJsonPath('source.operation_ref', $created['operation_ref'])->assertJsonPath('terms.total', '50.00')->json();

        $edits = ['first' => ['3', '75.00'], 'second' => ['5', '125.00']];
        $confirms = [];
        $sourceDigest = hash('sha256', $created['operation_ref']);
        foreach ($edits as $key => [$quantity, $expectedTotal]) {
            $proposed = $opened['terms']['form'];
            $proposed['lines'][0]['quantity'] = $quantity;
            $review = $post('drafts/prepare', [
                'protocol_version' => 1, 'draft_version' => 1, 'action' => 'sale.edit',
                'request_key' => (string) Str::uuid(),
                'form' => ['source' => $opened['source']['operation_ref'], 'proposed' => $proposed],
            ])->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)
                ->assertJsonPath('kind', 'record_review')
                ->assertJsonPath('terms.before.total', '50.00')
                ->assertJsonPath('terms.after.total', $expectedTotal)
                ->json();
            $this->assertDatabaseHas('assistant_operations', [
                'operation_ref' => $review['operation_ref'], 'company_id' => $this->company->id,
                'actor_id' => $this->owner->id, 'action_family' => 'sale.edit',
                'state' => 'awaiting_confirmation', 'draft_source_ref' => null, 'draft_source_digest' => $sourceDigest,
            ]);
            $confirms[$key] = $confirmEvent('draft_version', $review);
        }
        self::assertNotSame($confirms['first']['operation_ref'], $confirms['second']['operation_ref']);
        self::assertNotSame($confirms['first']['request_key'], $confirms['second']['request_key']);
        self::assertNotSame($confirms['first']['client_event_id'], $confirms['second']['client_event_id']);
        self::assertSame('50.000000', DB::table('sales_invoices')->where('public_id', $record['id'])->sole()->grand_total_currency);

        $cookies = $this->prepareCookiesForRequest();
        $jobs = [];
        foreach ($confirms as $key => $confirm) {
            $jobs[$key] = compact('confirm', 'csrf', 'workspace', 'cookies');
        }
        $results = $this->race('companies', $this->company->id, $jobs);

        $statuses = array_map(static fn (string $result): string => explode(':', $result, 2)[0], $results);
        self::assertEqualsCanonicalizing(['200', '409'], array_values($statuses));
        $winnerKey = array_search('200', $statuses, true);
        $loserKey = array_search('409', $statuses, true);
        self::assertIsString($winnerKey);
        self::assertIsString($loserKey);
        self::assertNotSame($winnerKey, $loserKey);
        $winner = $confirms[$winnerKey];
        $loser = $confirms[$loserKey];
        [$winnerQuantity, $winnerTotal] = $edits[$winnerKey];

        $staleReplay = $post('drafts/confirm', $loser)
            ->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        self::assertFalse($staleReplay->headers->has('X-Assistant-Record-Status'));
        self::assertSame('409:'.hash('sha256', $staleReplay->getContent()).':', $results[$loserKey]);
        $lookup('drafts', 'draft_version', $loser)->assertOk()->assertJsonPath('state', 'known_absent');

        config(['assistant_platform.enabled' => false, 'assistant_platform.drafts_enabled' => false]);
        $recovered = $lookup('drafts', 'draft_version', $winner)
            ->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)->assertHeader('X-Assistant-Record-Status', 'draft')
            ->assertJsonPath('kind', 'record_result')->assertJsonPath('state', 'saved')
            ->assertJsonPath('draft_version', 1)->assertJsonPath('action', 'sale.edit')
            ->assertJsonPath('operation_ref', $winner['operation_ref'])
            ->assertJsonPath('request_key', $winner['request_key'])
            ->assertJsonPath('client_event_id', $winner['client_event_id'])
            ->assertJsonPath('record', $record)->assertJsonMissingPath('terms');
        self::assertSame('200:'.hash('sha256', $recovered->getContent()).':draft', $results[$winnerKey]);
        $post('drafts/confirm', $winner)->assertOk()
            ->assertHeader('X-Assistant-Record-Status', 'draft')->assertExactJson($recovered->json());
        $lookup('records', 'record_version', $originalEvent)->assertOk()
            ->assertHeader('X-Assistant-Shop-Date', $today)->assertHeader('X-Assistant-Record-Status', 'changed')
            ->assertExactJson($created);
        config(['assistant_platform.enabled' => true, 'assistant_platform.drafts_enabled' => true]);

        $post('drafts/open', [
            'protocol_version' => 1, 'draft_version' => 1, 'action' => 'sale.edit', 'source' => $created['operation_ref'],
        ])->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $post('drafts/open', [
            'protocol_version' => 1, 'draft_version' => 1, 'action' => 'sale.edit', 'source' => $winner['operation_ref'],
        ])->assertOk()->assertHeader('X-Assistant-Shop-Date', $today)
            ->assertJsonPath('source.operation_ref', $winner['operation_ref'])
            ->assertJsonPath('source.id', $record['id'])
            ->assertJsonPath('terms.total', $winnerTotal)
            ->assertJsonPath('terms.form.lines.0.quantity', $winnerQuantity);

        $this->assertDatabaseCount('sales_invoices', $invoiceCount);
        $this->assertDatabaseCount('assistant_operations', 3);
        $this->assertDatabaseCount('assistant_operation_requests', 5);
        $this->assertDatabaseCount('assistant_delivery_intents', 2);
        $this->assertDatabaseHas('assistant_operations', [
            'operation_ref' => $created['operation_ref'], 'company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'action_family' => 'sale.draft',
            'state' => 'committed', 'draft_source_ref' => null, 'draft_source_digest' => null,
        ]);
        $this->assertDatabaseHas('assistant_operations', [
            'operation_ref' => $winner['operation_ref'], 'company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'action_family' => 'sale.edit',
            'state' => 'committed', 'draft_source_ref' => $created['operation_ref'], 'draft_source_digest' => null,
            'request_key' => $winner['request_key'], 'sealed_review' => null,
        ]);
        $this->assertDatabaseHas('assistant_operations', [
            'operation_ref' => $loser['operation_ref'], 'company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'action_family' => 'sale.edit',
            'state' => 'awaiting_confirmation', 'draft_source_ref' => null, 'draft_source_digest' => $sourceDigest,
            'request_key' => null, 'sealed_receipt' => null,
        ]);
        self::assertSame($creationReceipt, DB::table('assistant_operations')->where('operation_ref', $created['operation_ref'])->value('sealed_receipt'));
        $editReceipt = DB::table('assistant_operations')->where('operation_ref', $winner['operation_ref'])->value('sealed_receipt');
        self::assertNotNull($editReceipt);
        self::assertNotSame($creationReceipt, $editReceipt);
        self::assertNotNull(DB::table('assistant_operations')->where('operation_ref', $loser['operation_ref'])->value('sealed_review'));
        $this->assertDatabaseHas('assistant_operation_requests', ['company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'request_key' => $winner['request_key'], 'operation_ref' => $winner['operation_ref']]);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $loser['request_key']]);
        $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $created['operation_ref'], 'channel' => 'web']);
        $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $winner['operation_ref'], 'channel' => 'web']);
        $this->assertDatabaseMissing('assistant_delivery_intents', ['operation_ref' => $loser['operation_ref']]);
        self::assertSame($draftEffects, $this->draftEffectsSnapshot());

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $invoice = SalesInvoice::where('company_id', $this->company->id)->where('public_id', $record['id'])->sole();
        self::assertSame('draft', $invoice->status);
        self::assertNull($invoice->invoice_number);
        self::assertSame($today, $invoice->getRawOriginal('issue_date'));
        self::assertTrue(BigDecimal::of($invoice->grand_total_currency)->isEqualTo($winnerTotal));
        self::assertCount(1, $invoice->lines);
        self::assertTrue(BigDecimal::of($invoice->lines[0]->quantity)->isEqualTo($winnerQuantity));
        self::assertTrue(BigDecimal::of($invoice->lines[0]->unit_price)->isEqualTo('25'));
        self::assertSame($this->products[0]->id, $invoice->lines[0]->product_id);
        $this->assertDatabaseCount('command_receipts', $commandReceiptCount + 1);
        // Creation uses the draft action directly. Only the winning edit runs an invoice command.
        $command = DB::table('command_receipts')->where('sales_invoice_id', $invoice->id)->sole();
        self::assertSame($this->company->id, $command->company_id);
        self::assertSame($this->owner->id, $command->user_id);
        self::assertSame($invoice->id, $command->target_invoice_id);
        self::assertSame('sales_invoice.update', $command->action);
        self::assertSame(RecordWorkflows::key($winner['request_key']), $command->idempotency_key);
    }

    /** @return array<string,string> */
    private function draftEffectsSnapshot(): array
    {
        $snapshot = [];
        foreach (['document_sequences', 'customer_payments', 'customer_payment_allocations',
            'posting_batches', 'posting_lines', 'stock_movements', 'inventory_operations',
            'inventory_balances', 'inventory_cost_states'] as $table) {
            $snapshot[$table] = hash('sha256', serialize(DB::table($table)->orderBy('id')->get()->all()));
        }

        return $snapshot;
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
