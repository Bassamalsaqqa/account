<?php

declare(strict_types=1);

namespace Tests\Feature\ProductExperience;

use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Actions\Sales\UpdateDocumentSequenceAction;
use App\Livewire\Pages\Purchasing\PaymentDetail as SupplierPaymentDetail;
use App\Livewire\Pages\Purchasing\PaymentForm as SupplierPayment;
use App\Livewire\Pages\Purchasing\PurchaseDetail;
use App\Livewire\Pages\Sales\InvoiceDetail;
use App\Livewire\Pages\Sales\PaymentDetail as CustomerReceiptDetail;
use App\Livewire\Pages\Sales\PaymentForm as CustomerReceipt;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Models\DocumentSequence;
use App\Models\MoneyAccount;
use App\Models\VendorPayment;
use App\Models\VendorPaymentAllocation;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase6\Phase6TestCase;

final class ManualPaymentAllocationTest extends Phase6TestCase
{
    /** @return array<string, array{bool}> */
    public static function sides(): array
    {
        return ['customer' => [true], 'supplier' => [false]];
    }

    #[DataProvider('sides')]
    public function test_linked_summary_is_before_dates_and_payment_actions_are_scoped_to_the_page_or_dialog(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $sequence = DocumentSequence::query()->where('company_id', $this->company->id)
            ->where('document_type', $customer ? DocumentSequence::TYPE_SALES_INVOICE : DocumentSequence::TYPE_PURCHASE)
            ->sole();
        app(UpdateDocumentSequenceAction::class)->execute($this->company, $this->owner, $sequence->id, [
            'prefix' => '42', 'padding' => 4, 'reset_policy' => 'yearly',
        ]);
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $number = $customer ? $document->invoice_number : $document->purchase_number;
        $this->assertStringStartsWith('42-', $number);
        $form = $customer ? CustomerReceipt::class : SupplierPayment::class;
        $params = [$customer ? 'invoice_id' : 'purchase_id' => $document->id];

        foreach (['ar', 'en'] as $locale) {
            $this->withSession(['locale' => $locale]);
            foreach ([$params, [], $params + ['isModal' => true]] as $state) {
                $page = Livewire::test($form, $state)->assertOk();
                $html = $page->html(false);
                $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
                $modal = $state['isModal'] ?? false;
                $this->assertCount($modal ? 0 : 1, $dom->querySelectorAll('[data-mobile-actions]'));
                $this->assertCount($modal ? 1 : 0, $dom->querySelectorAll('.payment-dialog-actions'));
                $this->assertCount(1, $dom->querySelectorAll('[type="submit"]'));
                $actions = $modal
                    ? 'form > .payment-dialog-actions'
                    : 'form > [data-mobile-actions].mobile-form-actions.sticky[class~="lg:static"]';
                $this->assertNotNull($dom->querySelector($actions.' > button[type="submit"]'));
                $this->assertNotNull($dom->querySelector($actions.($modal ? ' > button[type="button"]' : ' > a[href]')));
                $this->assertNull($dom->querySelector('.fixed [type="submit"], .sticky:not([data-mobile-actions]) [type="submit"]'));
                if ($state !== []) {
                    $page->assertSee('<bdi dir="ltr" class="tabular-nums">'.$number.'</bdi>', false);
                    $this->assertSame(1, substr_count(strip_tags($html), $number));
                    $page->assertSeeInOrder([
                        'data-payment-party', '-amount"', '-money_account_id"',
                        'aria-label="'.__('refinement.payment_summary').'"',
                        '-payment_date"', '-document_locale"', 'type="submit"',
                    ], false);
                    $this->assertSame(1, substr_count($html, 'aria-label="'.__('refinement.payment_summary').'"'));
                }
            }
        }
    }

    #[DataProvider('sides')]
    public function test_posted_documents_and_payments_show_each_summary_date_once(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $form->set('amount', '17.25')->call('save')->assertHasNoErrors();
        $payment = $customer ? CustomerPayment::sole() : VendorPayment::sole();

        foreach (['ar', 'en'] as $locale) {
            $this->withSession(['locale' => $locale]);
            $source = Livewire::test($customer ? InvoiceDetail::class : PurchaseDetail::class, ['publicId' => $document->public_id])
                ->assertOk()->assertSee('82.75')->html(false);
            $this->assertSame(1, substr_count($source, '>'.__('sales.due_date').'</span>'));

            $receipt = Livewire::test($customer ? CustomerReceiptDetail::class : SupplierPaymentDetail::class, ['publicId' => $payment->public_id])
                ->assertOk()->assertSee('17.25')->assertSee('2026-10-06')->html(false);
            $this->assertSame(1, substr_count($receipt, '>'.__($customer ? 'sales.date' : 'purchasing.payment_date').'</span>'));
        }
    }

