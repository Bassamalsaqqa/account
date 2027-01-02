<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Models\Customer;
use App\Models\ProductBarcode;
use App\Models\SalesInvoice;
use DOMDocument;
use DOMXPath;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class CompactSaleTest extends Phase5ETestCase
{
    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_two_units_and_receipt_keep_the_existing_credit_and_draft_workflow(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'بقالة الندى',
            'name_en' => 'Nada Grocery',
            'default_currency_code' => 'ILS',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        $form = Livewire::test(InvoiceForm::class)
            ->assertSet('settlement.mode', 'unpaid')
            ->assertSee(__('sales.invoice_empty'))
            ->assertDontSeeHtml('data-document-total')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(true)
            ->set('lines.0.quantity', '2')
            ->call('recalculate')
            ->assertSetStrict('previewGrandTotal', '85.00')
            ->set('settlement.mode', 'full')
            ->assertSetStrict('settlement.amount', '85.00')
            ->set('settlement.amount', '100.00')
            ->assertSee(__('sales.invoice_received'))
            ->assertSee(__('sales.give_change'))->assertSee(__('sales.keep_credit'))
            ->assertSee('15.00 ILS')
            ->assertDontSeeHtml('id="settlement-invoice_amount"');

        $key = $form->get('lines.0.row_key');
        $html = $form->html(false);
        $this->assertSame(1, substr_count($html, 'data-mobile-actions'));
        $this->assertSame(1, substr_count($html, 'data-row-mutation-action @click="handleSaveDraft()"'));
        $this->assertSame(1, substr_count($html, "enqueueDocumentOperation(\$wire, 'saveAndConfirm', [true])"));
        $this->assertSame(1, substr_count($html, 'id="invoice-line-'.$key.'-quantity"'));
        $this->assertSame(1, substr_count($html, 'id="settlement-amount"'));
        $this->assertSame(1, substr_count($html, 'id="settlement-mode-partial"'));
        $this->assertSame(1, substr_count($html, 'id="settlement-mode-unpaid"'));
        $this->assertSame(1, substr_count($html, 'id="settlement-mode-full"'));
        $form->assertSeeHtmlInOrder([
            'id="invoice-product-search"', 'data-document-row="'.$key.'"',
            'id="invoice-optional-details"', 'data-document-total', 'id="settlement-mode-unpaid"',
            'id="settlement-amount"', 'id="invoice-actions"',
        ]);

        // A missing customer must not destroy the cart or reinterpret the receipt amount.
        $form->call('saveAndConfirm')->assertHasErrors('customer_id')
            ->assertSet('lines.0.row_key', $key)
            ->assertSetStrict('lines.0.quantity', '2')
            ->assertSetStrict('settlement.amount', '100.00');
        $this->assertDatabaseCount('sales_invoices', 0);

        $form->set('customer_id', $customer->id)
            ->set('warehouse_id', $this->warehouse->id)
            ->set('settlement.money_account_id', (string) $this->ilsCashAccount->id)
            ->set('cashExcess', 'credit')
            ->call('save', true)->assertHasNoErrors()
            ->assertSet('showPreview', true)
            ->assertSetStrict('previewData.stock_availability.products.0.product_name', $this->product->displayName())
            ->assertSetStrict('previewData.settlement.unallocated_payment_amount', '15.000000')
            ->assertSetStrict('previewData.settlement.outstanding_invoice_amount', '0.000000')
            ->assertDontSeeHtml('id="invoice-actions"')
            ->assertSeeHtml('wire:click.prevent="cancelPreview"')
            ->call('cancelPreview')
            ->assertSetStrict('settlement.amount', '100.00')
            ->assertSeeHtml('id="invoice-actions"');

        $draft = SalesInvoice::sole();
        $form->assertSeeHtml('id="document-back" href="'.route('invoices.show', $draft->public_id).'"')
            ->assertSee(__('workflow.discard_changes_impact'))
            ->assertDontSee(__('workflow.discard_draft_title'));
        $this->assertTrue($draft->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
        Livewire::test(InvoiceForm::class, ['publicId' => $draft->public_id])
            ->assertCount('lines', 1)
            ->assertSet('lines.0.product_unit_id', $this->unit->id)
            ->assertSetStrict('lines.0.unit_price', '42.50')
            ->assertSetStrict('lines.0.quantity', '2')
            ->assertSetStrict('previewGrandTotal', '85.00')
            ->assertSeeHtml('data-touch-stepper')
            ->set('settlement.mode', 'partial')
            ->set('settlement.amount', '20.00')
            ->assertSeeHtml('id="settlement-prospective-summary"')
            ->assertSee('65.00 ILS')
            ->assertDontSee(__('sales.invoice_excess_credit'))
            ->assertDontSee(__('sales.give_change'))
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(true)->assertCount('lines', 1)
            ->assertSetStrict('previewGrandTotal', '127.50');

        // The repeat is an edit in the browser. The stored draft is unchanged.
        $this->assertSame('2.000000', (string) $draft->lines()->sole()->quantity);
    }

    public function test_repeating_a_selection_increments_only_a_matching_invoice_line(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $cart = Livewire::test(InvoiceForm::class);
        $key = $cart->get('lines.0.row_key');
        $cart->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(true)->assertCount('lines', 1)
            ->assertSetStrict('lines.0.quantity', '2')->assertSet('lines.0.row_key', $key)
            ->assertSetStrict('previewGrandTotal', '85.00')
            ->set('lines.0.unit_price', '39.25')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertCount('lines', 2)->assertSetStrict('lines.0.unit_price', '39.25')
            ->assertSetStrict('lines.1.unit_price', '42.50')
            ->set('lines.1.item_description', 'Separate packing')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertCount('lines', 3)->assertSetStrict('lines.1.quantity', '1')
            ->set('lines.2.quantity', '1e2')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(false)->assertHasErrors('lines.2.quantity')
            ->assertCount('lines', 3)->assertSetStrict('lines.2.quantity', '1e2');
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_repeating_a_selection_respects_unit_precision_and_decimal_price_equivalence(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $this->unit->unit->update(['allows_fraction' => false, 'decimal_places' => 0]);
        $cart = Livewire::test(InvoiceForm::class)
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('lines.0.unit_price', '42.500000')
            ->set('lines.0.quantity', '1.5')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(false)->assertHasErrors('lines.0.quantity')
            ->assertCount('lines', 1)->assertSetStrict('lines.0.quantity', '1.5');

        $this->unit->unit->update(['allows_fraction' => true, 'decimal_places' => 3]);
        $cart->set('lines.0.quantity', '1.125')
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->assertReturned(true)->assertHasNoErrors('lines.0.quantity')
            ->assertCount('lines', 1)->assertSetStrict('lines.0.quantity', '2.125')
            ->assertSetStrict('lines.0.unit_price', '42.500000');
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_exact_scan_and_quick_create_return_to_the_same_cart_with_distinct_row_keys(): void
    {
        ProductBarcode::create([
            'company_id' => $this->company->id, 'product_id' => $this->product->id,
            'unit_id' => $this->unit->unit_id, 'barcode' => 'COMPACT-01', 'type' => 'code128', 'is_primary' => true,
        ]);
        $form = Livewire::test(InvoiceForm::class);
        $starter = $form->get('lines.0.row_key');
        $form->call('scanCameraBarcode', 'COMPACT-01')
            ->assertHasNoErrors()->assertSet('lines.0.row_key', $starter)
            ->assertSet('lines.0.product_unit_id', $this->unit->id)
            ->set('lines.0.quantity', '2')
            ->set('lines.0.unit_price', '42.50')
            ->set('notes', 'Deliver tomorrow')
            ->call('openQuickProductModal')->call('closeQuickProductModal')
            ->assertSet('showQuickProductModal', false)->assertCount('lines', 1)
            ->call('openQuickProductModal')
            ->set('quick_product_name_ar', 'صنف جديد')
            ->set('quick_product_sku', 'COMPACT-02')
            ->set('quick_product_base_unit_id', $this->unit->unit_id)
            ->call('saveQuickProduct')->assertHasNoErrors()
            ->assertDispatched('quick-product-created')
            ->assertSet('showQuickProductModal', false)
            ->assertCount('lines', 2)
            ->assertSet('lines.0.row_key', $starter)
            ->assertSetStrict('lines.0.quantity', '2')
            ->assertSetStrict('lines.0.unit_price', '42.50')
            ->assertSet('notes', 'Deliver tomorrow');
        $created = $form->get('lines.1.row_key');
        $this->assertNotSame($starter, $created);
        $form->call('removeLine', $starter)
            ->assertSet('lines.0.row_key', $created)
            ->assertSeeHtml('id="invoice-line-'.$created.'-quantity"')
            ->assertDontSeeHtml('id="invoice-line-'.$starter.'-quantity"')
            ->call('removeLine', $created)
            ->assertCount('lines', 0)
            ->assertSee(__('sales.invoice_empty'))
            ->call('quickAddProduct', $this->product->id)
            ->assertReturned(true)->assertCount('lines', 1)
            ->assertSeeHtml('data-touch-stepper');
        $this->assertDatabaseCount('sales_invoices', 0);
    }

    public function test_description_only_items_reuse_the_starter_and_remain_visible_when_zero_priced(): void
    {
        $form = Livewire::test(InvoiceForm::class);
        $starter = $form->get('lines.0.row_key');
        $form->call('addLine', true)
            ->assertCount('lines', 1)
            ->assertSet('descriptionRowKey', $starter)
            ->assertSeeHtml('id="invoice-line-'.$starter.'-item-description"')
            ->set('lines.0.item_description', 'Delivery')
            ->call('recalculate')
            ->assertSet('documentTotalsValid', true)
            ->assertSeeHtml('data-document-row="'.$starter.'"')
            ->call('quickAddProduct', $this->product->id)
            ->assertCount('lines', 2)
            ->assertSet('lines.0.item_description', 'Delivery')
            ->assertSet('lines.1.product_id', $this->product->id);
    }

    public function test_draft_and_confirmation_controls_use_only_the_actors_permissions(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'المحل',
            'name_en' => 'Shop', 'created_by' => $this->owner->id]);
        foreach ([false, true] as $canPost) {
            $grants = ['sales.invoice.view', 'sales.invoice.create', 'customers.view'];
            if ($canPost) {
                $grants[] = 'sales.invoice.post';
            }
            $this->activate($this->customActor($grants));
            $form = Livewire::test(InvoiceForm::class)
                ->call('quickAddProduct', $this->product->id)
                ->assertReturned(true)
                ->assertDontSeeHtml('wire:click="openQuickProductModal"')
                ->assertDontSeeHtml('wire:click="openQuickCustomerModal"')
                ->assertDontSeeHtml('wire:click="toggleDiscountControl"')
                ->assertDontSeeHtml('id="settlement-mode-full"')
                ->assertDontSee(__('sales.describe_unlisted_item'));
            $document = new DOMDocument;
            $document->loadHTML($form->html(false), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query("//input[contains(@id, '-unit-price') and @readonly]")->length);
            $this->assertSame(1, $xpath->query('//*[@data-mobile-actions]')->length);
            $this->assertSame(1, $xpath->query("//*[@data-mobile-actions]//button[contains(concat(' ',normalize-space(@class),' '), ' bg-primary ')]")->length);
            $this->assertSame((int) $canPost, $xpath->query('//button[@data-mobile-confirm]')->length);
            $this->assertSame($canPost ? 2 : 1, $xpath->query('//*[@data-mobile-actions]//button')->length);
            $form->set('customer_id', $customer->id)->call('saveDraft')->assertHasNoErrors()->assertRedirect();
            $this->assertTrue(SalesInvoice::latest('id')->firstOrFail()->isDraft());
            if (! $canPost) {
                Livewire::test(InvoiceForm::class)->call('saveAndConfirm')->assertForbidden();
            }
        }
    }

    public function test_selecting_a_customer_cannot_reinterpret_prices_and_manual_switch_requires_review(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'التجارة',
            'name_en' => 'Trade', 'default_currency_code' => 'USD', 'created_by' => $this->owner->id]);
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            Livewire::test($component)->set('customer_id', $customer->id)->assertSet('currency_code', 'USD');
            $form = Livewire::test($component)->call('quickAddProduct', $this->product->id, $this->unit->id)
                ->set('lines.0.quantity', '2')->set('customer_id', $customer->id)
                ->assertSetStrict('currency_code', 'ILS')->assertSetStrict('lines.0.unit_price', '42.50')
                ->assertSee(__('sales.currency_kept', ['currency' => 'ILS', 'preferred' => 'USD']))
                ->set('currency_code', 'USD')->set('exchange_rate', '3.5')
                ->call('saveDraft')->assertHasErrors('currency_code')
                ->call('applyCataloguePrices')->assertHasNoErrors()
                ->assertSetStrict('lines.0.unit_price', '12.14')->assertSetStrict('lines.0.quantity', '2')
                ->assertSetStrict('lines.0.product_unit_id', $this->unit->id);
            $form->set('lines.0.unit_price', '14.25')->set('currency_code', 'ILS')
                ->assertSetStrict('lines.0.unit_price', '14.25')->call('acceptEnteredPrices')
                ->assertSetStrict('lines.0.unit_price', '14.25')->call('saveDraft')->assertHasNoErrors()->assertRedirect();
        }
    }

    public function test_clerk_cannot_accept_an_unreviewed_foreign_price_as_a_manual_price(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $this->activate($this->customActor(['sales.invoice.view', 'sales.invoice.create', 'customers.view']));
        Livewire::test(InvoiceForm::class)->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('currency_code', 'USD')->set('exchange_rate', '3.5')
            ->assertDontSeeHtml('wire:click="acceptEnteredPrices"')->call('acceptEnteredPrices')->assertForbidden();
    }

    public function test_clerk_cannot_keep_a_stale_catalogue_price_after_an_exchange_correction(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $this->activate($this->customActor(['sales.invoice.view', 'sales.invoice.create', 'customers.view']));
        Livewire::test(InvoiceForm::class)->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('currency_code', 'USD')->set('exchange_rate', '3.50')
            ->call('applyCataloguePrices')->set('exchange_rate', '')
            ->assertSet('documentTotalsValid', false)->set('exchange_rate', '3.5000')
            ->assertSet('documentTotalsValid', true)->set('exchange_rate', '4')
            ->assertSet('documentTotalsValid', false)->assertSetStrict('lines.0.unit_price', '12.14')
            ->assertDontSeeHtml('wire:click="acceptEnteredPrices"')->call('acceptEnteredPrices')->assertForbidden();
    }

    public function test_exchange_correction_requires_new_catalogue_review_without_silent_repricing(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            $form = Livewire::test($component)->call('quickAddProduct', $this->product->id, $this->unit->id)
                ->set('currency_code', 'USD')->set('exchange_rate', '3.50')
                ->call('applyCataloguePrices')->assertHasNoErrors()
                ->assertSetStrict('lines.0.unit_price', '12.14');
            // Commit each native change, even when a pending restore makes blur look clean.
            $form->assertSeeHtml('wire:model.lazy="exchange_rate"')
                ->set('exchange_rate', '3.5000')->assertSet('documentTotalsValid', true)
                ->assertSeeHtml('data-document-total')
                ->assertSeeHtml('data-preview-rate="3.5000"')
                ->assertSeeHtml('data-preview-currency="USD"')
                ->assertSee(__('refinement.updating_balance'));

            // Both document totals and the line sum share the current preview guard. Actions stay outside.
            $document = new DOMDocument;
            $document->loadHTML($form->html(false), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $guard = "//*[@*[name()='x-bind:style' and .='previewVisibility']]";
            $this->assertSame(2, $xpath->query($guard.'//*[@data-document-total]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-mobile-actions]'.$guard.'//*[@data-document-total]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-document-row]'.$guard)->length);
            $this->assertSame(0, $xpath->query($guard.'//button')->length);

            $form->set('exchange_rate', '4.00')->assertSet('documentTotalsValid', false)
                ->assertSeeHtml('data-preview-rate="4.00"')
                ->assertSetStrict('lines.0.unit_price', '12.14')
                ->assertSee(__('sales.price_currency_changed', ['to' => 'USD']))
                ->assertDontSeeHtml('data-document-total')->assertSee(__('mobile.total_unavailable_short'));

            // A superseded response must not insert a visible review above the focused discount button.
            $document->loadHTML($form->html(false), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $review = "//section[@x-cloak and @x-show='previewCurrent']";
            $this->assertSame(1, $xpath->query($review."//*[@role='status']")->length);
            foreach (['applyCataloguePrices', 'acceptEnteredPrices'] as $action) {
                $this->assertSame(1, $xpath->query($review."//button[@*[name()='wire:click' and .='{$action}']]")->length);
            }
            $this->assertSame(0, $xpath->query($review.'//input')->length);

            $form->set('exchange_rate', '0')->call('applyCataloguePrices')->assertHasErrors('exchange_rate')
                ->set('exchange_rate', '4.00')->assertHasNoErrors('exchange_rate')
                ->assertSet('documentTotalsValid', false)
                ->call('applyCataloguePrices')->assertHasNoErrors()
                ->assertSetStrict('lines.0.unit_price', '10.63')->assertSet('documentTotalsValid', true)
                ->assertSee('10.63 USD');

            // A save bundled with the next rate edit must still require review.
            $form->update([['method' => 'saveDraft', 'params' => []]], ['exchange_rate' => '3.75'])
                ->assertHasErrors(['currency_code' => __('sales.check_prices')]);
        }
    }

    public function test_exchange_restoration_clears_only_resolved_price_review_errors(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            $form = Livewire::test($component)->call('quickAddProduct', $this->product->id, $this->unit->id)
                ->set('currency_code', 'USD')->set('exchange_rate', '3.50')->call('applyCataloguePrices')
                ->call('saveDraft')->assertHasErrors('customer_id')
                ->set('exchange_rate', '4.00')->call('saveDraft')
                ->assertHasErrors(['currency_code' => __('sales.check_prices')])
                ->set('exchange_rate', '3.5000')->assertHasNoErrors('currency_code')
                ->assertDontSee(__('sales.check_prices'))->assertSeeHtml('data-document-total')
                ->assertHasErrors('customer_id')->assertSetStrict('lines.0.unit_price', '12.14');

            // Returning to the same rate cannot approve a changed set of lines.
            $form->set('exchange_rate', '4.00')->assertSet('documentTotalsValid', false)
                ->assertSee(__('sales.price_currency_changed', ['to' => 'USD']))
                ->assertDontSeeHtml('data-document-total')->assertSee(__('mobile.total_unavailable_short'))
                ->call('addLine')->call('applyCataloguePrices')
                ->assertHasErrors(['currency_code' => __('sales.some_prices_missing')])
                ->set('exchange_rate', '3.50')->assertSet('documentTotalsValid', false)
                ->assertHasErrors(['currency_code' => __('sales.some_prices_missing')])
                ->call('removeLine', 1)->assertHasNoErrors('currency_code')
                ->assertSet('documentTotalsValid', true)->assertSee('12.14 USD');
        }
    }

    public function test_switching_back_after_editing_a_line_does_not_skip_price_review(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            Livewire::test($component)->call('quickAddProduct', $this->product->id, $this->unit->id)
                ->set('currency_code', 'USD')->set('exchange_rate', '3.5')
                ->set('lines.0.unit_price', '14.25')->set('currency_code', 'ILS')
                ->call('saveDraft')->assertHasErrors('currency_code')
                ->call('applyCataloguePrices')->assertHasNoErrors()->assertSetStrict('lines.0.unit_price', '42.50');
        }
    }

    public function test_warehouse_stock_is_available_while_a_foreign_exchange_rate_is_missing(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        Livewire::test(InvoiceForm::class)
            ->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('currency_code', 'USD')->assertSetStrict('exchange_rate', '')
            ->set('warehouse_id', $this->warehouse->id)
            ->assertSet('lines.0.product_id', $this->product->id)->assertSetStrict('documentTotalsValid', false)
            ->call('applyCataloguePrices')->assertHasErrors('exchange_rate');
    }

    public function test_create_and_post_without_edit_can_review_credit_but_not_rewrite_the_saved_invoice(): void
    {
        $this->createAndPostPurchase();
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'المحل', 'name_en' => 'Shop',
            'created_by' => $this->owner->id]);
        $this->activate($this->customActor(['sales.invoice.view', 'sales.invoice.create', 'sales.invoice.post',
            'customers.view', 'money.receipt.create', 'money.receipt.allocate']));
        $form = Livewire::test(InvoiceForm::class)->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('lines.0.quantity', '2')->set('customer_id', $customer->id)
            ->assertSetStrict('previewGrandTotal', '85.00')
            ->set('warehouse_id', $this->warehouse->id)->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $this->ilsCashAccount->id)
            ->set('settlement.amount', '100.00')->set('cashExcess', 'credit')
            ->call('saveAndConfirm')->assertStatus(200)->assertHasNoErrors()
            ->assertSet('showPreview', true)
            ->assertSetStrict('previewData.settlement.unallocated_payment_amount', '15.000000');
        $saved = SalesInvoice::sole();
        $this->assertTrue($saved->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
        Livewire::test(InvoiceForm::class, ['publicId' => $saved->public_id])->assertForbidden();
        $form->call('confirmPost')->assertRedirect(route('invoices.show', $saved->public_id));
        $this->assertTrue($saved->fresh()->isPosted());
        $this->assertDatabaseCount('customer_payments', 1);
    }

    public function test_customer_and_currency_in_one_request_preserve_price_review_in_either_order(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'المحل', 'name_en' => 'Shop',
            'default_currency_code' => 'ILS', 'created_by' => $this->owner->id]);
        $updates = ['customer_id' => $customer->id, 'currency_code' => 'ILS'];
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            foreach ([$updates, array_reverse($updates, true)] as $batch) {
                $form = Livewire::test($component)->set('currency_code', 'USD')->set('exchange_rate', '3.50')
                    ->call('quickAddProduct', $this->product->id, $this->unit->id)
                    ->set('lines.0.unit_price', '42.50')->set('discount_type', 'fixed')->set('discount_value', '5')
                    ->call('recalculate')->assertSet('documentTotalsValid', true);
                $form->update([], $batch)
                    ->assertSetStrict('currency_code', 'ILS')->assertSet('documentTotalsValid', false)
                    ->assertSetStrict('discount_value', '0')->assertSetStrict('lines.0.unit_price', '42.50')
                    ->call('saveDraft')->assertHasErrors('currency_code')
                    ->call('applyCataloguePrices')->assertSet('documentTotalsValid', true);
            }
        }
    }

    public function test_foreign_rate_is_required_before_a_price_dependent_selection(): void
    {
        $this->unit->update(['default_sale_price_base' => '42.50']);
        foreach ([InvoiceForm::class, QuotationForm::class] as $component) {
            $form = Livewire::test($component)->call('quickAddProduct', $this->product->id, $this->unit->id)
                ->set('currency_code', 'USD')->assertSetStrict('exchange_rate', '');
            $form->call('changeUnit', 0, $this->unit->id)->assertHasErrors('exchange_rate')
                ->assertSetStrict('lines.0.unit_price', '42.50')
                ->call('selectProduct', 0, $this->product->id, $this->unit->id)->assertHasErrors('exchange_rate')
                ->assertSet('lines.0.product_unit_id', $this->unit->id)
                ->call('quickAddProduct', $this->product->id, $this->unit->id)->assertHasErrors('exchange_rate')
                ->assertCount('lines', 1)->set('exchange_rate', '3.50')->call('applyCataloguePrices')
                ->assertHasNoErrors()->assertSetStrict('lines.0.unit_price', '12.14');
        }
    }

    public function test_creator_without_edit_can_correct_a_short_payment_before_any_draft_is_saved(): void
    {
        $this->createAndPostPurchase();
        $this->unit->update(['default_sale_price_base' => '42.50']);
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'المحل', 'name_en' => 'Shop',
            'created_by' => $this->owner->id]);
        $this->activate($this->customActor(['sales.invoice.view', 'sales.invoice.create', 'sales.invoice.post',
            'customers.view', 'money.receipt.create', 'money.receipt.allocate']));
        $form = Livewire::test(InvoiceForm::class)->call('quickAddProduct', $this->product->id, $this->unit->id)
            ->set('lines.0.quantity', '2')->set('customer_id', $customer->id)
            ->set('warehouse_id', $this->warehouse->id)->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $this->ilsCashAccount->id)
            ->set('settlement.amount', '75.00')->call('saveAndConfirm')
            ->assertHasErrors('settlement.amount')->assertSetStrict('settlement.amount', '75.00')
            ->assertSet('isEditing', false);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $form->set('settlement.amount', '85.00');
        $lostAcknowledgement = clone $form;
        $form->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect();
        $saved = SalesInvoice::sole();
        $this->assertTrue($saved->isPosted());
        $lostAcknowledgement->call('saveAndConfirm')->assertRedirect(route('invoices.show', $saved->public_id));
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseCount('customer_payments', 1);
    }
}
