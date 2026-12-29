<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessWorkflow;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Livewire\Pages\Customers\CustomerDetail;
use App\Livewire\Pages\Purchasing\PaymentDetail as SupplierPaymentDetail;
use App\Livewire\Pages\Purchasing\PaymentForm as SupplierPayment;
use App\Livewire\Pages\Purchasing\PurchaseIndex;
use App\Livewire\Pages\Purchasing\VendorDetail;
use App\Livewire\Pages\Sales\InvoiceIndex;
use App\Livewire\Pages\Sales\PaymentDetail as CollectionDetail;
use App\Livewire\Pages\Sales\PaymentForm as Collection;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\OpeningTradeItem;
use App\Models\VendorPayment;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase6\Phase6TestCase;

final class PaymentEntryTest extends Phase6TestCase
{
    /** @return array<string, array{bool}> */
    public static function sides(): array
    {
        return ['collection' => [true], 'supplier' => [false]];
    }

    #[DataProvider('sides')]
    public function test_register_keeps_query_and_filters_on_payment_dismissal_then_clears_only_the_query(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $party = $collection ? 'customerFilter' : 'vendorFilter';
        $partyId = $collection ? $document->customer_id : $document->vendor_id;
        $query = $collection ? $document->invoice_number : $document->purchase_number;
        $id = $collection ? 'invoices-search' : 'purchases-search';

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            Livewire::withQueryParams(['q' => $query, 'status' => 'posted', $collection ? 'customer' : 'vendor' => $partyId])
                ->test($collection ? InvoiceIndex::class : PurchaseIndex::class)
                ->assertSetStrict('search', $query)
                ->assertSeeHtmlInOrder(['<label for="'.$id.'"', __('refinement_lists.'.($collection ? 'find_invoice' : 'find_purchase')), '</label>', '<svg', 'id="'.$id.'"'])
                ->assertSeeHtml('aria-label="'.__('search.clear_search').'"')
                ->assertSeeHtml('data-dialog-empty="'.$id.'"')
                ->call('openPaymentModal', $document->id)->assertSeeHtml('role="dialog"')
                ->call('closePaymentModal')->assertSetStrict('search', $query)
                ->assertSeeHtml('id="collect-trade-'.$document->public_id.'"')
                ->set('search', '')->assertSetStrict('search', '')
                ->assertSetStrict('statusFilter', 'posted')->assertSetStrict($party, $partyId);
        }
    }

    #[DataProvider('sides')]
    public function test_zero_payment_has_one_linked_correction_and_keeps_the_draft_and_advance_policy(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1', '480')
            : $this->createAndPostPurchase(['lines' => [['quantity' => '1', 'unit_cost' => '480']]]);
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id, 'isModal' => true];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $link);
            $key = $page->get('idempotency_key');
            $account = $page->get('money_account_id');
            $page->set('notes', 'Keep this note')->set('reference_number', 'TR-42')
                ->set('amount', '0')->call('save')->assertHasErrors(['amount'])
                ->assertDontSeeHtml('data-form-attention')->assertSeeHtml('aria-invalid="true"')
                ->assertSetStrict('amount', '0')->assertNotDispatched('close-payment-modal');
            $html = $page->html(true);
            $this->assertSame(1, substr_count($html, __('payment_entry.amount_error')));
            $this->assertMatchesRegularExpression('/aria-describedby="([^"]+-amount-error)".*?id="\1"/s', $html);
            $page->set('amount', '500.00')->assertHasNoErrors()->assertSetStrict('unallocatedAmount', '20.00')
                ->assertSee(__('refinement.extra_payment.'.($collection ? 'sales' : 'purchasing')))
                ->set('amount', '100.50')->assertHasNoErrors()->assertDontSee(__('payment_entry.amount_error'))
                ->assertSeeHtmlInOrder(['>480.00 ILS<', '>100.50 ILS<', '>379.50 ILS<'])
                ->assertSetStrict('unallocatedAmount', '0.00')->assertSetStrict('money_account_id', $account)
                ->assertSetStrict('idempotency_key', $key)->assertSetStrict('reference_number', 'TR-42')
                ->assertSetStrict('notes', 'Keep this note');
        }
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('480'));
    }

    #[DataProvider('sides')]
    public function test_manual_overallocation_points_to_the_row_and_correction_posts_only_the_edited_amount(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1', '480')
            : $this->createAndPostPurchase(['lines' => [['quantity' => '1', 'unit_cost' => '480']]]);
        $party = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $party);
        $key = $page->get('idempotency_key');
        $field = 'allocations.0.allocated_amount';
        $page->set('amount', '500.00')->set($field, '500.00')->call('recalculateAllocations')
            ->call('save')->assertHasErrors($field)->assertSetStrict($field, '500.00')
            ->assertSetStrict('amount', '500.00')->assertSetStrict('idempotency_key', $key)
            ->assertDontSeeHtml('data-form-attention');
        $html = $page->html(true);
        $this->assertSame(1, substr_count($html, $page->errors()->first($field)));
        $this->assertMatchesRegularExpression('/<input id="([^"]+-allocations-0-allocated_amount)"[^>]*data-localized-decimal[^>]*aria-invalid="true" aria-describedby="\1-error"[^>]*>.*?<p id="\1-error" role="alert"/s', $html);
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('480'));

        $page->set($field, '100.50')->call('recalculateAllocations')->assertHasNoErrors()
            ->set('amount', '100.50')->assertSetStrict('unallocatedAmount', '0.00')
            ->assertSetStrict('idempotency_key', $key)->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 1);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('379.50'));
    }

    #[DataProvider('sides')]
    public function test_reversed_advance_and_partial_allocation_have_no_active_amounts(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $detail = $collection ? CollectionDetail::class : SupplierPaymentDetail::class;
        $party = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];

        foreach ([[$party, '7.25', '0.00', '7.25'], [$link, '115.25', '100.00', '15.25']] as [$params, $amount, $allocated, $unused]) {
            Livewire::test($form, $params)->set('amount', $amount)->call('save')->assertHasNoErrors();
            $payment = $collection ? CustomerPayment::latest('id')->firstOrFail() : VendorPayment::latest('id')->firstOrFail();
            $args = ['publicId' => $payment->public_id];
            Livewire::test($detail, $args)->assertSeeHtmlInOrder([">$amount</bdi>", ">$allocated</bdi>", ">$unused</bdi>"]);

            if ($collection) {
                app(ReverseCustomerPaymentAction::class)->execute($payment, $this->owner, 'Correction', '2026-10-06');
            } else {
                app(ReverseVendorPaymentAction::class)->execute($payment, $this->owner, 'Correction', '2026-10-06');
            }
            Livewire::test($detail, $args)->assertSee(__('money.original_amount'))
                ->assertSeeHtmlInOrder([">$amount</bdi>", '>0.00</bdi>', '>0.00</bdi>'])
                ->assertSee($params === $party ? __('money.no_allocations') : '100.00 ILS');
            $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('100'));
        }
    }

    #[DataProvider('sides')]
    public function test_statements_preserve_exact_transaction_running_and_closing_amounts(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('JOD', '5', '1.234') : $this->createAndPostPurchase([
            'purchase_date' => '2026-10-01', 'currency_code' => 'JOD', 'exchange_rate' => '5',
            'lines' => [['quantity' => '1', 'unit_cost' => '1.234']],
        ]);
        $party = $collection ? $document->customer : $document->vendor;
        $statement = Livewire::test($collection ? CustomerDetail::class : VendorDetail::class, ['publicId' => $party->public_id])
            ->set('activeTab', 'statement')->assertSee('1.234 JOD');
        $this->assertGreaterThanOrEqual(3, substr_count($statement->html(false), '1.234'));
    }

    #[DataProvider('sides')]
    public function test_method_suggests_a_matching_account_but_an_explicit_choice_wins_in_either_batch_order(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $form = $collection ? Collection::class : SupplierPayment::class;
        $otherBank = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_BANK, 'currency_code' => 'USD', 'name_ar' => 'بنك آخر',
        ]);
        $batch = ['payment_method' => 'bank_transfer', 'money_account_id' => $otherBank->id];

        foreach ([['payment_method' => 'bank_transfer'], $batch, array_reverse($batch, true)] as $update) {
            $page = Livewire::test($form, $params)
                ->set('money_account_id', $this->usdCashAccount->id)
                ->set('amount', '12.40')->set('exchange_rate', '3.6000000000')
                ->set('allocations.0.allocated_amount', '43.920000')
                ->set('allocations.0.payment_currency_amount', '12.200000')
                ->set('reference_number', 'TR-42');
            $key = $page->get('idempotency_key');
            $page->update([], $update)
                ->assertSetStrict('money_account_id', $update['money_account_id'] ?? $this->usdBankAccount->id)
                ->assertSetStrict('payment_method', 'bank_transfer')->assertSetStrict('currency_code', 'USD')
                ->assertSetStrict('amount', '12.40')->assertSetStrict('exchange_rate', '')
                ->assertSetStrict('allocations.0.allocated_amount', '43.920000')
                ->assertSetStrict('allocations.0.payment_currency_amount', '12.200000')
                ->assertSetStrict('unallocatedAmount', '0.20')
                ->assertSetStrict('reference_number', 'TR-42')->assertSetStrict('idempotency_key', $key);
        }

        $otherBank->update(['is_active' => false]);
        Livewire::test($form, $params)->set('amount', '17.00')->update([], $batch)
            ->assertSetStrict('money_account_id', null)->assertSetStrict('amount', '17.00')
            ->call('save')->assertHasErrors('money_account_id');
    }

    #[DataProvider('sides')]
    public function test_linked_payment_previews_follow_the_payment_day_and_keep_typed_amounts(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase(['purchase_date' => '2026-10-01']);
        $form = $collection ? Collection::class : SupplierPayment::class;
        $params = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $issue = __('payment_entry.later_document', ['date' => '2026-10-01']);

        $page = Livewire::test($form, $params)->set('amount', '50')
            ->assertSeeHtml('>50.00 ILS<')->assertDontSee($issue)
            ->set('payment_date', '2026-09-30')->assertDontSeeHtml('>50.00 ILS<')
            ->assertSee(__('money.unavailable'))->assertSee($issue)
            ->assertSetStrict('amount', '50')->assertSeeHtml('wire:model.live.change="payment_date"')
            ->call('save')->assertHasErrors('payment_date')->assertSee($issue)
            ->set('payment_date', '')->assertDontSeeHtml('>50.00 ILS<')
            ->set('payment_date', '2026-02-30')->assertDontSeeHtml('>50.00 ILS<')
            ->set('payment_date', '2026-10-01')->assertHasNoErrors('payment_date')->assertDontSee($issue)
            ->assertSeeHtml('>50.00 ILS<')->assertSetStrict('amount', '50');
        $this->assertContains(['payment_date', '2026-10-01'], $page->get('paymentPreviewInputs'));

        $page->set('money_account_id', $this->usdCashAccount->id)->set('amount', '12.50')->set('exchange_rate', '3.50')
            ->set('allocations.0.allocated_amount', '35.00')->set('allocations.0.payment_currency_amount', '10.00')
            ->assertSeeHtml('>65.00 ILS<')->set('payment_date', '2026-09-30')
            ->assertDontSeeHtml('>65.00 ILS<')->assertDontSeeHtml('>2.50 USD<')->assertSee($issue)
            ->assertSetStrict('allocations.0.allocated_amount', '35.00')
            ->assertSetStrict('allocations.0.payment_currency_amount', '10.00')
            ->set('payment_date', '2026-10-01')->assertSeeHtml('>65.00 ILS<')->assertSeeHtml('>2.50 USD<');
    }

    #[DataProvider('sides')]
    public function test_only_a_linked_automatic_payment_previews_the_typed_amount_without_blur(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1', '170')
            : $this->createAndPostPurchase(['lines' => [['unit_cost' => '17']]]);
        $form = $collection ? Collection::class : SupplierPayment::class;
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $side = $collection ? 'sales' : 'purchasing';

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $credit = __("refinement.extra_payment.$side", [], $locale);
            $page = Livewire::test($form, $link);
            $pageAccount = $page->get('money_account_id');
            $paymentDay = $page->get('payment_date');
            $page->assertSeeHtml('wire:model="amount"')->assertSeeHtml('@input.debounce.300ms')
                ->assertSeeHtml('wire:loading.attr="aria-disabled"')
                ->assertDontSeeHtml('wire:model.live.blur="amount"')
                ->assertSeeHtml('x-show="previewCurrent"')->assertSeeHtml('x-show="!previewCurrent"')
                ->assertDontSeeHtml('wire:dirty.remove wire:target="amount,money_account_id"')
                ->assertSee(__('refinement.updating_balance', [], $locale))
                ->set('amount', '100')->assertHasNoErrors()->assertSetStrict('allocatedTotal', '100.00')
                ->assertSeeHtmlInOrder(['>170.00 ILS<', '>100.00 ILS<', '>70.00 ILS<'])->assertDontSee($credit)
                ->set('amount', '190.25')->assertSetStrict('unallocatedAmount', '20.25')
                ->assertSetStrict('paymentPreviewInputs', [
                    ['amount', '190.25'], ['money_account_id', (string) $pageAccount], ['exchange_rate', '1.0000000000'],
                    ['payment_date', $paymentDay],
                ])
                ->assertSeeHtmlInOrder(['>0.00 ILS<', '>20.25 ILS<', $credit]);

            foreach (['', '0', '-1', '1e2', '1.1234567'] as $invalid) {
                $page->set('amount', $invalid)->assertSetStrict('amount', $invalid)
                    ->assertSee('170.00 ILS')->assertSee(__('money.unavailable'))
                    ->assertDontSee('20.25 ILS')->assertDontSee($credit);
            }
            $page->set('amount', '100.25')->assertSee('69.75 ILS')
                ->set('money_account_id', $this->usdCashAccount->id)
                ->assertSeeHtml('wire:model.live.blur="amount"')->assertDontSeeHtml('@input.debounce.300ms')
                ->assertSee(__('money.payment_both_amounts'));
        }
        Livewire::test($form)->assertSeeHtml('wire:model.live.blur="amount"')->assertDontSeeHtml('@input.debounce.300ms');
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('170'));
    }

    #[DataProvider('sides')]
    public function test_linked_previews_recheck_partial_settlement_closure_and_reversal_without_switching_accounts(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $side = $collection ? 'sales' : 'purchasing';
        $pages = [];
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $pages[$locale] = Livewire::test($form, $link)->set('amount', '120')->assertSee('20.00 ILS');
        }

        Livewire::test($form, $link)->set('amount', '60')->call('save')->assertHasNoErrors();
        foreach ($pages as $locale => $page) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page->set('amount', '40')->assertHasNoErrors()
                ->assertSeeHtmlInOrder(['>40.00 ILS<', '>40.00 ILS<', '>0.00 ILS<'])
                ->assertDontSee('60.00 ILS')->assertDontSee('20.00 ILS')
                ->set('amount', '45.25')->assertSetStrict('allocatedTotal', '40.00')
                ->assertSee('5.25 ILS')->assertSee(__("payment_entry.$side.advance", [], $locale));
        }

        Livewire::test($form, $link)->call('save')->assertHasNoErrors();
        foreach ($pages as $locale => $page) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page->set('amount', '45')->assertSee(__('money.payment_source_closed', [], $locale))
                ->assertDontSee('40.00 ILS')->assertDontSee(__("payment_entry.$side.advance", [], $locale))
                ->assertDontSee(__("refinement.extra_payment.$side", [], $locale));
        }

        if ($collection) {
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::oldest('id')->firstOrFail(), $this->owner, 'Correction', '2026-10-06');
        } else {
            app(ReverseVendorPaymentAction::class)->execute(VendorPayment::oldest('id')->firstOrFail(), $this->owner, 'Correction', '2026-10-06');
        }
        foreach ($pages as $locale => $page) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page->set('amount', '55')->assertHasNoErrors()
                ->assertSeeHtmlInOrder(['>60.00 ILS<', '>55.00 ILS<', '>5.00 ILS<'])
                ->assertDontSee(__('money.payment_source_closed', [], $locale))
                ->assertSetStrict('unallocatedAmount', '0.00');
        }
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 2);
    }

    #[DataProvider('sides')]
    public function test_foreign_previews_require_both_valid_amounts_and_preserve_edits_after_another_payment(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $side = $collection ? 'sales' : 'purchasing';
        $pages = [];
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test($form, $link)->set('money_account_id', $this->usdCashAccount->id)
                ->set('amount', '12.50')->set('exchange_rate', '3.50')
                ->set('allocations.0.allocated_amount', '35.00')->set('allocations.0.payment_currency_amount', '10.00')
                ->assertSeeHtml('wire:model="allocations.0.allocated_amount"')
                ->assertSeeHtml('wire:model="allocations.0.payment_currency_amount"')
                ->assertSeeHtmlInOrder(['>100.00 ILS<', '>35.00 ILS<', '>65.00 ILS<', '>2.50 USD<'])
                ->assertSetStrict('paymentPreviewInputs', [
                    ['amount', '12.50'], ['money_account_id', (string) $this->usdCashAccount->id], ['exchange_rate', '3.50'],
                    ['payment_date', '2026-10-06'],
                    ['allocations.0.allocated_amount', '35.00'], ['allocations.0.payment_currency_amount', '10.00'],
                ]);

            foreach (['allocated_amount', 'payment_currency_amount'] as $field) {
                foreach (['', '0', '-1', '1.2.3'] as $invalid) {
                    $page->set('allocations.0.'.$field, $invalid)->assertSee(__('money.unavailable'))
                        ->assertDontSee('65.00 ILS')->assertDontSee('2.50 USD')
                        ->assertDontSee(__("payment_entry.$side.advance"))->assertDontSee(__('money.fx_preview'));
                }
                $page->set('allocations.0.'.$field, $field === 'allocated_amount' ? '35.00' : '10.00')
                    ->assertSee('65.00 ILS')->assertSee('2.50 USD');
            }
            $pages[$locale] = $page;
        }
        Livewire::test($form, $link)->set('amount', '60')->call('save')->assertHasNoErrors();
        foreach ($pages as $locale => $page) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page->set('allocations.0.payment_currency_amount', '10.25')->assertHasNoErrors()
                ->assertSetStrict('allocations.0.allocated_amount', '35.00')
                ->assertSeeHtmlInOrder(['>40.00 ILS<', '>35.00 ILS<', '>5.00 ILS<', '>2.25 USD<'])
                ->set('allocations.0.allocated_amount', '41')->assertSee(__('money.unavailable', [], $locale))
                ->assertDontSee('2.25 USD')->assertDontSee(__('money.fx_preview', [], $locale))
                ->set('allocations.0.allocated_amount', '35')->assertSee('2.25 USD');
        }

        Livewire::test($form, $link)->call('save')->assertHasNoErrors();
        foreach ($pages as $locale => $page) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page->set('allocations.0.allocated_amount', '30')->assertSee(__('money.payment_source_closed'))
                ->assertDontSee('40.00 ILS')->assertDontSee('2.25 USD')->assertDontSee(__('money.fx_preview'))
                ->assertDontSee(__("payment_entry.$side.advance"));
        }
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 2);
    }

    #[DataProvider('sides')]
    public function test_an_immediate_submit_validates_the_latest_linked_amount_in_the_same_request(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, [
            $collection ? 'invoice_id' : 'purchase_id' => $document->id,
        ])->set('amount', '115.00')->assertSetStrict('unallocatedAmount', '15.00');
        $key = $page->get('idempotency_key');
        $submit = [['method' => 'save', 'params' => []]];
        $page->update($submit, ['amount' => ''])->assertHasErrors('amount')
            ->assertSetStrict('allocatedTotal', '0.00')->assertDontSee('15.00 ILS')
            ->update($submit, ['amount' => '49.25', 'payment_date' => ''])->assertHasErrors('payment_date')
            ->assertSetStrict('allocatedTotal', '49.25')->assertDontSee('50.75 ILS')
            ->assertSee(__('money.unavailable'))->assertSetStrict('idempotency_key', $key)
            ->set('payment_date', '2026-10-06')->assertHasNoErrors('payment_date')->assertSetStrict('allocatedTotal', '49.25')
            ->assertSee('50.75 ILS')->assertSetStrict('idempotency_key', $key);
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);

        // Replay the original 70 allocation even though only 30 is now due.
        $snapshot = $page->__get('snapshot');
        $edits = ['amount' => '70.00', 'payment_date' => '2026-10-06'];
        $page->update($submit, $edits)->assertHasNoErrors()->assertRedirect();
        $page->__set('snapshot', $snapshot);
        $page->update([], $edits)->call('$refresh')
            ->assertDontSee('40.00 ILS')->assertSetStrict('allocatedTotal', '70.00');
        $page->update($submit, $edits)->assertHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 1);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('30'));
    }

    #[DataProvider('sides')]
    public function test_recovery_after_a_lost_acknowledgement_keeps_both_foreign_amounts_and_the_original_result(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, [
            $collection ? 'invoice_id' : 'purchase_id' => $document->id,
        ])->set('money_account_id', $this->usdCashAccount->id)->set('amount', '20.00')
            ->set('exchange_rate', '3.50')->set('allocations.0.allocated_amount', '70.00')
            ->set('allocations.0.payment_currency_amount', '20.00')->assertHasNoErrors();
        $snapshot = $page->__get('snapshot');
        $page->call('save')->assertHasNoErrors()->assertRedirect();
        $payment = $collection ? CustomerPayment::sole() : VendorPayment::sole();
        $detail = route($collection ? 'payments.show' : 'vendor-payments.show', $payment->public_id);

        $page->__set('snapshot', $snapshot);
        $page->call('$refresh')->assertHasNoErrors()
            ->assertSetStrict('allocations.0.allocated_amount', '70.00')
            ->assertSetStrict('allocations.0.payment_currency_amount', '20.00')
            ->assertSee(__('payment_entry.already_recorded'))->assertSee($detail)
            ->assertDontSeeHtml('type="submit"')
            ->call('save')->assertHasNoErrors()->assertRedirect($detail);
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 1);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isEqualTo('30'));
    }

    private function twoOpenDocuments(bool $collection): array
    {
        $first = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $second = $collection
            ? app(PostSalesInvoiceAction::class)->execute(app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $first->customer_id, 'currency_code' => 'ILS', 'exchange_rate' => '1', 'issue_date' => '2026-10-02',
                'lines' => [['product_id' => null, 'item_description' => 'Service', 'quantity' => '1', 'unit_price' => '80']],
            ]), $this->owner)
            : $this->createAndPostPurchase(['purchase_date' => '2026-10-02', 'lines' => [['quantity' => '8']]]);

        return [$first, $second];
    }

    public function test_a_credit_on_an_untouched_secondary_invoice_does_not_hide_a_valid_linked_split(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        [$first, $second] = $this->twoOpenDocuments(true);
        $page = Livewire::test(Collection::class, ['invoice_id' => $first->id])
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '12.50')->set('exchange_rate', '3.50')
            ->set('allocations.0.allocated_amount', '35.00')->set('allocations.0.payment_currency_amount', '10.00')
            ->assertSee('2.50 USD')->assertSee('65.00 ILS');
        Livewire::test(Collection::class, ['invoice_id' => $second->id])->set('amount', '35.00')->call('save')->assertHasNoErrors();
        $return = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $second->id, 'issue_date' => '2026-10-06',
            'lines' => [['sales_invoice_line_id' => $second->lines()->sole()->id, 'quantity' => '1']],
        ]);
        app(PostSalesReturnAction::class)->execute($return, $this->owner);
        $this->assertTrue($second->refresh()->calculateOutstanding()->isEqualTo('-35'));

        $page->call('$refresh')->assertSee('65.00 ILS')->assertSee('2.50 USD')->assertDontSee('-35.00 ILS')
            ->set('allocations.1.allocated_amount', '3.50')->set('allocations.1.payment_currency_amount', '1.00')
            ->assertDontSee('1.50 USD')->assertSee(__('money.unavailable'))->call('save')->assertHasErrors('allocations');
        $this->assertDatabaseCount('customer_payments', 1);
    }

    public function test_historical_supplier_can_settle_a_bill_but_cannot_receive_an_advance(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $bill = $this->createAndPostPurchase();
        $this->vendor->update(['status' => 'inactive']);
        $this->vendor->delete();
        Livewire::test(SupplierPayment::class, ['purchase_id' => $bill->id])
            ->set('amount', '101.00')->assertSee(__('payment_entry.purchasing.excess'))
            ->assertDontSee(__('refinement.extra_payment.purchasing'))
            ->assertDontSee(__('payment_entry.purchasing.advance'));
        $page = Livewire::test(SupplierPayment::class, ['vendor_id' => $bill->vendor_id])
            ->set('amount', '101.00')->call('autoAllocate')->assertOk()->assertHasNoErrors()
            ->assertSetStrict('unallocatedAmount', '1.00')
            ->assertSee(__('payment_entry.purchasing.settlement_only'))
            ->assertDontSee(__('payment_entry.purchasing.advance'))
            ->call('save')->assertHasErrors('amount');
        $this->assertDatabaseCount('vendor_payments', 0);
        $this->assertTrue($bill->refresh()->calculateOutstanding()->isEqualTo('100'));
        $page->call('useFullBalance')->assertHasNoErrors()->assertSetStrict('amount', '100.00')
            ->call('autoAllocate')->assertSetStrict('unallocatedAmount', '0.00')
            ->call('save')->assertHasNoErrors();
        $this->assertTrue($bill->refresh()->calculateOutstanding()->isZero());
        $this->assertDatabaseCount('vendor_payments', 1);
    }

    private function documentsWithSecondInUsd(bool $collection, bool $bothUsd = false): array
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $currency = $bothUsd ? 'USD' : 'ILS';
        $rate = $bothUsd ? '3.60' : '1';
        $first = $collection ? $this->invoice($currency, $rate)
            : $this->createAndPostPurchase(['currency_code' => $currency, 'exchange_rate' => $rate]);
        $second = $collection
            ? app(PostSalesInvoiceAction::class)->execute(app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $first->customer_id, 'currency_code' => 'USD', 'exchange_rate' => '3.50', 'issue_date' => '2026-10-02',
                'lines' => [['product_id' => null, 'item_description' => 'Service', 'quantity' => '1', 'unit_price' => '100']],
            ]), $this->owner)
            : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50', 'purchase_date' => '2026-10-02']);
        $page = $collection ? Livewire::test(Collection::class, ['customer_id' => $first->customer_id])
            : Livewire::test(SupplierPayment::class, ['vendor_id' => $first->vendor_id]);

        return [$first, $second, $page];
    }

    #[DataProvider('sides')]
    public function test_incomplete_foreign_split_does_not_erase_the_local_amount_on_auto_allocate(bool $collection): void
    {
        [$local, $foreign, $page] = $this->documentsWithSecondInUsd($collection);
        $page->set('amount', '100.00')->assertSetStrict('allocations.0.document_currency_code', 'ILS')
            ->assertSetStrict('allocations.1.document_currency_code', 'USD')
            ->set('allocations.0.allocated_amount', '65.00')
            ->set('allocations.1.allocated_amount', '10.00')->set('allocations.1.payment_currency_amount', '')
            ->call('autoAllocate')->assertHasErrors('allocations')
            ->assertSetStrict('allocations.0.allocated_amount', '65.00')
            ->assertSetStrict('allocations.1.allocated_amount', '10.00')
            ->assertSetStrict('allocations.1.payment_currency_amount', '');
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
        $page->set('allocations.1.payment_currency_amount', '35.00')->call('recalculateAllocations')
            ->assertSetStrict('unallocatedAmount', '0.00')->call('save')->assertHasNoErrors();
        $this->assertTrue($local->refresh()->calculateOutstanding()->isEqualTo('35'));
        $this->assertTrue($foreign->refresh()->calculateOutstanding()->isEqualTo('90'));
    }

    #[DataProvider('sides')]
    public function test_auto_allocate_rejects_invalid_foreign_amounts_without_turning_a_correction_into_an_advance(bool $collection): void
    {
        [$local, $foreign, $page] = $this->documentsWithSecondInUsd($collection);
        $key = $page->get('idempotency_key');
        $page->set('amount', '100.00')->set('allocations.0.allocated_amount', '65.00');
        $auto = [['method' => 'autoAllocate', 'params' => []]];
        foreach ([['10.00', '350.00'], ['101.00', '30.00'], ['10.001', '30.00'], ['10.00', '30.001'], ['10.00', '35.01']] as [$debt, $paid]) {
            $page->update($auto, ['allocations.1.allocated_amount' => $debt, 'allocations.1.payment_currency_amount' => $paid])
                ->assertHasErrors('allocations')->assertSetStrict('idempotency_key', $key)
                ->assertSetStrict('allocations.0.allocated_amount', '65.00')
                ->assertSetStrict('allocations.1.allocated_amount', $debt)
                ->assertSetStrict('allocations.1.payment_currency_amount', $paid);
        }
        $page->set('allocations.1.payment_currency_amount', '350.00')->call('autoAllocate')->assertHasErrors('allocations')
            ->assertSetStrict('allocations.0.allocated_amount', '65.00');
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);

        $page->update([['method' => 'save', 'params' => []]], ['allocations.1.payment_currency_amount' => '35.00'])
            ->assertHasNoErrors()->assertRedirect();
        $payment = $collection ? CustomerPayment::sole() : VendorPayment::sole();
        $this->assertSame($key, $payment->idempotency_key);
        $this->assertSame('0.000000', $payment->unallocated_amount);
        $this->assertTrue($local->refresh()->calculateOutstanding()->isEqualTo('35'));
        $this->assertTrue($foreign->refresh()->calculateOutstanding()->isEqualTo('90'));
    }

    #[DataProvider('sides')]
    public function test_auto_allocate_preserves_the_split_when_a_foreign_due_shrinks_or_closes(bool $collection): void
    {
        [, $foreign, $page] = $this->documentsWithSecondInUsd($collection);
        $page->set('amount', '100.00')->set('allocations.0.allocated_amount', '45.00')
            ->set('allocations.1.allocated_amount', '10.00')->set('allocations.1.payment_currency_amount', '35.00');
        $page->call('autoAllocate')->assertHasNoErrors()->assertSetStrict('unallocatedAmount', '0.00')
            ->assertSetStrict('allocations.1.allocated_amount', '10.00')
            ->assertSetStrict('allocations.1.payment_currency_amount', '35.00')
            ->set('allocations.0.allocated_amount', '45.00');
        foreach ([['95.00', '5'], ['5.00', '0']] as [$amount, $due]) {
            Livewire::test($collection ? Collection::class : SupplierPayment::class, [
                $collection ? 'invoice_id' : 'purchase_id' => $foreign->id,
            ])->set('exchange_rate', '3.50')->set('amount', $amount)->call('save')->assertHasNoErrors();

            $page->call('autoAllocate')->assertHasErrors('allocations')
                ->assertSetStrict('allocations.0.allocated_amount', '45.00')
                ->assertSetStrict('allocations.1.allocated_amount', '10.00')
                ->assertSetStrict('allocations.1.payment_currency_amount', '35.00');
            $this->assertTrue(BigDecimal::of($page->get('allocations.1.outstanding'))->isEqualTo($due));
        }
    }

    #[DataProvider('sides')]
    public function test_auto_does_not_move_a_backdated_payment_to_a_later_document(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $doc = $collection ? $this->invoice() : $this->createAndPostPurchase([
            'currency_code' => 'USD', 'exchange_rate' => '3.50', 'purchase_date' => '2026-10-01',
            'lines' => [['quantity' => '1', 'unit_cost' => '100.00']],
        ]);
        $party = $collection ? $doc->customer_id : $doc->vendor_id;
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company, side: $collection ? OpeningTradeItem::SIDE_CUSTOMER : OpeningTradeItem::SIDE_VENDOR,
            partyId: $party, openingDate: '2026-09-10', amount: '100.00', currencyCode: 'USD',
            exchangeRate: '3.50', actor: $this->owner, idempotencyKey: 'earlier-item',
        );
        Livewire::test($collection ? Collection::class : SupplierPayment::class, [$collection ? 'customer_id' : 'vendor_id' => $party])
            ->set('money_account_id', $this->usdCashAccount->id)->set('payment_date', '2026-09-30')
            ->set('amount', '50.00')->set('exchange_rate', '3.60')
            ->assertSetStrict('allocations.1.opening_trade_item_id', $opening->id)
            ->set('allocations.1.allocated_amount', '50.00')->call('recalculateAllocations')
            ->assertSetStrict('allocations.1.preview_fx', '5.000000')
            ->call('autoAllocate')
            ->assertHasErrors('payment_date')->assertSee(__('payment_entry.later_document', ['date' => '2026-10-01']))
            ->assertSetStrict('allocations.0.allocated_amount', '0.00')
            ->assertSetStrict('allocations.1.allocated_amount', '50.00')
            ->assertSetStrict('allocations.1.preview_fx', '5.000000')->assertSee('5.00 ILS')
            ->set('payment_date', '2026-10-01')->assertHasNoErrors('payment_date')
            ->assertSetStrict('allocations.1.preview_fx', '5.000000')->assertSee('5.00 ILS')
            ->set('payment_date', '2026-09-30')
            ->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue($opening->refresh()->calculateOutstanding()->isEqualTo('50.00'));
    }

    #[DataProvider('sides')]
    public function test_auto_keeps_a_manual_split_when_opening_book_relief_would_round_to_zero(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $doc = $collection ? $this->invoice('USD', '3.50', '0.01') : $this->createAndPostPurchase([
            'currency_code' => 'USD', 'exchange_rate' => '3.50',
            'lines' => [['quantity' => '1', 'unit_cost' => '0.01']],
        ]);
        $party = $collection ? $doc->customer_id : $doc->vendor_id;
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company, side: $collection ? OpeningTradeItem::SIDE_CUSTOMER : OpeningTradeItem::SIDE_VENDOR,
            partyId: $party, openingDate: '2026-09-10', amount: '1.00', currencyCode: 'USD',
            exchangeRate: '0.000014', actor: $this->owner, idempotencyKey: 'small-opening',
        );
        $form = $collection ? Collection::class : SupplierPayment::class;
        $page = fn () => Livewire::test($form, [$collection ? 'customer_id' : 'vendor_id' => $party])
            ->set('money_account_id', $this->usdCashAccount->id)
            ->assertSetStrict('allocations.1.opening_trade_item_id', $opening->id);

        // Both cash segments fit. The proposed 0.03 on the opening item does not.
        $page()->set('amount', '0.04')->set('exchange_rate', $collection ? '0.00005' : '0.00004')
            ->set('allocations.1.allocated_amount', '0.04')->call('autoAllocate')
            ->assertHasErrors('allocations')->assertSetStrict('allocations.0.allocated_amount', '0.00')
            ->assertSetStrict('allocations.1.allocated_amount', '0.04')
            ->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue($opening->refresh()->calculateOutstanding()->isEqualTo('0.96'));

        // Another 0.04 would round to one micro-unit alone, but the first payment already used it.
        $page()->set('amount', '0.05')->set('exchange_rate', '3.50')
            ->set('allocations.1.allocated_amount', '0.01')->call('autoAllocate')
            ->assertHasErrors('allocations')->assertSetStrict('allocations.1.allocated_amount', '0.01')
            ->set('amount', '0.97')->call('autoAllocate')->assertHasNoErrors()
            ->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue($opening->refresh()->calculateOutstanding()->isZero());
    }

    public function test_auto_keeps_a_manual_split_when_the_supplier_advance_cannot_post_on_its_own(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $doc = $this->createAndPostPurchase([
            'currency_code' => 'USD', 'exchange_rate' => '3.50',
            'lines' => [['quantity' => '1', 'unit_cost' => '0.03']],
        ]);
        Livewire::test(SupplierPayment::class, ['vendor_id' => $doc->vendor_id])
            ->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '0.04')->set('exchange_rate', '0.00004')
            ->set('allocations.0.allocated_amount', '0.02')
            ->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '0.02')
            ->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue($doc->refresh()->calculateOutstanding()->isEqualTo('0.01'));
    }

    public function test_supplier_auto_preserves_manual_split_when_posting_visits_opening_item_first(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $doc = $this->createAndPostPurchase([
            'currency_code' => 'USD', 'exchange_rate' => '3.50',
            'lines' => [['quantity' => '1', 'unit_cost' => '0.03']],
        ]);
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company, side: OpeningTradeItem::SIDE_VENDOR, partyId: $doc->vendor_id,
            openingDate: '2026-09-10', amount: '0.03', currencyCode: 'USD', exchangeRate: '3.50',
            actor: $this->owner, idempotencyKey: 'supplier-opening',
        );
        Livewire::test(SupplierPayment::class, ['vendor_id' => $doc->vendor_id])
            ->set('money_account_id', $this->usdCashAccount->id)
            ->assertSetStrict('allocations.0.purchase_id', $doc->id)
            ->assertSetStrict('allocations.1.opening_trade_item_id', $opening->id)
            ->set('amount', '0.04')->set('exchange_rate', '0.00004')
            ->set('allocations.0.allocated_amount', '0.02')->set('allocations.1.allocated_amount', '0.02')
            ->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '0.02')
            ->assertSetStrict('allocations.1.allocated_amount', '0.02')
            ->set('exchange_rate', '3.50')->call('save')->assertHasNoErrors()->assertRedirect();
        $this->assertTrue($doc->refresh()->calculateOutstanding()->isEqualTo('0.01'));
        $this->assertTrue($opening->refresh()->calculateOutstanding()->isEqualTo('0.01'));
    }

    #[DataProvider('sides')]
    public function test_auto_allocate_checks_the_base_value_of_the_whole_payment_and_each_new_leg(bool $collection): void
    {
        [, , $page] = $this->documentsWithSecondInUsd($collection, bothUsd: true);
        $page->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '25.00')
            ->set('allocations.1.allocated_amount', '25.00')
            ->set('exchange_rate', '0.00000001')
            ->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '0.00')
            ->assertSetStrict('allocations.1.allocated_amount', '25.00');

        // Both manual legs can settle. The proposed 100 + 0.01 leaves no base value on the second.
        $page->set('amount', '100.01')->set('exchange_rate', '0.00001')
            ->set('allocations.0.allocated_amount', '50.00')
            ->set('allocations.1.allocated_amount', '50.01')
            ->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '50.00')
            ->assertSetStrict('allocations.1.allocated_amount', '50.01');

        // A positive advance needs base value too, even when both full bills can settle.
        $page->set('amount', '200.01')->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '50.00')
            ->assertSetStrict('allocations.1.allocated_amount', '50.01');

        // At the half-up threshold the second leg is exactly one millionth in base.
        $page->set('amount', '100.01')->set('exchange_rate', '0.00005')->call('autoAllocate')->assertHasNoErrors();
        $this->assertTrue(BigDecimal::of($page->get('allocations.0.allocated_amount'))->isEqualTo(100));
        $this->assertTrue(BigDecimal::of($page->get('allocations.1.allocated_amount'))->isEqualTo('0.01'));
    }

    #[DataProvider('sides')]
    public function test_auto_allocate_preserves_the_newer_usd_bill_after_an_invalid_rate_blur_or_bundled_edit(bool $collection): void
    {
        [$older, $newer, $page] = $this->documentsWithSecondInUsd($collection, bothUsd: true);
        $history = $collection ? 'invoice_exchange_rate' : 'purchase_exchange_rate';
        $key = $page->get('idempotency_key');
        $page->set('money_account_id', $this->usdCashAccount->id)->set('amount', '25.00')
            ->set('allocations.1.allocated_amount', '25.00')
            ->set('exchange_rate', '3.12345678901')->assertHasErrors('exchange_rate')
            ->call('autoAllocate')->assertHasErrors('exchange_rate')
            ->assertSetStrict('allocations.0.allocated_amount', '0.00')
            ->assertSetStrict('allocations.1.allocated_amount', '25.00');

        foreach (['', '0', '3.12345678901', '0.00000001'] as $invalid) {
            $page->update([['method' => 'autoAllocate', 'params' => []]], ['exchange_rate' => $invalid])
                ->assertHasErrors('exchange_rate')->assertSetStrict('exchange_rate', $invalid)
                ->assertSetStrict('idempotency_key', $key)
                ->assertSetStrict('allocations.0.allocated_amount', '0.00')
                ->assertSetStrict('allocations.1.allocated_amount', '25.00')
                ->assertSetStrict("allocations.0.$history", $older->exchange_rate)
                ->assertSetStrict("allocations.1.$history", $newer->exchange_rate);
        }
        $page->set('exchange_rate', '3.75')->call('save')->assertHasNoErrors()->assertRedirect();
        $payment = $collection ? CustomerPayment::sole() : VendorPayment::sole();
        $allocation = $payment->allocations()->sole();
        $this->assertSame('3.7500000000', $allocation->payment_exchange_rate);
        $this->assertSame('3.5000000000', $allocation->{$history});
        $this->assertTrue($older->refresh()->calculateOutstanding()->isEqualTo('100'));
        $this->assertTrue($newer->refresh()->calculateOutstanding()->isEqualTo('75'));
    }

    #[DataProvider('sides')]
    public function test_reopened_documents_recover_priority_without_moving_a_manual_split(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        [$first, $second] = $this->twoOpenDocuments($collection);
        $form = $collection ? Collection::class : SupplierPayment::class;
        $party = $collection ? ['customer_id' => $first->customer_id] : ['vendor_id' => $first->vendor_id];
        $key = $collection ? 'sales_invoice_id' : 'purchase_id';
        Livewire::test($form, [$collection ? 'invoice_id' : 'purchase_id' => $first->id])
            ->call('save')->assertHasNoErrors();
        $page = Livewire::test($form, $party)->assertCount('allocations', 1)
            ->assertSetStrict("allocations.0.$key", $second->id)
            ->set('allocations.0.allocated_amount', '31.25');

        if ($collection) {
            app(ReverseCustomerPaymentAction::class)->execute(CustomerPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        } else {
            app(ReverseVendorPaymentAction::class)->execute(VendorPayment::sole(), $this->owner, 'Correction', '2026-10-06');
        }
        $page->call('useFullBalance')->assertHasNoErrors()
            ->assertSetStrict('amount', '180.00')->assertSetStrict('allocations.0.allocated_amount', '31.25')
            ->assertSetStrict("allocations.0.$key", $second->id);
        foreach ([Livewire::test($form, $party), $page] as $entry) {
            $entry->set('amount', '100.00')->call('autoAllocate')->assertHasNoErrors();
            $byId = array_column($entry->get('allocations'), 'allocated_amount', $key);
            $this->assertTrue(BigDecimal::of($byId[$first->id])->isEqualTo('100'));
            $this->assertTrue(BigDecimal::of($byId[$second->id])->isZero());
        }
        $page->call('save')->assertHasNoErrors();
        $this->assertTrue($first->refresh()->calculateOutstanding()->isZero());
        $this->assertTrue($second->refresh()->calculateOutstanding()->isEqualTo('80'));
    }

    #[DataProvider('sides')]
    public function test_standalone_auto_allocation_skips_an_invoice_settled_while_the_form_is_open(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        [$first, $second] = $this->twoOpenDocuments($collection);
        $form = $collection ? Collection::class : SupplierPayment::class;
        $party = $collection ? ['customer_id' => $first->customer_id] : ['vendor_id' => $first->vendor_id];
        $automatic = Livewire::test($form, $party)->set('amount', '80.00');
        $manual = Livewire::test($form, $party)->set('amount', '92.50')
            ->set('allocations.0.allocated_amount', '80.00')->call('recalculateAllocations')->assertSee('12.50 ILS');
        $full = Livewire::test($form, $party);
        Livewire::test($form, [$collection ? 'invoice_id' : 'purchase_id' => $first->id])
            ->call('save')->assertHasNoErrors();

        foreach ([$automatic, $full->call('useFullBalance')->assertSetStrict('amount', '80.00')] as $page) {
            $page->call('autoAllocate')->assertHasNoErrors();
            $this->assertTrue(BigDecimal::of($page->get('allocations.0.allocated_amount'))->isZero());
            $this->assertTrue(BigDecimal::of($page->get('allocations.1.allocated_amount'))->isEqualTo('80'));
        }
        $manual->call('$refresh')->assertSetStrict('allocations.0.allocated_amount', '80.00')
            ->assertDontSee('12.50 ILS')->call('save')->assertHasErrors('allocations');
        $automatic->call('save')->assertHasNoErrors();
        $this->assertTrue($second->refresh()->calculateOutstanding()->isZero());
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 2);
    }

    #[DataProvider('sides')]
    public function test_linked_preview_rechecks_other_allocated_documents_without_erasing_manual_entries(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        [$first, $second] = $this->twoOpenDocuments($collection);
        $form = $collection ? Collection::class : SupplierPayment::class;
        $link = $collection ? 'invoice_id' : 'purchase_id';
        $page = Livewire::test($form, [$link => $first->id])
            ->set('money_account_id', $this->usdCashAccount->id)
            ->set('amount', '25.00')->set('exchange_rate', '3.50')
            ->set('allocations.0.allocated_amount', '35.00')->set('allocations.0.payment_currency_amount', '10.00')
            ->set('allocations.1.allocated_amount', '35.00')->set('allocations.1.payment_currency_amount', '10.00')
            ->assertSee('5.00 USD')->assertSee('80.00 ILS')->assertHasNoErrors();

        Livewire::test($form, [$link => $second->id])->call('save')->assertHasNoErrors();
        $page->set('allocations.0.payment_currency_amount', '10.25')->assertHasNoErrors()
            ->assertSetStrict('allocations.1.allocated_amount', '35.00')->assertSetStrict('allocations.1.payment_currency_amount', '10.00')
            ->assertDontSee('80.00 ILS')->assertDontSee('4.75 USD')->assertDontSee(__('money.fx_preview'))
            ->assertSee(__('money.unavailable'))->call('save')->assertHasErrors('allocations');
        $this->assertTrue($first->refresh()->calculateOutstanding()->isEqualTo('100'));
        $this->assertTrue($second->refresh()->calculateOutstanding()->isZero());
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 1);
    }

    #[DataProvider('sides')]
    public function test_an_opening_balance_settled_elsewhere_cannot_inflate_a_linked_split(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $doc = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $party = $collection ? $doc->customer_id : $doc->vendor_id;
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company, side: $collection ? OpeningTradeItem::SIDE_CUSTOMER : OpeningTradeItem::SIDE_VENDOR,
            partyId: $party, openingDate: '2026-09-10', amount: '45.25',
            currencyCode: 'ILS', exchangeRate: '1', actor: $this->owner, idempotencyKey: 'previous-balance',
        );
        $form = $collection ? Collection::class : SupplierPayment::class;
        $page = Livewire::test($form, [$collection ? 'invoice_id' : 'purchase_id' => $doc->id])
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '12.50')->set('exchange_rate', '3.50')
            ->set('allocations.1.allocated_amount', '35.00')->set('allocations.1.payment_currency_amount', '10.00')
            ->assertSetStrict('allocations.1.opening_trade_item_id', $opening->id)
            ->assertSee('2.50 USD')->assertSee('45.25 ILS');

        Livewire::test($form, [$collection ? 'customer_id' : 'vendor_id' => $party])
            ->call('useFullBalance')->assertSetStrict('amount', '145.25')
            ->set('amount', '45.25')->call('payRemaining', 1)->call('save')->assertHasNoErrors();

        $page->call('$refresh')->assertDontSee('45.25 ILS')->assertDontSee('2.50 USD')
            ->assertSetStrict('allocations.1.allocated_amount', '35.00')
            ->assertSetStrict('allocations.1.payment_currency_amount', '10.00')
            ->assertSee(__('money.unavailable'))->call('save')->assertHasErrors('allocations');
        $this->assertTrue($opening->refresh()->calculateOutstanding()->isZero());
        $this->assertTrue($doc->refresh()->calculateOutstanding()->isEqualTo('100'));
    }

    #[DataProvider('sides')]
    public function test_linked_amount_and_advance_are_separate_from_the_net_account_before_payment(bool $collection): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $party = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $link = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $side = $collection ? 'sales' : 'purchasing';

        Livewire::test($form, $party)->set('amount', '7.25')->call('save')->assertHasNoErrors();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test($form, $link)->set('amount', '75.00')
                ->assertSee(__("payment_entry.$side.amount"))->assertSee(__("payment_entry.$side.submit"))
                ->assertSee(__('payment_entry.this_invoice'))->assertSee('25.00 ILS')
                ->set('showPartyBalance', true)->assertSee(__("payment_entry.$side.due"))->assertSee('92.75 ILS')
                ->set('amount', '114.75')->assertSetStrict('allocatedTotal', '100.00')
                ->assertSetStrict('unallocatedAmount', '14.75')
                ->assertSee(__("payment_entry.$side.advance"))->assertSee('14.75 ILS');
            $this->assertSame(1, substr_count($page->html(false), 'type="submit"'));
        }
        $page->call('save')->assertHasNoErrors()->call('save')->assertHasNoErrors();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 2);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());
    }

    #[DataProvider('sides')]
    public function test_invalid_links_cannot_turn_into_an_unrelated_advance_or_be_retargeted(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $form = $collection ? Collection::class : SupplierPayment::class;
        $field = $collection ? 'customer_id' : 'vendor_id';
        $source = $collection ? 'invoice_id' : 'purchase_id';
        $party = $document->getAttribute($field);
        $otherParty = $collection ? $this->invoice('ILS', '1')->customer_id
            : app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_ar' => 'مورد آخر'])->id;

        foreach ([[$field => $otherParty, $source => $document->id], [$field => $party, $source => 999999]] as $params) {
            Livewire::test($form, $params)->assertSee(__('payment_entry.invalid_source'))
                ->assertDontSeeHtml('type="submit"')->set('amount', '22')->call('save')->assertHasErrors('allocations');
        }
        Livewire::test($form, [$source => $document->id])->set($field, $otherParty)->assertForbidden();

        $page = Livewire::test($form, [$field => $party])->set('amount', '12.50')->set('notes', 'Draft')
            ->set('allocations.0.allocated_amount', '10.00')->set('showPartyBalance', true);
        $key = $page->get('idempotency_key');
        $page->set($field, $party)->assertSetStrict('allocations.0.allocated_amount', '10.00')
            ->set($field, $otherParty)->assertSetStrict('showPartyBalance', false)
            ->assertSetStrict('amount', '12.50')->assertSetStrict('notes', 'Draft')
            ->assertSetStrict('idempotency_key', $key);
        $this->assertNotContains($document->id, array_column($page->get('allocations'), $collection ? 'sales_invoice_id' : 'purchase_id'));
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }

    #[DataProvider('sides')]
    public function test_invalid_rate_and_check_method_have_local_errors_and_do_not_post(bool $collection): void
    {
        $document = $collection ? $this->invoice() : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '14.00')
            ->set('exchange_rate', '3x')->assertHasErrors('exchange_rate')->assertSee(__('payment_entry.rate_error'))
            ->set('exchange_rate', '3.5')
            ->update([], ['payment_method' => 'check', 'money_account_id' => $this->usdBankAccount->id])
            ->set('exchange_rate', '3.5')
            ->call('save')->assertHasErrors('payment_method')->assertSee(__('payment_entry.check_error'))
            ->assertSetStrict('amount', '14.00');
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }

    #[DataProvider('sides')]
    public function test_balance_and_fx_are_redacted_then_revoked_entry_access_blocks_submission(bool $collection): void
    {
        $document = $collection ? $this->invoice() : $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $permission = $collection ? 'money.receipt.create' : 'money.vendor_payment.create';
        $actor = $this->customActor($collection ? [$permission, 'money.receipt.allocate'] : [$permission, 'purchasing.cost.view']);
        $this->activate($actor);
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
            ->set('money_account_id', $this->usdCashAccount->id)->set('amount', '25.00')
            ->set('exchange_rate', '3.65')->set('allocations.0.allocated_amount', '25.00')
            ->call('recalculateAllocations')->set('showPartyBalance', true)
            ->assertSetStrict('allocations.0.preview_fx', null)->assertDontSee(__('money.fx_preview'))
            ->assertDontSeeHtml('data-party-balance')->assertViewHas('partyBalances', []);
        $linked = Livewire::test($collection ? Collection::class : SupplierPayment::class, [
            $collection ? 'invoice_id' : 'purchase_id' => $document->id,
        ])->set('money_account_id', $this->ilsCashAccount->id)->set('amount', '35')
            ->set('allocations.0.allocated_amount', '10')->set('allocations.0.payment_currency_amount', '35')
            ->assertSetStrict('allocations.0.preview_fx', null)->assertDontSee(__('money.fx_preview'))
            ->assertDontSeeHtml('data-party-balance')->assertSee('90.00 USD');
        $actor->roles->firstOrFail()->revokePermissionTo($permission);
        $linked->set('amount', '50')->assertForbidden();
        $page->call('save')->assertForbidden();
        $this->assertSame(0, $collection ? CustomerPayment::count() : VendorPayment::count());
    }

    #[DataProvider('sides')]
    public function test_missing_method_preserves_same_party_manual_allocations_until_a_valid_account_is_chosen(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = $collection ? ['customer_id' => $document->customer_id] : ['vendor_id' => $document->vendor_id];
        MoneyAccount::where('company_id', $this->company->id)->where('account_type', 'bank')->update(['is_active' => false]);

        $firstTill = MoneyAccount::where('company_id', $this->company->id)->where('account_type', 'cash')
            ->where('is_active', true)->where('currency_code', 'ILS')->orderBy('id')->firstOrFail();
        foreach ([$this->usdCashAccount, $firstTill] as $account) {
            $foreign = $account->currency_code === 'USD';
            $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
                ->set('money_account_id', $account->id)->set('amount', '16.12')->set('reference_number', 'A-441')
                ->set('allocations.0.allocated_amount', $foreign ? '42.2000' : '12.84');
            if ($foreign) {
                $page->set('exchange_rate', '3.5')->set('allocations.0.payment_currency_amount', '12.84');
            }
            $page->set('payment_method', 'bank_transfer')->assertSetStrict('money_account_id', null)
                ->call('save')->assertHasErrors('money_account_id')
                ->set('payment_method', 'cash')->assertSetStrict('money_account_id', $account->id)
                ->assertSetStrict('amount', '16.12')->assertSetStrict('reference_number', 'A-441')
                ->assertSetStrict('allocations.0.allocated_amount', $foreign ? '42.2000' : '12.84')
                ->assertSetStrict('unallocatedAmount', '3.28');
            if ($foreign) {
                $page->assertSetStrict('exchange_rate', '')->assertSetStrict('allocations.0.payment_currency_amount', '12.84');
            }
            $page->set('payment_method', 'bank_transfer')->set($collection ? 'customer_id' : 'vendor_id', null)
                ->set('payment_method', 'cash')->assertSetStrict('allocations', []);
        }
        $this->assertSame(0, $collection ? CustomerPayment::count() : VendorPayment::count());
    }

    #[DataProvider('sides')]
    public function test_incomplete_or_negative_foreign_allocations_never_post_an_unintended_advance(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
            ->set('money_account_id', $this->usdCashAccount->id)->set('exchange_rate', '3.5')->set('amount', '10.00');

        foreach ([['0', '10'], ['', '10'], ['-2', '10'], ['-2', ''], ['20', '-1'], ['20', '0']] as [$debt, $payment]) {
            $page->set('allocations.0.allocated_amount', $debt)->set('allocations.0.payment_currency_amount', $payment)
                ->call('save')->assertHasErrors('allocations')->assertSetStrict('amount', '10.00');
            $this->assertSame(0, $collection ? CustomerPayment::count() : VendorPayment::count());
        }
        $page->set('allocations.0.allocated_amount', '')->set('allocations.0.payment_currency_amount', '0')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(1, $collection ? CustomerPayment::count() : VendorPayment::count());
    }

    public function test_create_only_clerk_can_confirm_a_standalone_advance_without_invoice_access(): void
    {
        $invoice = $this->invoice('ILS', '1');
        $this->activate($this->customActor(['money.receipt.create']));
        $party = ['customer_id' => $invoice->customer_id];
        Livewire::test(Collection::class, ['invoice_id' => $invoice->id])->assertForbidden();
        Livewire::test(Collection::class, $party)->call('autoAllocate')->assertForbidden();
        Livewire::test(Collection::class, $party)->set('allocations.0.allocated_amount', '1')->assertForbidden();
        Livewire::test(Collection::class, $party)->call('payRemaining', 0)->assertForbidden();
        Livewire::test(Collection::class, $party)->call('useFullBalance')->assertForbidden();
        $page = Livewire::test(Collection::class, $party)->set('amount', '13.72');
        $snapshot = $page->__get('snapshot');
        $page
            ->assertSetStrict('allocations', [])->assertDontSee($invoice->invoice_number)
            ->assertDontSee(__('payment_entry.apply'))->assertDontSeeHtml(route('payments.index'))
            ->call('save')->assertHasNoErrors()->assertRedirect(route('dashboard'));
        $page->__set('snapshot', $snapshot);
        $page->call('$refresh')->assertSee(__('payment_entry.already_recorded'))
            ->assertDontSee(CustomerPayment::sole()->public_id)->assertDontSee($invoice->invoice_number)
            ->assertDontSeeHtml('type="submit"')->assertSeeHtml(route('dashboard'));
        $this->assertSame('13.720000', (string) CustomerPayment::sole()->amount);
        $this->assertSame('100.000000', (string) $invoice->fresh()->calculateOutstanding());
    }

    public function test_revoking_the_allocation_grant_cannot_convert_an_existing_selection_into_an_advance(): void
    {
        $invoice = $this->invoice('ILS', '1');
        $clerk = $this->customActor(['money.receipt.create', 'money.receipt.allocate']);
        $this->activate($clerk);
        $page = Livewire::test(Collection::class, ['customer_id' => $invoice->customer_id])
            ->set('amount', '11.00')->set('allocations.0.allocated_amount', '11.00');
        $clerk->roles->sole()->revokePermissionTo('money.receipt.allocate');
        $page->call('save')->assertForbidden();
        $this->assertSame(0, CustomerPayment::count());
    }

    #[DataProvider('sides')]
    public function test_three_decimal_register_and_payment_rows_agree_with_available_credit(bool $collection): void
    {
        $document = $collection ? $this->invoice('JOD', '5', '1.234') : $this->createAndPostPurchase([
            'currency_code' => 'JOD', 'exchange_rate' => '5', 'lines' => [['unit_cost' => '1.234', 'quantity' => '1']],
        ]);
        Livewire::test($collection ? InvoiceIndex::class : PurchaseIndex::class)
            ->assertSee('1.234 JOD')->assertDontSee('1.23 JOD');

        $form = $collection ? Collection::class : SupplierPayment::class;
        $detail = $collection ? CollectionDetail::class : SupplierPaymentDetail::class;
        Livewire::test($form, [$collection ? 'invoice_id' : 'purchase_id' => $document->id])
            ->set('money_account_id', $this->jodCashAccount->id)->set('exchange_rate', '5')
            ->set('amount', '1.238')->assertSetStrict('unallocatedAmount', '0.004')
            ->call('save')->assertHasNoErrors();
        $payment = $collection ? CustomerPayment::sole() : VendorPayment::sole();
        $this->assertSame('0.004000', $payment->unallocated_amount);
        $this->assertTrue($document->refresh()->calculateOutstanding()->isZero());

        $page = Livewire::test($detail, ['publicId' => $payment->public_id])
            ->assertSeeHtmlInOrder(['>1.238</bdi>', '>1.234</bdi>', '>0.004</bdi>', '>1.234 JOD</bdi>', '>1.238 JOD</span>'])
            ->assertDontSee('1.23 JOD')->assertDontSee('1.24 JOD');
        $this->assertSame(2, substr_count($page->html(false), __('money.payment_consumed').': <bdi dir="ltr">1.234 JOD</bdi>'));
    }

    #[DataProvider('sides')]
    public function test_unallocated_payment_shows_the_same_small_credit_in_the_empty_row_and_total(bool $collection): void
    {
        $party = $collection ? ['customer_id' => $this->invoice('JOD', '5')->customer_id] : ['vendor_id' => $this->vendor->id];
        Livewire::test($collection ? Collection::class : SupplierPayment::class, $party)
            ->set('money_account_id', $this->jodCashAccount->id)->set('exchange_rate', '5')
            ->set('amount', '0.004')->call('save')->assertHasNoErrors();
        $payment = $collection ? CustomerPayment::sole() : VendorPayment::sole();
        $this->assertSame('0.004000', $payment->unallocated_amount);
        Livewire::test($collection ? CollectionDetail::class : SupplierPaymentDetail::class, ['publicId' => $payment->public_id])
            ->assertSeeHtmlInOrder(['>0.004</bdi>', '>0.00</bdi>', '>0.004</bdi>', '0.004 JOD', '>0.004 JOD</span>'])
            ->assertDontSee('0.00 JOD');
    }

    #[DataProvider('sides')]
    public function test_pay_remaining_consumes_exact_three_decimal_debt_without_creating_a_fractional_advance(bool $collection): void
    {
        Currency::firstOrCreate(['code' => 'KWD'], ['name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'minor_units' => 3, 'active' => true]);
        $this->company->currencies()->updateOrCreate(['currency_code' => 'KWD'], ['enabled' => true, 'is_base' => false]);
        $account = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => MoneyAccount::TYPE_CASH, 'currency_code' => 'KWD', 'name_ar' => 'صندوق كويتي',
        ]);
        foreach (['1.236', '1.234'] as $amount) {
            $doc = $collection ? $this->invoice('KWD', '10.0001', $amount) : $this->createAndPostPurchase([
                'currency_code' => 'KWD', 'exchange_rate' => '10.0001', 'lines' => [['unit_cost' => $amount, 'quantity' => '1']],
            ]);
            $params = $collection ? ['customer_id' => $doc->customer_id] : ['vendor_id' => $doc->vendor_id];
            Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
                ->set('money_account_id', $account->id)->set('exchange_rate', '10.0001')
                ->set('amount', $amount === '1.236' ? '0.01' : '')
                ->assertSeeHtml('data-minimum="0.001"')->assertSeeHtml('data-localized-decimal')->assertSee($amount.' KWD')
                ->call('payRemaining', 0)->assertHasNoErrors()->assertSetStrict('amount', $amount)
                ->assertSetStrict('allocatedTotal', $amount)->assertSetStrict('unallocatedAmount', '0.000')
                ->call('save')->assertHasNoErrors();
            $payment = $collection ? CustomerPayment::latest('id')->firstOrFail() : VendorPayment::latest('id')->firstOrFail();
            $this->assertSame($amount.'000', (string) $payment->amount);
            $this->assertTrue($doc->fresh()->calculateOutstanding()->isZero());
        }
    }

    #[DataProvider('sides')]
    public function test_three_decimal_opening_items_settle_without_an_extra_bill_or_credit(bool $collection): void
    {
        $party = $collection ? Customer::create(['company_id' => $this->company->id, 'name_ar' => 'ذمم سابقة',
            'active' => true, 'created_by' => $this->owner->id]) : $this->vendor;
        foreach (['BHD', 'OMR'] as $currency) {
            Currency::firstOrCreate(['code' => $currency], ['name' => $currency, 'symbol' => $currency, 'minor_units' => 3, 'active' => true]);
            $this->company->currencies()->updateOrCreate(['currency_code' => $currency], ['enabled' => true, 'is_base' => false]);
            $account = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
                'account_type' => 'cash', 'currency_code' => $currency, 'name_ar' => 'صندوق '.$currency,
            ]);
            $item = app(PostOpeningTradeItemAction::class)->execute(
                company: $this->company, side: $collection ? OpeningTradeItem::SIDE_CUSTOMER : OpeningTradeItem::SIDE_VENDOR,
                partyId: $party->id, openingDate: '2026-09-10', amount: '5.236',
                currencyCode: $currency, exchangeRate: '8.0500', actor: $this->owner,
                idempotencyKey: 'brought-forward-'.$currency, originalReference: 'BF-'.$currency,
            );
            $params = [$collection ? 'customer_id' : 'vendor_id' => $party->id];
            Livewire::test($collection ? Collection::class : SupplierPayment::class, $params)
                ->set('money_account_id', $account->id)->set('exchange_rate', '8.0500')
                ->assertSetStrict('allocations.0.opening_trade_item_id', $item->id)
                ->call('useFullBalance')->assertHasNoErrors()->assertSetStrict('amount', '5.236')
                ->set('amount', '1x')->call('payRemaining', 0)->assertHasErrors('amount')
                ->assertSetStrict('amount', '1x')->assertSetStrict('allocations.0.allocated_amount', '0.00')
                ->set('amount', '')->call('payRemaining', 0)->assertHasNoErrors()->assertSetStrict('amount', '5.236')
                ->assertSetStrict('unallocatedAmount', '0.000')->call('save')->assertHasNoErrors();
            $this->assertTrue($item->fresh()->calculateOutstanding()->isZero());
            $payment = $collection ? CustomerPayment::latest('id')->firstOrFail() : VendorPayment::latest('id')->firstOrFail();
            $this->assertSame('0.000000', (string) $payment->unallocated_amount);
        }
        $this->assertDatabaseCount($collection ? 'sales_invoices' : 'purchases', 0);
    }

    #[DataProvider('sides')]
    public function test_a_linked_form_cannot_be_submitted_after_switching_company(bool $collection): void
    {
        $document = $collection ? $this->invoice('ILS', '1') : $this->createAndPostPurchase();
        $params = [$collection ? 'invoice_id' : 'purchase_id' => $document->id];
        $page = Livewire::test($collection ? Collection::class : SupplierPayment::class, $params);
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        setPermissionsTeamId($other->id);
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $page->call('save')->assertForbidden();
        $this->assertDatabaseCount($collection ? 'customer_payments' : 'vendor_payments', 0);
    }
}
