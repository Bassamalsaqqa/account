<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Messaging\MessagingWorker;
use App\Application\AI\Messaging\SyntheticWhatsApp;
use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Profiles\Handoff;
use App\Application\AI\Workflows\CashWorkflows;
use App\Models\CustomerPayment;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantSaleFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

final class AssistantMessagingCashTest extends TestCase
{
    use AssistantSaleFixture;
    use EnforcesDisposableDatabaseOwnership;

    private const SENDER = 'PS.123456TEST7788';

    private const RECEIVE = 'Receive 50 ILS cash from customer "Al Nada Books" into "Cash - ILS" today unallocated';

    private SyntheticWhatsApp $transport;

    private function startMessaging(): object
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        $this->assistantSaleFixture();
        $this->owner->update(['name' => 'Test merchant']);
        AssistantPlatformFixture::cashWorkflows($this->company, $this->owner);
        $link = $this->enroll();
        auth()->forgetGuards();
        app(CompanyContext::class)->clearSessionless();

        return $link;
    }

    public function test_only_reviewed_cash_buttons_post_and_recover_the_official_numbers(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $link = $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $first = $this->delivery(1);
            self::assertStringContainsString('Unallocated', $first['message']['body']);
            $parent = DB::table('assistant_operations')->sole();
            foreach (['Confirm receipt', '40 ILS', 'Record cash expense 5 ILS for "Electricity" from "Cash - ILS" today'] as $invalid) {
                $this->ingest(['type' => 'text', 'context' => ['id' => $first['id']], 'text' => ['body' => $invalid]]);
            }
            $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'pending']);
            $this->ingest(['type' => 'text', 'context' => ['id' => $first['id']],
                'text' => ['body' => str_replace('unallocated', 'invoice "INV-1032"', self::RECEIVE)]]);
            $review = $this->delivery(2);
            $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $parent->operation_ref,
                'binding' => $link->binding, 'revision' => 2, 'channel' => 'messaging']);
            foreach (['Al Nada Books', 'Cash - ILS', '50.00', 'ILS', 'INV-1032', '144.00', 'Allocated', 'Unallocated'] as $field) {
                self::assertStringContainsString($field, $review['message']['body']);
            }
            $this->sendText('نعم');
            $this->ingest($this->button($first, 'Confirm receipt'));
            $this->ingest($this->button($review, 'Confirm receipt'), 'PS.OTHER1234');
            $this->ingest(['context' => ['id' => $first['id']]] + $this->button($review, 'Confirm receipt'));
            app(MessagingWorker::class)->drain();
            $this->assertDatabaseCount('customer_payments', 0);
            $tap = $this->button($review, 'Confirm receipt');
            $this->ingest($tap);
            $this->ingest($tap);
            $receipt = $this->delivery(3);
            $this->ingest($this->button($review, 'Confirm receipt'));
            app(MessagingWorker::class)->drain();
            $payment = DB::table('customer_payments')->sole();
            self::assertStringContainsString($payment->payment_number, $receipt['message']['body']);
            $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $this->priorInvoice->id, 'allocated_amount' => '50.00']);
            $this->owner->update(['locale' => 'ar']);
            $index = 4;
            foreach ([
                ['دفعت ٢٥ شيكل نقدا للمورد "الورق" من "الصندوق - ILS" اليوم على الحساب', 'اعتماد الدفع', 'vendor_payments', 'payment_number', '25.00', 'على الحساب'],
                ['دفعت مصروف نقدي ٣٠٫٢٥ شيكل لفئة "كهرباء" من "الصندوق - ILS" اليوم', 'اعتماد المصروف', 'expenses', 'expense_number', '30.25', 'كهرباء'],
                ['Record internal transfer 20 ILS from "Cash - ILS" to "Main Bank" today', 'اعتماد التحويل', 'money_transfers', 'transfer_number', '20.00', 'Main Bank'],
            ] as [$text, $label, $table, $number, $amount, $detail]) {
                $this->sendText($text);
                $review = $this->delivery($index++);
                $this->assertDatabaseCount($table, 0);
                $this->ingest($this->button($review, $label));
                $receipt = $this->delivery($index++);
                $document = DB::table($table)->sole();
                self::assertNotNull($document->posting_batch_id);
                self::assertStringContainsString($document->$number, $receipt['message']['body']);
                self::assertSame([], $receipt['message']['buttons']);
                foreach ([$review, $receipt] as $delivery) {
                    foreach ([$amount, $detail, 'ILS'] as $value) {
                        self::assertStringContainsString($value, $delivery['message']['body']);
                    }
                    self::assertStringNotContainsString($document->public_id, $delivery['message']['body']);
                }
            }
            $this->assertDatabaseCount('assistant_operations', 4);
            $this->assertDatabaseCount('assistant_delivery_intents', 4);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_cancel_stale_unsafe_shared_and_stop_cannot_release_cash(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $link = $this->startMessaging();
            // Change eligibility after preparation, while only an opaque reference waits in the outbox.
            $this->sendText(self::RECEIVE);
            $event = DB::table('assistant_message_inbox')->where('state', 'pending')->sole();
            app(AssistantCommands::class)->fromMessage($this->company, $this->owner, $link->binding, 'cash', ['inbox_id' => $event->id]);
            $queued = DB::table('assistant_message_outbox')->where('state', 'pending')->sole();
            self::assertArrayNotHasKey('terms', MessagingChannel::open($queued->payload)['card']);
            DB::table('customers')->where('id', $this->customer->id)->update(['status' => 'inactive']);
            app(MessagingWorker::class)->drain();
            $this->assertDatabaseHas('assistant_message_outbox', ['id' => $queued->id, 'state' => 'suppressed', 'payload' => null]);
            self::assertCount(1, $this->transport->sent);
            DB::table('customers')->where('id', $this->customer->id)->update(['status' => 'active']);
            $this->sendText(self::RECEIVE);
            $review = $this->delivery(1);
            $this->ingest($this->button($review, 'Cancel'));
            self::assertStringContainsString('cancelled', $this->delivery(2)['message']['body']);
            $this->ingest($this->button($review, 'Confirm receipt'));
            $this->sendText(self::RECEIVE);
            $stale = $this->delivery(3);
            DB::table('customers')->where('id', $this->customer->id)->update(['status' => 'inactive']);
            $this->ingest($this->button($stale, 'Confirm receipt'));
            app(MessagingWorker::class)->drain();
            $this->travel(70)->seconds();
            app(MessagingWorker::class)->drain();
            $this->assertDatabaseCount('customer_payments', 0);
            self::assertCount(4, $this->transport->sent);
            $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'suppressed', 'revision' => 1]);
            DB::table('customers')->where('id', $this->customer->id)->update(['status' => 'active', 'name_en' => 'https://example.test']);
            $this->sendText(str_replace('Al Nada Books', 'https://example.test', self::RECEIVE));
            app(MessagingWorker::class)->drain();
            DB::table('customers')->where('id', $this->customer->id)->update(['name_en' => 'Al Nada Books']);
            DB::table('assistant_message_links')->update(['private_device' => false]);
            $this->sendText(self::RECEIVE);
            app(MessagingWorker::class)->drain();
            self::assertCount(4, $this->transport->sent);
            DB::table('assistant_message_links')->update(['private_device' => true]);
            $this->sendText(self::RECEIVE);
            $this->ingest($this->button($this->delivery(4), 'Confirm receipt'));
            $this->sendText('STOP');
            app(MessagingWorker::class)->drain();
            $this->assertDatabaseHas('assistant_message_suppressions', ['sender' => $link->sender, 'reason' => 'stop']);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_forget_during_an_interrupted_confirmation_reports_verified_cancellation_without_buttons(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $link = $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $review = $this->delivery(1);
            $interrupted = false;
            DB::listen(static function ($query) use (&$interrupted): void {
                if (! $interrupted && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                    $interrupted = true;
                    throw new \RuntimeException('Synthetic interruption');
                }
            });
            $this->ingest($this->button($review, 'Confirm receipt'));
            app(MessagingWorker::class)->drain();
            self::assertTrue($interrupted);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $who = AssistantIdentity::sender($this->company, $this->owner, $link->binding);
            DB::transaction(fn () => app(Handoff::class)->discard($who));
            $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
            $this->travel(70)->seconds();
            $reply = $this->delivery(2);
            self::assertStringContainsString('cancelled', $reply['message']['body']);
            self::assertSame([], $reply['message']['buttons']);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_lost_confirmation_checks_exact_status_before_same_request_retry_and_receipt_recovery(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $link = $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $review = $this->delivery(1);
            $payload = DB::table('assistant_message_outbox')->where('kind', 'reply')->sole()->payload;
            $command = collect(MessagingChannel::open($payload)['actions'])->sole('action', 'confirm');
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            $who = AssistantIdentity::sender($this->company, $this->owner, $link->binding);
            try {
                app(CashWorkflows::class)->handle($who, 'confirm', $command['data']);
                self::fail('An unconsumed button authorized a payment.');
            } catch (AssistantFault) {
                $this->assertDatabaseCount('customer_payments', 0);
            }
            $fault = 'insert into `assistant_delivery_intents`';
            DB::listen(static function ($query) use (&$fault): void {
                if ($fault !== null && str_starts_with(strtolower($query->sql), $fault)) {
                    $fault = null;
                    throw new \RuntimeException('Synthetic interruption');
                }
            });
            $this->ingest($this->button($review, 'Confirm receipt'));
            app(MessagingWorker::class)->drain();
            self::assertNull($fault);
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
            $this->travel(70)->seconds();
            $retry = $this->delivery(2);
            $this->assertDatabaseCount('customer_payments', 0);
            $reissued = DB::table('assistant_message_outbox')->where('kind', 'reply')->where('state', 'sent')->sole();
            $retryCommand = collect(MessagingChannel::open($reissued->payload)['actions'])->sole('action', 'confirm');
            self::assertSame($command['data'], $retryCommand['data']);
            $this->ingest($this->button($retry, 'Confirm receipt'));
            $fault = 'insert ignore into `assistant_message_outbox`';
            app(MessagingWorker::class)->drain();
            self::assertNull($fault);
            $this->assertDatabaseCount('customer_payments', 1);
            $lookup = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
            self::assertSame('status', MessagingChannel::open($lookup->payload)['action']);
            self::assertArrayNotHasKey('action_ref', MessagingChannel::open($lookup->payload)['data']);
            $this->travel(70)->seconds();
            $fault = 'insert ignore into `assistant_message_outbox`';
            app(MessagingWorker::class)->drain();
            self::assertNull($fault);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $lookup->id, 'state' => 'checking', 'payload' => $lookup->payload]);
            self::assertCount(3, $this->transport->sent);
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::query()->sole(), $this->owner, reason: 'Synthetic correction');
            app(CompanyContext::class)->clearSessionless();
            auth()->forgetGuards();
            $this->travel(70)->seconds();
            $receipt = $this->delivery(3);
            $payment = DB::table('customer_payments')->sole();
            self::assertSame('assistant-work:'.$command['data']['request_key'], $payment->idempotency_key);
            self::assertStringContainsString($payment->payment_number, $receipt['message']['body']);
            self::assertStringContainsString('later reversed', $receipt['message']['body']);
            self::assertSame([], $receipt['message']['buttons']);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $lookup->id, 'state' => 'done', 'payload' => null]);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_failed_receipt_reservation_and_funding_stop_preserve_only_the_original_lookup(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $review = $this->delivery(1);
            $this->ingest($this->button($review, 'Confirm receipt'));
            $interrupt = true;
            DB::listen(static function ($query) use (&$interrupt): void {
                if ($interrupt && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    $interrupt = false;
                    throw new \RuntimeException('Reservation insert interrupted');
                }
            });
            app(MessagingWorker::class)->drain();
            self::assertFalse($interrupt);
            $payment = DB::table('customer_payments')->sole();
            $operation = DB::table('assistant_operations')->sole();
            $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
            $lookup = MessagingChannel::open($event->payload);
            self::assertSame('status', $lookup['action']);
            self::assertTrue(Str::isUuid($lookup['data']['lookup_id']));
            self::assertEquals(['action' => 'status', 'data' => CashWorkflows::VERSION + [
                'operation_ref' => $operation->operation_ref, 'request_key' => $operation->request_key,
                'payload_digest' => $operation->payload_digest, 'client_event_id' => $operation->client_event_id,
                'lookup_id' => $lookup['data']['lookup_id'],
            ]], $lookup);
            $this->assertDatabaseHas('assistant_message_outbox', ['state' => 'deferred', 'payload' => null]);
            $this->assertDatabaseCount('assistant_charge_attempts', 2);
            $this->travel(70)->seconds();
            foreach ([2, 4] as $ceiling) {
                // First no funding, then enough for admission but short of a full reservation.
                DB::table('assistant_platform')->update(['ceiling' => $ceiling]);
                app(MessagingWorker::class)->drain();
                $paused = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
                self::assertSame($event->id, $paused->id);
                self::assertSame($event->expires_at, $paused->expires_at);
                self::assertEquals($lookup, MessagingChannel::open($paused->payload));
                self::assertCount(2, $this->transport->sent);
                $this->assertDatabaseCount('assistant_charge_attempts', 2);
                $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);
            }
            DB::table('assistant_platform')->update(['ceiling' => 5]);
            $receipt = $this->delivery(2);
            self::assertStringContainsString($payment->payment_number, $receipt['message']['body']);
            self::assertSame([], $receipt['message']['buttons']);
            app(MessagingWorker::class)->drain();
            self::assertCount(3, $this->transport->sent);
            $this->assertDatabaseCount('assistant_message_outbox', 3);
            $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'sent', 'expires_at' => $event->expires_at]);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $event->id, 'state' => 'done', 'payload' => null]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 3]);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_interrupted_final_policy_read_recovers_the_same_payment_with_one_funded_retry(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $this->ingest($this->button($this->delivery(1), 'Confirm receipt'));
            $reads = 0;
            $original = null;
            DB::listen(static function ($query) use (&$reads, &$original): void {
                if (str_starts_with(strtolower($query->sql), 'insert ignore into `assistant_message_outbox`')) {
                    $original ??= DB::table('assistant_message_outbox')->where('state', 'pending')->sole();
                }
                if (str_contains($query->sql, '`assistant_charge_attempts` as `charge`') && ++$reads === 2) {
                    throw new \RuntimeException('Final policy read interrupted');
                }
            });
            app(MessagingWorker::class)->drain();
            self::assertSame(2, $reads);
            self::assertNotNull($original);
            $payload = MessagingChannel::open($original->payload);
            $payment = DB::table('customer_payments')->sole();
            $event = DB::table('assistant_message_inbox')->where('state', 'checking')->sole();
            self::assertSame($payload['inbox_id'], $event->id);
            self::assertSame($original->expires_at, $event->expires_at);
            self::assertSame(['action' => 'status', 'data' => $payload['lookup']], MessagingChannel::open($event->payload));
            self::assertCount(2, $this->transport->sent);
            $job = hash('sha256', $original->delivery);
            $this->assertDatabaseHas('assistant_message_outbox', ['id' => $original->id, 'state' => 'deferred', 'payload' => null]);
            $this->assertDatabaseHas('assistant_charge_attempts', ['job' => $job, 'kind' => 'reserve', 'state' => 'failed', 'charged' => 0]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);

            $this->travel(70)->seconds();
            $receipt = $this->delivery(2);
            self::assertStringContainsString($payment->payment_number, $receipt['message']['body']);
            self::assertSame([], $receipt['message']['buttons']);
            app(MessagingWorker::class)->drain();
            self::assertCount(3, $this->transport->sent);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('assistant_charge_attempts', 4);
            $this->assertDatabaseHas('assistant_charge_attempts', ['job' => $job, 'kind' => 'retry', 'state' => 'succeeded', 'reserved' => 3, 'charged' => 1]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 3]);
            $this->assertDatabaseHas('assistant_message_outbox', ['id' => $original->id, 'state' => 'sent', 'expires_at' => $event->expires_at]);
            $this->assertDatabaseHas('assistant_message_inbox', ['id' => $event->id, 'state' => 'done', 'payload' => null]);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_expired_review_can_report_verified_absence_without_restoring_any_action(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->startMessaging();
            $interrupt = false;
            DB::listen(static function ($query) use (&$interrupt): void {
                if ($interrupt && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                    $interrupt = false;
                    throw new \RuntimeException('Posting rolled back');
                }
            });
            $index = 1;
            foreach ([['en', 'Confirm receipt', 'found no posting', 'fresh review'], ['ar', 'اعتماد القبض', 'لم تُسجَّل العملية', 'مراجعة جديدة']] as [$locale, $confirm, $absence, $instruction]) {
                $this->owner->update(['locale' => $locale]);
                $this->sendText(self::RECEIVE);
                $review = $this->delivery($index++);
                $this->ingest($this->button($review, $confirm));
                $interrupt = true;
                app(MessagingWorker::class)->drain();
                self::assertFalse($interrupt);
                $this->assertDatabaseHas('assistant_message_inbox', ['state' => 'checking']);
                $this->travel(6)->minutes();
                $result = $this->delivery($index++)['message'];
                self::assertStringContainsString($absence, $result['body']);
                self::assertStringContainsString($instruction, $result['body']);
                self::assertStringNotContainsString('50.00', $result['body']);
                self::assertSame([], $result['buttons']);
                self::assertArrayNotHasKey('url', $result);
                $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'checking']);
                self::assertNull(DB::table('assistant_message_outbox')->latest('id')->value('payload'));
                $this->ingest($this->button($review, $confirm));
                $this->assertDatabaseMissing('assistant_message_inbox', ['state' => 'pending']);
            }
            $this->assertDatabaseCount('customer_payments', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_reversal_immediately_after_reservation_is_visible_on_both_receipts(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->startMessaging();
            $armed = false;
            $sealed = [];
            DB::listen(function ($query) use (&$armed, &$sealed): void {
                if ($armed && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    $armed = false;
                    DB::afterCommit(function () use (&$sealed): void {
                        $sealed = DB::table('assistant_operations')->orderBy('operation_ref')->pluck('sealed_receipt')->all();
                        app(ReverseCustomerPaymentAction::class)->execute(
                            CustomerPayment::where('is_reversed', false)->sole(), $this->owner, reason: 'Synthetic correction'
                        );
                    });
                }
            });
            $index = 1;
            foreach ([[self::RECEIVE, 'Confirm receipt', 'transaction was later reversed'],
                [self::SALE_EN, 'Confirm sale', 'collection was later reversed']] as [$text, $button, $warning]) {
                $this->sendText($text);
                $this->ingest($this->button($this->delivery($index++), $button));
                $armed = true;
                $receipt = $this->delivery($index++);
                self::assertFalse($armed);
                self::assertStringContainsString($warning, $receipt['message']['body']);
                self::assertSame([], $receipt['message']['buttons']);
                self::assertSame($sealed, DB::table('assistant_operations')->orderBy('operation_ref')->pluck('sealed_receipt')->all());
            }
            $this->assertDatabaseCount('customer_payments', 2);
            $this->assertDatabaseCount('assistant_delivery_intents', 2);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 5]);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    public function test_signed_stop_after_receipt_reservation_commit_prevents_delivery_and_settles_zero(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $link = $this->startMessaging();
            $this->sendText(self::RECEIVE);
            $this->ingest($this->button($this->delivery(1), 'Confirm receipt'));
            $boundary = null;
            DB::listen(function ($query) use (&$boundary): void {
                if ($boundary === null && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    DB::afterCommit(function () use (&$boundary): void {
                        $boundary = [DB::transactionLevel(), DB::table('assistant_platform')->value('held'),
                            DB::table('assistant_message_outbox')->where('state', 'sending')->count(), count($this->transport->sent)];
                        $this->sendText('STOP');
                    });
                }
            });
            app(MessagingWorker::class)->drain();
            self::assertSame([0, 3, 1, 2], $boundary);
            $this->assertDatabaseHas('assistant_message_suppressions', ['sender' => $link->sender, 'reason' => 'stop']);
            $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'invalidated', 'payload' => null]);
            $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'reserved' => 3, 'charged' => 0]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 2]);
            $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $this->company->id, 'held' => 0, 'settled' => 2]);
            $this->travel(70)->seconds();
            app(MessagingWorker::class)->drain();
            self::assertCount(2, $this->transport->sent);
            $this->assertDatabaseCount('customer_payments', 1);
            $this->assertDatabaseCount('assistant_delivery_intents', 1);
            $this->assertDatabaseCount('assistant_charge_attempts', 3);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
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

    public function test_reserved_generic_transfer_is_suppressed_when_a_second_drawer_becomes_eligible(): void
    {
        $this->enterIsolatedDisposableSchema();
        try {
            $this->startMessaging();
            $boundary = null;
            DB::listen(function ($query) use (&$boundary): void {
                if ($boundary === null && str_starts_with(strtolower($query->sql), 'insert into `assistant_charge_attempts`')) {
                    DB::afterCommit(function () use (&$boundary): void {
                        $boundary = [DB::transactionLevel(), DB::table('assistant_platform')->value('held'), count($this->transport->sent)];
                        app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
                            'account_type' => 'cash', 'name_ar' => 'الصندوق الثاني', 'name_en' => 'Second drawer', 'currency_code' => 'ILS',
                        ]);
                    });
                }
            });
            $this->sendText('Move 200.05 ILS from the cash drawer to the bank');
            app(MessagingWorker::class)->drain();
            self::assertSame([0, 3, 1], $boundary);
            $this->assertDatabaseHas('money_accounts', ['company_id' => $this->company->id, 'name_en' => 'Second drawer', 'is_active' => true]);
            self::assertCount(1, $this->transport->sent);
            $this->assertDatabaseHas('assistant_operations', ['action_family' => 'account.transfer', 'state' => 'awaiting_confirmation']);
            $this->assertDatabaseHas('assistant_message_outbox', ['kind' => 'reply', 'state' => 'suppressed', 'payload' => null]);
            $this->assertDatabaseHas('assistant_charge_attempts', ['state' => 'failed', 'reserved' => 3, 'charged' => 0]);
            $this->assertDatabaseHas('assistant_platform', ['held' => 0, 'settled' => 1]);
            $this->assertDatabaseHas('assistant_entitlements', ['company_id' => $this->company->id, 'held' => 0, 'settled' => 1]);
            $this->assertDatabaseCount('money_transfers', 0);
            $this->assertDatabaseCount('assistant_delivery_intents', 0);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }
}
