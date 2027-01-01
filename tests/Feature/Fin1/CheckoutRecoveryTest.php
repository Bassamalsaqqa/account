<?php

declare(strict_types=1);

namespace Tests\Feature\Fin1;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\Customer;
use App\Models\CustomerPayment;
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

    /** @return list<array{string, string, bool}> */
    public static function paymentBatches(): array
    {
        return [
            ['full', '75.00', false], ['full', '75.00', true],
            ['full', '100.00', false], ['full', '100.00', true],
            ['partial', '75.00', false], ['partial', '75.00', true],
            ['full', '', false], ['full', '', true],
        ];
    }

    #[DataProvider('paymentBatches')]
    public function test_manual_tender_wins_in_either_update_order(string $mode, string $amount, bool $amountFirst): void
    {
        $invoice = $this->draft();
        $other = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'محل الندى',
            'name_en' => 'Al Nada', 'created_by' => $this->owner->id]);
        $batch = $mode === 'partial' ? ['settlement.mode' => $mode] : ['customer_id' => $other->id];
        $batch['settlement.amount'] = $amount;
        $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->assertSetStrict('settlement.amount', '85.00');
        $form->update([], $amountFirst ? array_reverse($batch, true) : $batch)
            ->assertSetStrict('settlement.amount', $amount)
            ->assertSetStrict('automaticPaymentAmount', false);
        if ($mode === 'partial') {
            $form->assertSetStrict('prospectiveRemainingBalance', '10.00')
                ->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true)
                ->assertSetStrict('previewData.settlement.received_amount', '75.000000');
        } else {
            $form->call('saveAndConfirm')->assertHasErrors($amount === '100.00' ? 'cashExcess' : 'settlement.amount')
                ->assertSetStrict('settlement.amount', $amount);
        }
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_customer_selection_preserves_an_entered_foreign_check_and_empty_manual_cash(): void
    {
        $other = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'محل الندى',
            'default_currency_code' => 'ILS', 'created_by' => $this->owner->id]);
        $invoice = $this->draft();
        $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->set('settlement.mode', 'full')->set('settlement.amount', '')
            ->set('customer_id', $other->id)
            ->assertSetStrict('settlement.amount', '')->assertSetStrict('automaticPaymentAmount', false)
            ->set('settlement.payment_method', 'check')->set('settlement.currency_code', 'USD')
            ->set('settlement.exchange_rate', '3.4')->set('settlement.amount', '25.00')
            ->set('settlement.payment_currency_amount', '25.00')
            ->set('settlement.check_number', 'SYNTHETIC-USD')->set('settlement.bank_name', 'Bank')
            ->set('customer_id', $this->customer->id)
            ->assertSetStrict('settlement.currency_code', 'USD')
            ->assertSetStrict('settlement.amount', '25.00')->assertSetStrict('settlement.exchange_rate', '3.4')
            ->assertSetStrict('settlement.payment_currency_amount', '25.00')
            ->assertSetStrict('settlement.check_number', 'SYNTHETIC-USD')
            ->assertSetStrict('settlement.bank_name', 'Bank');
        $form->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true)
            ->call('confirmPost')->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertDatabaseHas('customer_payments', ['currency_code' => 'USD', 'amount' => '25.000000',
            'customer_id' => $this->customer->id, 'payment_method' => 'check']);
        $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $invoice->id, 'allocated_amount' => '85.000000']);
    }

    public function test_explicit_bank_in_a_batch_receives_the_payment_in_either_update_order(): void
    {
        $bank = fn (string $name) => app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'name_ar' => $name, 'currency_code' => 'ILS',
        ]);
        $default = $bank('البنك الأول');
        $chosen = $bank('البنك الثاني');
        $batch = ['settlement.payment_method' => 'bank_transfer', 'settlement.money_account_id' => (string) $chosen->id,
            'settlement.amount' => '85.00'];
        foreach ([$batch, array_reverse($batch, true)] as $updates) {
            $invoice = $this->draft();
            Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
                ->set('settlement.mode', 'full')->update([], $updates)
                ->assertSetStrict('settlement.money_account_id', (string) $chosen->id)
                ->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true)
                ->call('confirmPost')->assertRedirect(route('invoices.show', $invoice->public_id));
            $this->assertDatabaseHas('customer_payment_allocations', ['sales_invoice_id' => $invoice->id, 'allocated_amount' => '85.000000']);
        }
        $this->assertDatabaseMissing('customer_payments', ['money_account_id' => $default->id]);
        $this->assertSame(2, CustomerPayment::where('money_account_id', $chosen->id)->where('amount', '85')->count());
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
            ['en', 'change', '85.000000', '0.000000'],
            ['ar', 'credit', '100.000000', '15.000000'],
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
        $form->set('cashExcess', $choice)->assertSee(__('commands.preview_title'))
            ->call('saveAndConfirm', true)->assertHasNoErrors()->assertSet('showPreview', true)
            ->assertSee(__('fin1.'.($choice === 'change' ? 'return_change' : 'customer_credit')))
            ->assertDontSee(__('fin1.'.($choice === 'change' ? 'customer_credit' : 'return_change')))
            ->assertSee('100.00 ILS')->assertSee('15.00 ILS')->assertDontSee(__('fin1.exchange_rate'))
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

    public function test_zero_rounded_discount_intent_is_part_of_the_draft_revision(): void
    {
        $invoice = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'issue_date' => now($this->company->timezone)->toDateString(),
            'lines' => [['item_description' => 'One', 'quantity' => '1', 'unit_price' => '0.01']],
        ]);
        $first = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id]);
        Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->call('toggleDiscountControl')->set('discount_type', 'percent')->set('discount_value', '40')
            ->call('saveDraft')->assertHasNoErrors()->assertRedirect();
        $saved = $invoice->fresh();
        $this->assertSame('percent', $saved->discount_type);
        $this->assertSame('0.010000', $saved->grand_total_currency);
        $first->set('lines.0.unit_price', '100.00')->call('recalculate')->assertSetStrict('previewGrandTotal', '100.00')
            ->call('saveAndConfirm')->assertSetStrict('draftConflict', true)->assertNoRedirect();
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertSame('0.010000', $invoice->fresh()->grand_total_currency);
    }

    public function test_noncanonical_currency_cannot_turn_tender_into_credit(): void
    {
        Livewire::test(InvoiceForm::class)
            ->set('customer_id', $this->customer->id)
            ->set('currency_code', 'ils')->set('exchange_rate', '1')
            ->set('lines.0.item_description', 'Sale')->set('lines.0.unit_price', '85.00')
            ->set('settlement.mode', 'full')
            ->set('settlement.amount', '100.00')->set('settlement.payment_currency_amount', '85.00')
            ->call('saveAndConfirm')->assertHasErrors('currency_code');
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_invalid_quantity_invalidates_both_automatic_tender_and_manual_change_decision(): void
    {
        $invoice = $this->draft();
        foreach (['bank_transfer', 'cash'] as $method) {
            $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
                ->set('settlement.payment_method', $method)->set('settlement.mode', 'full')
                ->assertSetStrict('settlement.amount', '85.00');
            if ($method === 'cash') {
                $form->set('settlement.amount', '100.00')->set('cashExcess', 'change');
            }
            $form->set('lines.0.quantity', '000000000000001')->call('recalculate')
                ->assertSet('documentTotalsValid', false)->assertSetStrict('cashExcess', '')
                ->assertSetStrict('settlement.amount', $method === 'cash' ? '100.00' : '')
                ->call('saveAndConfirm')->assertHasErrors('lines.0.quantity')->assertSet('showPreview', false);
            $this->assertTrue($invoice->fresh()->isDraft());
            $this->assertDatabaseCount('customer_payments', 0);
            $form->set('lines.0.quantity', '1')->call('recalculate')->assertSet('documentTotalsValid', true)
                ->assertSetStrict('settlement.amount', $method === 'cash' ? '100.00' : '42.50')
                ->assertSetStrict('cashExcess', '');
        }
    }
}
