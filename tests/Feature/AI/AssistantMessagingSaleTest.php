<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Messaging\MessagingWorker;
use App\Application\AI\Messaging\SyntheticWhatsApp;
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
}
