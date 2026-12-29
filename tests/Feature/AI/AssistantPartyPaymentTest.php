<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Workflows\PartyPayment;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantPartyPaymentTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private const RECEIVE = 'Receive 50 ILS cash from customer "Al Nada Books" into "Drawer" today unallocated';

    private function identity(): AssistantIdentity
    {
        $this->assistantSaleFixture();
        $this->cash->update(['name_en' => 'Drawer', 'name_ar' => 'الصندوق']);
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());

        return AssistantIdentity::http(request());
    }

    public function test_explicit_cash_direction_and_unallocated_amount_in_both_languages(): void
    {
        $who = $this->identity();
        Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper', 'name_ar' => 'الورق',
            'status' => 'active', 'created_by' => $this->owner->id]);
        $service = app(PartyPayment::class);
        foreach ([
            self::RECEIVE => 'in',
            'قبضت ٥٠ شيكل نقدا من العميل "الندى" في "الصندوق" اليوم على الحساب' => 'in',
            'Pay 50 ILS cash to supplier "Paper" from "Drawer" today unallocated' => 'out',
            'دفعت ٥٠ شيكل نقدا للمورد "الورق" من "الصندوق" اليوم على الحساب' => 'out',
        ] as $text => $direction) {
            $quote = $service->prepare($who, $text);
            $this->assertSame($direction === 'in' ? 'customer.receipt' : 'vendor.payment', $quote['kind']);
            $this->assertSame($direction, $quote['terms']['direction']);
            $this->assertSame('50.00', $quote['terms']['unallocated']);
            $this->assertSame([], $quote['terms']['allocations']);
        }
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('vendor_payments', 0);
    }

    public function test_receipt_and_payment_labels_need_current_party_and_cash_visibility(): void
    {
        $who = $this->identity();
        $service = app(PartyPayment::class);
        foreach ([
            'customer.receipt' => ['customers.view', 'money.receipt.view', 'money.receipt.create'],
            'vendor.payment' => ['vendors.view', 'purchasing.cost.view', 'money.vendor_payment.create'],
        ] as $kind => $grants) {
            foreach ([false, true] as $recovery) {
                self::assertSame([$kind], $service->available($who, [...$grants, 'money.cash.view'], $recovery));
                self::assertSame([], $service->available($who, $grants, $recovery));
                self::assertSame([], $service->available($who, [...array_slice($grants, 1), 'money.cash.view'], $recovery));
            }
        }
    }

    public function test_fresh_invoice_evidence_and_canonical_document_identity(): void
    {
        $who = $this->identity();
        $service = app(PartyPayment::class);
        $text = 'قبضت 50.00 شيكل نقدا من العميل "الندى" في "الصندوق" اليوم لفاتورة "INV-1032"';
        $quote = $service->prepare($who, $text);
        $key = 'assistant-work:32a5e041-9e3d-40a2-89ab-137aa7788b27';
        $payment = app(PostCustomerPaymentAction::class)->execute($who->company, $who->actor,
            $quote['private']['command'] + ['idempotency_key' => $key]);
        $document = ['id' => $payment->public_id, 'number' => $payment->payment_number];
        $service->verify($who, $quote['kind'], $quote['terms'], $document, $key);
        $fresh = $service->prepare($who, $text);
        $this->assertSame('94.00', $fresh['terms']['allocations'][0]['outstanding']);
        $this->assertNotSame($quote, $fresh);
        $document['number'] .= '-different';
        $this->expectException(InvalidArgumentException::class);
        $service->verify($who, $quote['kind'], $quote['terms'], $document, $key);
    }

    public function test_invoice_evidence_and_unsafe_or_incomplete_instructions(): void
    {
        $who = $this->identity();
        $service = app(PartyPayment::class);
        $text = str_replace('unallocated', 'invoice "INV-1032"', self::RECEIVE);
        $terms = $service->prepare($who, $text)['terms'];
        $this->assertSame('144.00', $terms['allocations'][0]['outstanding']);
        $this->assertSame($this->priorInvoice->public_id, $terms['allocations'][0]['id']);
        $this->assertSame('0.00', $terms['unallocated']);
        $this->assertNull($service->prepare($who, 'Sales report'));
        $this->assertSame([], $service->available($who, ['money.vendor_payment.create']));
        foreach (['50' => '-50', '50 ILS' => '50.001 ILS', 'customer' => 'supplier',
            'today' => 'tomorrow', 'Drawer' => 'Unknown', 'unallocated' => '', 'cash' => 'bank'] as $from => $to) {
            try {
                $service->prepare($who, str_replace((string) $from, $to, self::RECEIVE));
                $this->fail('Unsafe payment accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $service->prepare($who, str_replace('50', '145', $text));
    }
}
