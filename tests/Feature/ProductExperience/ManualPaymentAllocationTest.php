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
