<?php

declare(strict_types=1);

namespace Tests\Feature\Fin1;

use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\Customer;
use App\Models\SalesInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

final class CheckoutRecoveryTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesFixtures();
    }

    private function draft(): SalesInvoice
    {
        return app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'issue_date' => now($this->company->timezone)->toDateString(),
            'due_date' => null,
            'lines' => [['item_description' => 'Two units', 'quantity' => '2', 'unit_price' => '42.50']],
        ]);
    }

    public function test_an_automatic_receipt_follows_the_next_cart_but_a_manual_amount_is_not_rewritten(): void
    {
        $invoice = $this->draft();
        $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->assertSetStrict('settlement.amount', '85.00')
            ->call('removeLine', 0)->assertSet('documentTotalsValid', false)
            ->assertSetStrict('settlement.amount', '')
            ->call('addLine', true)->set('lines.0.item_description', 'Replacement')
            ->set('lines.0.unit_price', '20')->call('recalculate')
            ->assertSetStrict('settlement.amount', '20.00');
        $form->set('settlement.amount', '100.00')->set('lines.0.unit_price', '100.00')->call('recalculate')
            ->set('lines.0.unit_price', '36.50')->call('recalculate')
            ->assertSetStrict('settlement.amount', '100.00');
    }

    public function test_blank_due_date_survives_edit_and_save(): void
    {
        $invoice = $this->draft();
        Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->assertSetStrict('due_date', '')->call('saveDraft')->assertHasNoErrors()
            ->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertNull($invoice->fresh()->due_date);
    }

    public function test_a_payment_retry_cannot_post_the_party_or_lines_saved_in_a_second_editor(): void
    {
        $invoice = $this->draft();
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'المحل الثاني',
            'name_en' => 'Another shop', 'created_by' => $this->owner->id]);
        $first = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->set('settlement.amount', '')
            ->call('saveAndConfirm')->assertHasErrors('settlement.amount');
        Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('customer_id', $customer->id)->set('lines.0.item_description', 'Changed elsewhere')
            ->call('saveDraft')->assertHasNoErrors()->assertRedirect();
        $first->set('settlement.amount', '85.00')->call('saveAndConfirm')->assertNoRedirect()
            ->assertSet('showPreview', false)->assertSet('customer_id', $this->customer->id)
            ->assertSee(__('sales.draft_changed_elsewhere'));
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertSame($customer->id, $invoice->fresh()->customer_id);
        $this->assertSame('Changed elsewhere', $invoice->lines()->sole()->item_description);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    /** @return list<array{string, string, string, string}> */
    public static function cashChoices(): array
    {
        return [
            ['ar', 'change', '85.000000', '0.000000'],
            ['en', 'credit', '100.000000', '15.000000'],
        ];
    }

    #[DataProvider('cashChoices')]
    public function test_tender_requires_an_explicit_change_or_credit_decision(string $locale, string $choice, string $receipt, string $credit): void
    {
        app()->setLocale($locale);
        $invoice = $this->draft();
        $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->set('settlement.amount', '100.00')
            ->assertSee('15.00 ILS')->assertSee(__('sales.give_change'))
            ->call('saveAndConfirm')->assertHasErrors('cashExcess')
            ->assertSetStrict('settlement.amount', '100.00');
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
        $form->set('cashExcess', $choice)->call('save', true)->assertHasNoErrors()
            ->assertSetStrict('previewData.settlement.received_amount', $receipt)
            ->assertSetStrict('previewData.settlement.unallocated_payment_amount', $credit)
            ->assertSetStrict('previewData.settlement.invoice_amount', '85.000000')
            ->call('confirmPost')->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertDatabaseCount('customer_payments', 1);
        $this->assertDatabaseHas('customer_payments', ['customer_id' => $this->customer->id, 'amount' => $receipt, 'currency_code' => 'ILS']);
        $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $invoice->id, 'allocated_amount' => '85.000000']);
        $this->assertTrue($invoice->fresh()->calculateOutstanding()->isZero());
    }

    public function test_cash_choice_expires_on_cart_or_payment_change_and_is_not_used_for_another_currency(): void
    {
        $form = Livewire::test(InvoiceForm::class, ['publicId' => $this->draft()->public_id])
            ->set('settlement.mode', 'full')->set('settlement.amount', '100.00')->set('cashExcess', 'credit')
            ->set('lines.0.quantity', '1')->call('recalculate')
            ->assertSetStrict('cashExcess', '')->assertSee('57.50 ILS')
            ->set('cashExcess', 'change')->set('settlement.amount', '90.00')
            ->assertSetStrict('cashExcess', '')->assertSee('47.50 ILS')
            ->set('cashExcess', 'change')->call('save', true)->assertSet('showPreview', true);
        $form->set('cashExcess', 'credit')->assertSet('showPreview', false)
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->assertSetStrict('cashExcess', '')->assertSetStrict('settlement.amount', '')
            ->assertDontSee(__('sales.give_change'));
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_padding_a_valid_cash_amount_cannot_bypass_the_explicit_choice(): void
    {
        $invoice = $this->draft();
        Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->set('settlement.amount', '0000000000000000100.00')
            ->call('saveAndConfirm')->assertHasErrors('cashExcess')
            ->assertSee('15.00 ILS');
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
    }
}