    private function secondIlsAccount(): MoneyAccount
    {
        return app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_BANK,
            'currency_code' => 'ILS',
            'name_ar' => 'البنك بالشيكل',
            'name_en' => 'ILS Bank',
        ]);
    }

    #[DataProvider('sides')]
    public function test_switching_accounts_refreshes_an_automatic_allocation_after_a_reversal(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $bank = $this->secondIlsAccount();
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $open = fn () => $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $open()->set('money_account_id', $this->ilsCashAccount->id)
            ->set('amount', '60')->call('save')->assertHasNoErrors();
        $page = $open()->set('money_account_id', $this->ilsCashAccount->id)->assertSet('amount', '40.00');

        if ($customer) {
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        } else {
            app(ReverseVendorPaymentAction::class)->execute(VendorPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        }
        $page->set('money_account_id', $bank->id)->assertSet('amount', '40.00');
        $this->assertTrue(BigDecimal::of($page->get('allocations.0.outstanding'))->isEqualTo('100'));
        $page->set('amount', '100')->assertSet('unallocatedAmount', '0.00')
            ->call('save')->assertHasNoErrors();
        $allocation = ($customer ? CustomerPaymentAllocation::query() : VendorPaymentAllocation::query())->where('allocated_amount', '100')->sole();
        $this->assertSame($document->id, $allocation->getAttribute($customer ? 'sales_invoice_id' : 'purchase_id'));
        $this->assertSame('100.000000', $allocation->payment_currency_amount);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_switching_accounts_after_full_settlement_cannot_turn_a_linked_payment_into_credit(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $bank = $this->secondIlsAccount();
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $open = fn () => $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $page = $open()->set('money_account_id', $this->ilsCashAccount->id)->assertSet('amount', '100.00');
        $open()->call('save')->assertHasNoErrors();
        $page->set('money_account_id', $bank->id)->assertSet('allocations', [])
            ->assertHasErrors('allocations')->assertSee(__('money.payment_source_closed'))
            ->call('save')->assertHasErrors('allocations');
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 1);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_reopened_source_must_rebuild_the_missing_row_before_payment(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $bank = $this->secondIlsAccount();
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $open = fn () => $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $page = $open()->set('money_account_id', $this->ilsCashAccount->id);
        $open()->call('save')->assertHasNoErrors();
        $page->set('money_account_id', $bank->id)->assertSet('allocations', [])->assertHasErrors('allocations');

        if ($customer) {
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        } else {
            app(ReverseVendorPaymentAction::class)->execute(VendorPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        }
        $before = DB::table('posting_batches')->count();
        $page->call('save')->assertHasErrors('allocations');
        $this->assertDatabaseCount('posting_batches', $before);
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 1);

        $page->call('useFullBalance')->assertHasNoErrors()->assertSet('amount', '100.00')
            ->assertSet('unallocatedAmount', '0.00');
        $this->assertTrue(BigDecimal::of($page->get('allocations.0.allocated_amount'))->isEqualTo('100'));
        $page->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 2);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_linked_foreign_payment_refreshes_its_source_without_replacing_either_amount(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $open = fn () => $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $page = $open()->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '12.50')->set('exchange_rate', '3.50')
            ->set('allocations.0.allocated_amount', '43.75')->set('allocations.0.payment_currency_amount', '12.50');
        $open()->set('amount', '25')->call('save')->assertHasNoErrors();
        $page->set('money_account_id', $this->usdBankAccount->id)
            ->assertSet('allocations.0.allocated_amount', '43.75')->assertSet('allocations.0.payment_currency_amount', '12.50')
            ->assertSet('exchange_rate', '');
        $this->assertTrue(BigDecimal::of($page->get('allocations.0.outstanding'))->isEqualTo('75'));

        // The other till settles the remaining amount while the manual row is blank.
        $page->set('allocations.0.allocated_amount', '')->set('allocations.0.payment_currency_amount', '')->set('exchange_rate', '3.50');
        $open()->call('save')->assertHasNoErrors();
        $page->call('save')->assertHasErrors('allocations')->assertSee(__('money.payment_source_closed'));
        $page->set('money_account_id', $this->usdCashAccount->id)
            ->assertHasErrors('allocations')->assertSee(__('money.payment_source_closed'));
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 2);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_lost_response_to_intentional_advance_can_replay_after_source_settlement(bool $customer): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $customer ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $open = fn () => $customer
            ? Livewire::test(CustomerReceipt::class, ['invoice_id' => $document->id])
            : Livewire::test(SupplierPayment::class, ['purchase_id' => $document->id]);
        $page = $open()->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '12.50')->set('exchange_rate', '3.50')->set('allocations.0.allocated_amount', '');
        $snapshot = $page->__get('snapshot');
        $page->call('save')->assertHasNoErrors();
        $advance = $customer ? CustomerPayment::sole() : VendorPayment::sole();
        $url = route($customer ? 'payments.show' : 'vendor-payments.show', $advance->public_id);
        $page->assertRedirect($url);
        $open()->call('save')->assertHasNoErrors();
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
        $batches = DB::table('posting_batches')->count();

        $page->__set('snapshot', $snapshot);
        $page->call('save')->assertHasNoErrors()->assertRedirect($url);

        // The source row can also disappear during a refresh before the same retry.
        $page->__set('snapshot', $snapshot);
        $page->call($customer ? 'loadOpenInvoices' : 'loadOpenPurchases')->assertSet('allocations', []);
        $page->call('save')->assertHasNoErrors()->assertRedirect($url);
        $page->__set('snapshot', $snapshot);
        $page->set('amount', '12.51')->call('save')->assertHasErrors('amount');
        $this->assertDatabaseCount($customer ? 'customer_payments' : 'vendor_payments', 2);
        $this->assertDatabaseCount('posting_batches', $batches);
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
