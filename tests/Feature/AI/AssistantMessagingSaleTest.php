<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Messaging\MessagingWorker;
use App\Application\AI\Messaging\Outbox;
use App\Application\AI\Messaging\SyntheticWhatsApp;
use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\SaleConfirmation;
use App\Application\AI\Profiles\Handoff;
use App\Application\AI\Records\QuotationConversion;
use App\Models\CustomerPayment;
use App\Models\SalesInvoice;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantMessagingSaleTest extends TestCase
{
    use AssistantSaleFixture;
    use EnforcesDisposableDatabaseOwnership;

    private const SENDER = 'PS.123456TEST7788';

    private SyntheticWhatsApp $transport;

    public function test_verified_sender_can_commit_only_the_edited_sale_once_and_stop_pending_approval(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $link = $this->enroll();
            auth()->forgetGuards();
            app(CompanyContext::class)->clearSessionless();
            self::assertSame(0, DB::transactionLevel());

            $this->sendText(self::SALE_EN);
            $review = $this->delivery(1);
            self::assertStringContainsString('172.00', $review['message']['body']);
            $this->ingest($this->button($review, 'Use previous price'));
            $edited = $this->delivery(2);
            foreach (['A4 paper', 'College notebook', 'Pen ink', '24.00', '168.00', '100.00', '68.00'] as $detail) {
                self::assertStringContainsString($detail, $edited['message']['body']);
            }

            $tap = $this->button($edited, 'Confirm sale');
            $this->sendText('نعم');
            $this->ingest($this->button($review, 'Confirm sale'));
            $this->ingest($this->button($edited, 'Confirm sale'), 'PS.OTHER1234');
            app(MessagingWorker::class)->drain();
            self::assertCount(3, $this->transport->sent);
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);

            $this->ingest($tap);
            $this->ingest($tap);
            $receipt = $this->delivery(3);
            $this->ingest($tap);
            $this->ingest($this->button($edited, 'Confirm sale'));
            app(MessagingWorker::class)->drain();
            self::assertCount(4, $this->transport->sent);
            $operation = DB::table('assistant_operations')->sole();
            self::assertSame($link->binding, $operation->binding);
            self::assertSame($this->company->id, $operation->company_id);
            self::assertSame($this->owner->id, $operation->actor_id);
            self::assertSame('messaging', $operation->channel);
            self::assertSame('committed', $operation->state);
            self::assertSame(2, $operation->revision);
            $this->assertDatabaseHas('assistant_delivery_intents', ['operation_ref' => $operation->operation_ref, 'channel' => 'messaging']);

            $this->sendText(self::SALE_EN);
            $next = $this->delivery(4);
            $this->ingest($this->button($next, 'Confirm sale'));
            $this->assertDatabaseHas('assistant_message_inbox', ['binding' => $link->binding, 'state' => 'pending']);
            $this->sendText('STOP');
            app(MessagingWorker::class)->drain();
            $this->assertDatabaseHas('assistant_message_suppressions', ['sender' => $link->sender, 'reason' => 'stop']);
            self::assertCount(5, $this->transport->sent);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('sales_invoices', 2);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('customer_payment_allocations', 1);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $this->assertPostedSale($receipt['message']['body'], $operation->request_key);
            self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
            self::assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
            self::assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_retained_sale_button_cannot_authorize_direct_calls_and_crashes_only_recover_status(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $link = $this->enroll();
            $this->sendText(self::SALE_EN);
            $review = $this->delivery(1);
            $payload = DB::table('assistant_message_outbox')->where('kind', 'reply')->sole()->payload;
            $button = collect(MessagingChannel::open($payload)['actions'])->sole('action', 'confirm');
            $data = $button['data'];
            $lookup = Outbox::lookup($data);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $who = AssistantIdentity::sender($this->company, $this->owner, $link->binding);
            $conversion = app(QuotationConversion::class);
            $view = ['customers.view', 'sales.quote.view', 'sales.invoice.view'];
            $work = [...$view, 'ai.assistant.use', 'ai.sales.use', 'sales.quote.convert', 'sales.invoice.create'];
            self::assertSame([], $conversion->available($who, $work));
            self::assertSame([], $conversion->available($who, $view, true));

            $commands = app(AssistantCommands::class);
            foreach ([
                fn () => $commands->fromMessage($this->company, $this->owner, $link->binding, 'confirm', $data),
                fn () => $commands->fromMessage($this->company, $this->owner, $link->binding, 'status', $lookup),
                fn () => $commands->handle($who, 'confirm', $data),
                fn () => $commands->handle($who, 'status', $lookup),
                fn () => DB::transaction(fn () => SaleConfirmation::execute($who, $data)),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('An unconsumed sale button was admitted.');
                } catch (AssistantFault $fault) {
                    self::assertSame(403, $fault->status);
                }
            }
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
            $this->assertDatabaseHas('assistant_operations', ['state' => 'awaiting_confirmation', 'request_key' => null]);

            $interrupt = 'insert into `assistant_delivery_intents`';
            DB::listen(static function ($query) use (&$interrupt): void {
                if ($interrupt !== null && str_starts_with(strtolower($query->sql), $interrupt)) {
                    $interrupt = null;
                    throw new \RuntimeException('Synthetic interruption');
                }
            });
            $this->ingest($this->button($review, 'Confirm sale'));
            app(MessagingWorker::class)->drain();
            self::assertNull($interrupt);
            $this->assertDatabaseCount('customer_payments', 0);
            $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
            $status = MessagingChannel::open($event->payload);
            self::assertSame('status', $status['action']);
            self::assertSame($button['expected'], $status['expected']);
            self::assertSame($lookup['payload_digest'], $status['data']['payload_digest']);
            self::assertArrayNotHasKey('action_ref', $status['data']);
            $this->travel(6)->minutes();
            $absence = $this->delivery(count($this->transport->sent));
            self::assertStringContainsString('no posting', $absence['message']['body']);
            self::assertStringContainsString('fresh review', $absence['message']['body']);
            self::assertSame([], $absence['message']['buttons']);
            self::assertArrayNotHasKey('url', $absence['message']);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $event->id, 'state' => 'done', 'payload' => null]);
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);

            $this->sendText(self::SALE_EN);
            $next = $this->delivery(count($this->transport->sent));
            $this->ingest($this->button($next, 'Confirm sale'));
            $interrupt = 'insert ignore into `assistant_message_outbox`';
            app(MessagingWorker::class)->drain();
            self::assertNull($interrupt);
            $this->assertDatabaseCount('customer_payments', 1);
            $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
            $status = MessagingChannel::open($event->payload);
            self::assertSame('status', $status['action']);
            $operation = DB::table('assistant_operations')->where('state', 'committed')->sole();
            foreach (['operation_ref', 'request_key', 'client_event_id', 'payload_digest'] as $field) {
                self::assertSame($operation->$field, $status['data'][$field]);
            }
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::query()->sole(), $this->owner, reason: 'Synthetic correction');
            app(CompanyContext::class)->clearSessionless();
            auth()->forgetGuards();
            $this->travel(70)->seconds();
            $receipt = $this->delivery(count($this->transport->sent));
            self::assertStringContainsString('Sale confirmed', $receipt['message']['body']);
            self::assertStringContainsString('collection was later reversed', $receipt['message']['body']);
            self::assertSame($operation->sealed_receipt, DB::table('assistant_operations')->where('state', 'committed')->sole()->sealed_receipt);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $event->id, 'state' => 'done', 'payload' => null]);
            $this->assertDatabaseCount('sales_invoices', 2);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_forget_prevents_pending_and_claimed_instructions_from_recreating_private_reviews(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $link = $this->enroll();
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $who = AssistantIdentity::sender($this->company, $this->owner, $link->binding);
            $forget = static fn () => DB::transaction(fn () => app(Handoff::class)->discard($who));
            $this->sendText(self::SALE_EN);
            $this->sendText('حط ٢٠٠ من الصندوق بالبنك');
            $this->assertDatabaseCount('assistant_message_inbox', 3);
            $forget();
            $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'pending']);
            self::assertFalse(DB::table('assistant_message_inbox')->whereNotNull('payload')->exists());
            $claimed = false;
            $this->sendText(self::SALE_EN);
            DB::listen(static function ($query) use ($forget, &$claimed): void {
                if (! $claimed && str_starts_with(strtolower($query->sql), 'update `assistant_message_inbox`')
                    && in_array('claimed', $query->bindings, true)) {
                    $claimed = true;
                    $forget();
                }
            });
            app(MessagingWorker::class)->drain();
            self::assertTrue($claimed);
            $this->assertDatabaseCount('assistant_operations', 0);
            self::assertCount(1, $this->transport->sent);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_forgotten_and_workflow_stopped_sales_cannot_disclose_a_queued_review(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $link = $this->enroll();
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $who = AssistantIdentity::sender($this->company, $this->owner, $link->binding);
            $interrupt = 'insert ignore into `assistant_message_outbox`';
            DB::listen(static function ($query) use (&$interrupt, $who): void {
                if ($interrupt === null || ! str_starts_with(strtolower($query->sql), $interrupt)) {
                    return;
                }
                $forget = str_contains($interrupt, 'outbox');
                $interrupt = null;
                DB::afterCommit(static function () use ($who, $forget): void {
                    if ($forget) {
                        DB::transaction(fn () => app(Handoff::class)->discard($who));
                    } else {
                        config(['assistant_platform.workflows_enabled' => false]);
                    }
                });
            });
            $this->sendText(self::SALE_EN);
            app(MessagingWorker::class)->drain();
            self::assertNull($interrupt);
            $this->assertDatabaseHas('assistant_operations', ['state' => 'cancelled', 'sealed_review' => null]);
            $this->assertDatabaseCount('assistant_charge_attempts', 1);
            self::assertCount(1, $this->transport->sent);

            $interrupt = 'insert into `assistant_charge_attempts`';
            $this->sendText(self::SALE_EN);
            app(MessagingWorker::class)->drain();
            self::assertNull($interrupt);
            self::assertCount(1, $this->transport->sent);
            $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'charged' => 0]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
            $this->assertDatabaseCount('customer_payments', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_text_corrections_replace_only_the_replied_sale_review_without_approving_it(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $this->enroll();
            $this->sendText(self::SALE_EN);
            $first = $this->delivery(1);
            $this->ingest($this->button($first, 'Use previous price'));
            $second = $this->delivery(2);
            $reply = fn ($review, $body) => $this->ingest(['type' => 'text', 'context' => ['id' => $review['id']], 'text' => compact('body')]);
            $reply($second, 'موافق اعتمدها');
            $reply($second, 'قبضت ٨٠٫٥٠');
            $this->ingest($this->button($second, 'Confirm sale'));
            $third = $this->delivery(3);
            foreach (['168.00', '80.50', '87.50'] as $amount) {
                self::assertStringContainsString($amount, $third['message']['body']);
            }
            $reply($second, 'قبضت ١٠٠');
            $reply($third, 'قصدي خمسة رزم مش أربعة');
            $fourth = $this->delivery(4);
            foreach (['192.00', '80.50', '111.50'] as $amount) {
                self::assertStringContainsString($amount, $fourth['message']['body']);
            }
            $this->assertDatabaseCount('assistant_operations', 1);
            $this->assertDatabaseHas('assistant_operations', ['revision' => 4, 'state' => 'awaiting_confirmation']);
            $this->sendText(self::SALE_AR);
            $arabic = $this->delivery(5);
            $reply($arabic, 'خلي الرزمة بآخر سعر بعناه لأحمد');
            $reply($arabic, 'خلي الكرتونة بآخر سعر بعناه للندى');
            $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'pending']);
            $reply($arabic, 'خلي الرزمة بآخر سعر بعناه للندى');
            $this->ingest($this->button($arabic, 'Confirm sale'));
            $revised = $this->delivery(6);
            foreach (['INV-1032', '24.00', '168.00', '100.00', '68.00'] as $detail) {
                self::assertStringContainsString($detail, $revised['message']['body']);
            }
            $this->assertDatabaseHas('assistant_operations', ['revision' => 2, 'state' => 'awaiting_confirmation']);
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    private function assertPostedSale(string $body, string $key): void
    {
        $invoice = SalesInvoice::where('company_id', $this->company->id)->where('id', '!=', $this->priorInvoice->id)->sole();
        $payment = CustomerPayment::where('company_id', $this->company->id)->sole();
        self::assertTrue($invoice->isPosted());
        self::assertNotNull($invoice->posting_batch_id);
        self::assertNotNull($payment->posting_batch_id);
        self::assertSame('ILS', $invoice->currency_code);
        self::assertSame('cash', $payment->payment_method);
        self::assertSame($this->customer->id, $invoice->customer_id);
        self::assertSame($this->warehouse->id, $invoice->warehouse_id);
        self::assertSame($this->cash->id, $payment->money_account_id);
        self::assertSame($invoice->customer_id, $payment->customer_id);
        self::assertTrue(BigDecimal::of($invoice->grand_total_currency)->isEqualTo('168'));
        self::assertTrue(BigDecimal::of($payment->amount)->isEqualTo('100'));
        self::assertTrue($invoice->calculateOutstanding()->isEqualTo('68'));
        $allocation = $payment->allocations()->sole();
        self::assertSame($invoice->id, $allocation->sales_invoice_id);
        self::assertTrue(BigDecimal::of($allocation->allocated_amount)->isEqualTo('100'));
        $lines = $invoice->lines()->get();
        self::assertCount(3, $lines);
        foreach ([['4', '24'], ['3', '12'], ['2', '18']] as $index => [$quantity, $price]) {
            $line = $lines->sole('product_id', $this->products[$index]->id);
            self::assertTrue(BigDecimal::of($line->quantity)->isEqualTo($quantity));
            self::assertTrue(BigDecimal::of($line->unit_price)->isEqualTo($price));
        }
        $this->assertDatabaseHas('command_receipts', ['company_id' => $this->company->id, 'user_id' => $this->owner->id,
            'sales_invoice_id' => $invoice->id, 'action' => 'sales_invoice.immediate_settlement', 'idempotency_key' => 'assistant-sale:'.$key]);
        foreach (['Sale confirmed', (string) $invoice->invoice_number, $payment->payment_number, '168.00', '100.00', '68.00'] as $detail) {
            self::assertStringContainsString($detail, $body);
        }
    }

    private function enroll(): object
    {
        $this->withoutVite();
        if (! Route::has('assistant.messaging.index')) {
            require base_path('routes/assistant-messaging.php');
            Route::getRoutes()->refreshNameLookups();
        }
        app()->instance(SyntheticWhatsApp::class, $this->transport = new SyntheticWhatsApp);
        AssistantPlatformFixture::enable($this->company);
        config(['assistant_platform.workflows_enabled' => true]);
        AssistantPlatformFixture::providers('delivery');
        config(['assistant_platform.profiles.primary.input' => 8192, 'assistant_platform.profiles.primary.maximum_units' => 3,
            'assistant_messaging' => ['business_id' => '701', 'phone_number_id' => '702', 'app_secret' => 'test-app',
                'verify_token' => 'test-token', 'display_number' => '+000 000', 'enabled' => true,
                'support' => 'help@example.test', 'approved_templates' => []]]);
        $this->withSession(['active_company_id' => $this->company->id, 'locale' => 'en']);
        $shop = ['company' => $this->company->public_id];
        $this->post('/assistant/whatsapp/start', $shop)->assertRedirect('/assistant/whatsapp');
        $this->withCookie(config('session.cookie'), session()->getId());
        $html = $this->get('/assistant/whatsapp')->assertOk()->getContent();
        self::assertSame(1, preg_match('/START [a-f0-9]{32}/', (string) $html, $challenge));
        $this->sendText($challenge[0]);
        self::assertSame(1, preg_match('/[0-9]{6}$/', $this->delivery(0)['message']['body'], $proof));
        $this->post('/assistant/whatsapp/confirm', $shop + ['code' => $proof[0], 'private_device' => 1, 'alerts' => 0])
            ->assertSessionHas('messaging', 'linked');
        $this->travel(1)->second();

        return DB::table('assistant_message_links')->where('company_id', $this->company->id)->where('actor_id', $this->owner->id)->sole();
    }

    /** @return array<string,mixed> */
    private function delivery(int $index): array
    {
        app(MessagingWorker::class)->drain();
        self::assertCount($index + 1, $this->transport->sent);
        $delivery = $this->transport->sent[$index];
        self::assertSame(['user_id' => self::SENDER], $delivery['destination']);

        return $delivery;
    }

    private function sendText(string $body): void
    {
        $this->ingest(['type' => 'text', 'text' => compact('body')]);
    }

    /** @param array<string,mixed> $delivery
     * @return array<string,mixed> */
    private function button(array $delivery, string $label): array
    {
        $id = collect($delivery['message']['buttons'])->sole('label', $label)['id'];

        return ['id' => 'wamid.'.Str::uuid(), 'type' => 'interactive', 'context' => ['id' => $delivery['id']],
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'untrusted']]];
    }

    /** @param array<string,mixed> $message */
    private function ingest(array $message, string $sender = self::SENDER): void
    {
        $message += ['id' => 'wamid.'.Str::uuid(), 'timestamp' => (string) now()->timestamp, 'from_user_id' => $sender];
        $raw = json_encode(['object' => 'whatsapp_business_account',
            'entry' => [['id' => '701', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '702'], 'messages' => [$message],
            ]]]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/webhooks/assistant/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'test-app')], $raw)->assertOk();
    }

    public function test_reserved_sale_rechecks_catalogue_and_can_deliver_fresh_terms_with_no_spare_capacity(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $this->enroll();
            DB::table('assistant_entitlements')->where('company_id', $this->company->id)->update(['ceiling' => 4]);
            $boundary = null;
            DB::listen(function ($query) use (&$boundary): void {
                if ($boundary === null && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    DB::afterCommit(function () use (&$boundary): void {
                        $boundary = [DB::transactionLevel(), DB::table('assistant_platform')->value('held'), count($this->transport->sent)];
                        $this->products[0]->update(['default_sale_price_base' => '26']);
                    });
                }
            });
            $this->sendText(self::SALE_EN);
            app(MessagingWorker::class)->drain();
            self::assertSame([0, 3, 1], $boundary);
            self::assertCount(1, $this->transport->sent);
            $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'suppressed', 'payload' => null]);
            $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'reserved' => 3, 'charged' => 0]);
            $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $this->company->id, 'held' => 0, 'settled' => 1]);

            $this->sendText(self::SALE_EN);
            $review = $this->delivery(1);
            self::assertStringContainsString('176.00', $review['message']['body']);
            $this->button($review, 'Confirm sale');
            $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $this->company->id, 'held' => 0, 'settled' => 2]);
            $this->assertDatabaseCount('sales_invoices', 1);
            $this->assertDatabaseCount('customer_payments', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_reserved_sale_choice_keeps_original_buttons_only_while_matches_are_current(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->assistantSaleFixture();
            $drawer = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
                'account_type' => 'cash', 'name_ar' => 'الصندوق الثاني', 'name_en' => 'Second drawer', 'currency_code' => 'ILS',
            ]);
            $this->enroll();
            $this->sendText(self::SALE_EN);
            $this->ingest($this->button($this->delivery(1), 'Choose 1'));
            $this->button($this->delivery(2), 'Confirm sale');

            $armed = true;
            DB::listen(static function ($query) use (&$armed, $drawer): void {
                if ($armed && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    $armed = false;
                    DB::afterCommit(static fn () => $drawer->update(['is_active' => false]));
                }
            });
            $this->sendText(self::SALE_EN);
            app(MessagingWorker::class)->drain();
            self::assertFalse($armed);
            self::assertFalse($drawer->refresh()->is_active);
            self::assertCount(3, $this->transport->sent);
            $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'reserved' => 3, 'charged' => 0]);
            $this->assertDatabaseCount('customer_payments', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
