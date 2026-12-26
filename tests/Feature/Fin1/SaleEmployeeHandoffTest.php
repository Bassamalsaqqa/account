<?php

declare(strict_types=1);

namespace Tests\Feature\Fin1;

use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\InventoryBalance;
use App\Models\SalesInvoice;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class SaleEmployeeHandoffTest extends Phase5ETestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAndPostPurchase();
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $this->customer = Customer::create([
            'company_id' => $this->company->id, 'name_ar' => 'المحل', 'name_en' => 'Shop',
            'default_currency_code' => 'ILS', 'status' => 'active', 'created_by' => $this->owner->id,
        ]);
    }

    private function employee(): User
    {
        return $this->customActor([
            'sales.invoice.view', 'sales.invoice.create', 'sales.invoice.edit_draft', 'sales.invoice.post',
            'customers.view', 'money.receipt.create', 'money.receipt.allocate',
        ]);
    }

    /** @return Testable<InvoiceForm> */
    private function paidSale(): Testable
    {
        return Livewire::test(InvoiceForm::class)
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('customer_id', $this->customer->id)
            ->set('warehouse_id', $this->warehouse->id)
            ->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $this->ilsCashAccount->id)
            ->assertSetStrict('settlement.amount', '42.50')->assertHasNoErrors();
    }

    public function test_next_employee_must_start_a_new_sale(): void
    {
        $this->activate($this->employee());
        $sale = $this->paidSale();

        $next = $this->employee();
        $this->activate($next);
        $sale->call('saveAndConfirm')->assertForbidden();
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('command_receipts', 0);
        $this->assertNoSaleEffects();

        $this->paidSale()->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect();
        $this->assertOnePaidSaleBy($next);
    }

    public function test_next_employee_cannot_save_the_previous_employees_cart_as_a_draft(): void
    {
        $this->activate($this->employee());
        $sale = $this->paidSale();

        $this->activate($this->employee());
        $sale->call('saveDraft')->assertForbidden();
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('command_receipts', 0);
        $this->assertNoSaleEffects();
    }

    public function test_staff_change_during_review_leaves_the_original_draft_unposted(): void
    {
        $first = $this->employee();
        $this->activate($first);
        $sale = $this->paidSale()->call('save', true)->assertSet('showPreview', true);

        $this->activate($this->employee());
        $sale->call('confirmPost')->assertForbidden();
        $draft = SalesInvoice::sole();
        $this->assertSame($first->id, $draft->created_by);
        $this->assertTrue($draft->isDraft());
        $this->assertNull($draft->invoice_number);
        $this->assertNoSaleEffects();
    }

    public function test_initiating_employee_can_complete_the_reviewed_sale(): void
    {
        $first = $this->employee();
        $this->activate($first);
        $this->paidSale()->call('save', true)->assertSet('showPreview', true)
            ->call('confirmPost')->assertHasNoErrors()->assertRedirect();
        $this->assertOnePaidSaleBy($first);
    }

    private function assertNoSaleEffects(): void
    {
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        // Only the purchase that supplied the ten units is posted.
        $this->assertDatabaseCount('posting_batches', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame('10.000000', InventoryBalance::sole()->quantity_base);
    }

    private function assertOnePaidSaleBy(User $employee): void
    {
        $invoice = SalesInvoice::sole();
        $this->assertTrue($invoice->isPosted());
        $this->assertSame($employee->id, $invoice->created_by);
        $this->assertSame($employee->id, $invoice->posted_by);
        $this->assertSame('42.500000', $invoice->grand_total_currency);
        $this->assertSame('0.000000', (string) $invoice->calculateOutstanding());

        $payment = CustomerPayment::sole();
        $this->assertSame($employee->id, $payment->created_by);
        $this->assertSame('42.500000', $payment->amount);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('posting_batches', 3);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertSame('9.000000', InventoryBalance::sole()->quantity_base);
    }
}
