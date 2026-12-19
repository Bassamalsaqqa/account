<?php

declare(strict_types=1);

namespace Tests\Feature\ProductExperience;

use App\Livewire\Pages\Purchasing\PaymentForm as SupplierPayment;
use App\Livewire\Pages\Sales\PaymentForm as CustomerReceipt;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Models\VendorPayment;
use App\Models\VendorPaymentAllocation;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase6\Phase6TestCase;

final class ManualPaymentAllocationTest extends Phase6TestCase
{
    public static function sides(): array
    {
        return ['customer' => [true], 'supplier' => [false]];
    }

    #[DataProvider('sides')]
    public function test_source_summary_survives_partial_input_and_invalid_manual_amounts(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $form->set('money_account_id', $this->usdCashAccount->id)
            ->assertSee(__('money.payment_both_amounts'))->assertDontSeeHtml('wire:click="autoAllocate"')
            ->set('amount', '10')->set('exchange_rate', '3.50')
            ->set('allocations.0.allocated_amount', '')->call('recalculateAllocations')
            ->assertHasNoErrors()->assertSet('unallocatedAmount', '10.00')
            ->set('allocations.0.allocated_amount', '1.2.3')->call('save')
            ->assertHasErrors('allocations.0.allocated_amount')->assertSee(__('money.unavailable'));
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 0);
    }

    #[DataProvider('sides')]
    public function test_document_payment_in_another_currency_keeps_both_manual_amounts_on_account_change(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $form->set('money_account_id', $this->usdCashAccount->id)
            ->assertSet('amount', '')->assertSet('amountClearedForCurrency', true)
            ->set('amount', '12.40')->set('exchange_rate', '3.55')
            ->set('allocations.0.allocated_amount', '43.92')->set('allocations.0.payment_currency_amount', '12.20')
            ->set('money_account_id', $this->usdBankAccount->id)
            ->assertSet('currency_code', 'USD')->assertSet('amount', '12.40')->assertSet('exchange_rate', '')
            ->assertSet('allocations.0.allocated_amount', '43.92')->assertSet('allocations.0.payment_currency_amount', '12.20')
            ->set('amount', '12.50')->set('amount', '12.40')
            ->assertSet('allocations.0.allocated_amount', '43.92')->assertSet('allocations.0.payment_currency_amount', '12.20')
            ->call('save')->assertHasErrors('exchange_rate');
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 0);
        $form->set('exchange_rate', '3.60')->call('save')->assertHasNoErrors();
        $payment = $customer ? CustomerPayment::sole() : VendorPayment::sole();
        $allocation = $customer ? CustomerPaymentAllocation::sole() : VendorPaymentAllocation::sole();
        $this->assertSame($document->id, $allocation->getAttribute($customer ? 'sales_invoice_id' : 'purchase_id'));
        $this->assertSame($this->usdBankAccount->id, $payment->money_account_id);
        $this->assertSame('12.400000', $payment->amount);
        $this->assertSame('43.920000', $allocation->allocated_amount);
        $this->assertSame('12.200000', $allocation->payment_currency_amount);
    }

    #[DataProvider('sides')]
    public function test_switching_same_currency_accounts_preserves_edited_allocation_and_requires_fresh_fx(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice() : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $page = $customer
            ? Livewire::test(CustomerReceipt::class, ['customer_id' => $document->customer_id])
            : Livewire::test(SupplierPayment::class, ['vendor_id' => $document->vendor_id]);
        $field = $customer ? 'sales_invoice_id' : 'purchase_id';
        $page->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '40.52')->set('exchange_rate', '3.65')->set('allocations.0.allocated_amount', '37.21')
            ->set('money_account_id', $this->usdBankAccount->id)
            ->assertSet('currency_code', 'USD')->assertSet('payment_method', 'bank_transfer')
            ->assertSet('amount', '40.52')->assertSet('exchange_rate', '')
            ->assertSet('allocations.0.'.$field, $document->id)
            ->assertSet('allocations.0.allocated_amount', '37.21')
            ->assertSet('allocations.0.preview_fx', null)
            ->call('save')->assertHasErrors(['exchange_rate' => 'required']);
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 0);
        $page->set('exchange_rate', '3.60')->call('save')->assertHasNoErrors();
        $payment = $customer ? CustomerPayment::sole() : VendorPayment::sole();
        $allocation = $customer ? CustomerPaymentAllocation::sole() : VendorPaymentAllocation::sole();
        $this->assertSame($document->id, $allocation->getAttribute($field));
        $this->assertSame($this->usdBankAccount->id, $payment->money_account_id);
        $this->assertSame('40.520000', $payment->amount);
        $this->assertSame('37.210000', $allocation->allocated_amount);
        $this->assertSame('37.210000', $allocation->payment_currency_amount);
    }
}
