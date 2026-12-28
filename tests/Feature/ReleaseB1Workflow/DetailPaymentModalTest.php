<?php

declare(strict_types=1);

namespace Tests\Feature\ReleaseB1Workflow;

use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Livewire\Pages\Purchasing\PaymentForm as VendorPaymentForm;
use App\Livewire\Pages\Purchasing\PurchaseDetail;
use App\Livewire\Pages\Sales\InvoiceDetail;
use App\Livewire\Pages\Sales\PaymentForm as SalesPaymentForm;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\VendorPayment;
use Brick\Math\BigDecimal;
use Livewire\Livewire;
use Tests\Feature\Phase5E\Phase5ETestCase;

class DetailPaymentModalTest extends Phase5ETestCase
{
    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الدفع المباشر',
            'name_en' => 'Direct Payment Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);
    }

    private function createAndPostInvoice(string $unitPrice = '100.00'): SalesInvoice
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'issue_date' => '2026-10-15',
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'lines' => [
                ['item_description' => 'خدمات اختبارية', 'quantity' => '1', 'unit_price' => $unitPrice],
            ],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    public function test_invoice_detail_reuses_payment_dialog_keeps_fallback_link_and_refreshes_summary_in_place(): void
    {
        $this->activate($this->owner);
        $invoice = $this->createAndPostInvoice('100.00');
        $fallbackHref = route('payments.create', [
            'customer_id' => $invoice->customer_id,
            'invoice_id' => $invoice->id,
        ]);

        $detail = Livewire::test(InvoiceDetail::class, ['publicId' => $invoice->public_id])
            ->assertOk()
            ->assertSeeHtml('id="invoice-detail-pay-button"')
            ->assertSeeHtml('href="'.e($fallbackHref).'"')
            ->assertDontSeeHtml('id="modal-payment-title"');

        // Closing without saving keeps balances untouched and closes the dialog.
        $detail->set('showPaymentModal', true)
            ->assertSet('showPaymentModal', true)
            ->assertSeeHtml('id="modal-payment-title"')
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-modal="true"')
            ->assertSeeHtml('aria-labelledby="modal-payment-title"')
            // Leave room for date and language side by side at 390px, with scrolling on shorter screens.
            ->assertSeeHtml('rounded-card p-3 sm:p-6 w-full max-w-2xl')
            ->assertSeeHtml('max-h-[90dvh] overflow-y-auto')
            ->assertSeeHtml('closePaymentModal');

        $detail->dispatch('close-payment-modal')
            ->assertSet('showPaymentModal', false)
            ->assertDontSeeHtml('id="modal-payment-title"');
        $this->assertSame(0, CustomerPayment::count());

        // Partial canonical payment through modal PaymentForm stays on document and refreshes summary + allocations.
        $detail->set('showPaymentModal', true)->assertSet('showPaymentModal', true);

        Livewire::test(SalesPaymentForm::class, ['invoice_id' => $invoice->id, 'isModal' => true])
            ->assertSet('sourceInvoiceId', $invoice->id)
            ->set('amount', '40.00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('payment-recorded')
            ->assertDispatched('close-payment-modal');

        $payment = CustomerPayment::where('company_id', $this->company->id)->latest('id')->firstOrFail();

        $detail->dispatch('close-payment-modal')
            ->assertNoRedirect()
            ->assertSet('showPaymentModal', false)
            ->assertDontSeeHtml('id="modal-payment-title"')
            ->assertViewHas('paymentStatus', SalesInvoice::PAYMENT_STATUS_PARTIALLY_PAID)
            ->assertSee(__('sales.partially_paid'))
            ->assertSee('40.00')
            ->assertSee('60.00')
            ->assertSee($payment->payment_number)
            ->assertSeeHtml('id="payment-summary"')
            ->assertSeeHtml('id="invoice-detail-pay-button"');

        $this->assertTrue(BigDecimal::of((string) $detail->viewData('paidAmount'))->isEqualTo(BigDecimal::of('40')));
        $this->assertTrue(BigDecimal::of((string) $detail->viewData('outstanding'))->isEqualTo(BigDecimal::of('60')));

        // Final payment settles invoice, hides pay CTA, and rejects reopening modal.
        $detail->set('showPaymentModal', true)->assertSet('showPaymentModal', true);

        Livewire::test(SalesPaymentForm::class, ['invoice_id' => $invoice->id, 'isModal' => true])
            ->set('amount', '60.00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('payment-recorded');

        $detail->dispatch('close-payment-modal')
            ->assertNoRedirect()
            ->assertSet('showPaymentModal', false)
            ->assertViewHas('paymentStatus', SalesInvoice::PAYMENT_STATUS_PAID)
            ->assertSee(__('sales.paid'))
            ->assertDontSeeHtml('id="invoice-detail-pay-button"');

        $this->assertTrue(BigDecimal::of((string) $detail->viewData('outstanding'))->isZero());

        $detail->set('showPaymentModal', true)
            ->assertDontSeeHtml('id="modal-payment-title"');
    }

    public function test_purchase_detail_reuses_payment_dialog_keeps_fallback_link_and_refreshes_summary_in_place(): void
    {
        $this->activate($this->owner);
        $purchase = $this->createAndPostPurchase([
            'currency_code' => 'ILS',
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00'],
            ],
        ]);
        $fallbackHref = route('vendor-payments.create', ['purchase_id' => $purchase->id]);

        $detail = Livewire::test(PurchaseDetail::class, ['publicId' => $purchase->public_id])
            ->assertOk()
            ->assertSeeHtml('id="purchase-detail-pay-button"')
            ->assertSeeHtml('href="'.e($fallbackHref).'"')
            ->assertDontSeeHtml('id="modal-vendor-payment-title"');

        $detail->set('showPaymentModal', true)
            ->assertSet('showPaymentModal', true)
            ->assertSeeHtml('id="modal-vendor-payment-title"')
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-modal="true"')
            ->assertSeeHtml('aria-labelledby="modal-vendor-payment-title"')
            ->assertSeeHtml('rounded-card p-4 sm:p-5 w-full max-w-2xl')
            ->assertSeeHtml('closePaymentModal');

        $detail->dispatch('close-payment-modal')
            ->assertSet('showPaymentModal', false)
            ->assertDontSeeHtml('id="modal-vendor-payment-title"');
        $this->assertSame(0, VendorPayment::count());

        // Partial vendor payment stays on purchase detail and refreshes payable position.
        $detail->set('showPaymentModal', true)->assertSet('showPaymentModal', true);

        Livewire::test(VendorPaymentForm::class, ['purchase_id' => $purchase->id, 'isModal' => true])
            ->assertSet('sourcePurchaseId', $purchase->id)
            ->set('amount', '40.00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('vendor-payment-recorded')
            ->assertDispatched('close-payment-modal');

        $detail->dispatch('close-payment-modal')
            ->assertNoRedirect()
            ->assertSet('showPaymentModal', false)
            ->assertDontSeeHtml('id="modal-vendor-payment-title"')
            ->assertSee(__('purchasing.partially_paid'))
            ->assertSee('40.00')
            ->assertSee('60.00')
            ->assertSeeHtml('id="payment-summary"')
            ->assertSeeHtml('id="purchase-detail-pay-button"');

        // Final vendor payment settles purchase, hides pay CTA, and rejects reopening modal.
        $detail->set('showPaymentModal', true)->assertSet('showPaymentModal', true);

        Livewire::test(VendorPaymentForm::class, ['purchase_id' => $purchase->id, 'isModal' => true])
            ->set('amount', '60.00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('vendor-payment-recorded');

        $detail->dispatch('close-payment-modal')
            ->assertNoRedirect()
            ->assertSet('showPaymentModal', false)
            ->assertSee(__('purchasing.settled'))
            ->assertDontSeeHtml('id="purchase-detail-pay-button"');

        $detail->set('showPaymentModal', true)
            ->assertDontSeeHtml('id="modal-vendor-payment-title"');
    }

    public function test_edited_vendor_retry_preserves_the_recorded_payment_and_key(): void
    {
        $this->activate($this->owner);
        $purchase = $this->createAndPostPurchase([
            'currency_code' => 'ILS',
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10.00'],
            ],
        ]);
        $form = Livewire::test(VendorPaymentForm::class, ['purchase_id' => $purchase->id, 'isModal' => true]);
        $key = $form->get('idempotency_key');
        $form->set('amount', '40.00')->call('save')->assertHasNoErrors();

        $form->set('amount', '35.00')->call('save')
            ->assertHasErrors('amount')
            ->assertSee(__('money.payment_retry_conflict'))
            ->assertSet('idempotency_key', $key)
            ->assertNotDispatched('close-payment-modal')
            ->assertNotDispatched('vendor-payment-recorded');
        $payment = VendorPayment::where('company_id', $this->company->id)->sole();
        $this->assertSame($key, $payment->idempotency_key);
        $this->assertTrue(BigDecimal::of($payment->amount)->isEqualTo('40.00'));
    }

    public function test_requesting_the_dialog_cannot_grant_payment_or_cost_access(): void
    {
        $invoice = $this->createAndPostInvoice();
        $purchase = $this->createAndPostPurchase();
        $actor = $this->customActor(['sales.invoice.view', 'money.receipt.create', 'purchasing.purchase.view', 'money.vendor_payment.create']);
        $this->activate($actor);
        Livewire::actingAs($actor)->test(InvoiceDetail::class, ['publicId' => $invoice->public_id])
            ->set('showPaymentModal', true)->assertOk()->assertSet('showPaymentModal', false)->assertDontSeeHtml('id="modal-payment-title"');
        Livewire::actingAs($actor)->test(PurchaseDetail::class, ['publicId' => $purchase->public_id])
            ->set('showPaymentModal', true)->assertOk()->assertSet('showPaymentModal', false)->assertDontSeeHtml('id="modal-vendor-payment-title"');
    }

    public function test_account_currency_change_clears_document_amount_and_cannot_fill_another_balance(): void
    {
        $invoice = $this->createAndPostInvoice();
        $purchase = $this->createAndPostPurchase();
        foreach ([
            [SalesPaymentForm::class, ['invoice_id' => $invoice->id]],
            [VendorPaymentForm::class, ['purchase_id' => $purchase->id]],
        ] as [$form, $params]) {
            Livewire::test($form, $params)
                ->assertSet('currency_code', 'ILS')
                ->set('amount', '12.00')
                ->set('money_account_id', $this->usdCashAccount->id)
                ->assertSet('currency_code', 'USD')
                ->assertSet('amount', '')
                ->call('useFullBalance')
                ->assertHasErrors('amount')
                ->assertSet('amount', '');
        }
    }

    public function test_receipt_precision_failure_keeps_document_unpaid(): void
    {
        $invoice = $this->createAndPostInvoice();
        Livewire::test(SalesPaymentForm::class, ['invoice_id' => $invoice->id, 'isModal' => true])
            ->set('amount', '12.345')->call('save')->assertHasErrors('amount')
            ->assertNotDispatched('payment-recorded');
        $this->assertSame(0, CustomerPayment::count());
        $this->assertTrue($invoice->fresh()->calculateOutstanding()->isEqualTo('100'));
    }
}
