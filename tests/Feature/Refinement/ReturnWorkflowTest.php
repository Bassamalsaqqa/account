<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Livewire\Pages\Purchasing\PurchaseReturnDetail;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Livewire\Pages\Purchasing\PurchaseReturnIndex;
use App\Livewire\Pages\Sales\ReturnDetail;
use App\Livewire\Pages\Sales\ReturnForm;
use App\Livewire\Pages\Sales\ReturnIndex;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Unit;
use App\Services\Inventory\ProductCatalogService;
use Livewire\Livewire;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class ReturnWorkflowTest extends Phase5ETestCase
{
    public function test_stale_sale_keeps_input_refreshes_limits_and_retries_on_the_same_invoice(): void
    {
        $invoice = $this->invoice();
        $form = Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->assertSeeHtml('href="'.route('invoices.show', $invoice->public_id).'"')
            ->set('reason', 'Wrong size')
            ->set('lines.0.return_quantity', '4');

        $this->salesReturn($invoice, '3');
        $form->call('save', true)
            ->assertHasErrors('lines.0.return_quantity')
            ->assertSeeHtml('aria-describedby="sales-return-quantity-0-error"')
            ->assertSeeHtml('data-form-attention')
            ->assertSet('reason', 'Wrong size')
            ->assertSet('lines.0.return_quantity', '4')
            ->assertSet('lines.0.max_returnable', '2.000000')
            ->assertSet('lines.0.already_returned_quantity', '3.000000')
            ->assertSet('returnTotal', null)
            ->call('returnFullRemaining', 0)
            ->assertHasNoErrors()
            ->assertSet('returnTotal', '40.000000')
            ->call('save', false)->assertHasNoErrors();

        $draft = SalesReturn::where('sales_invoice_id', $invoice->id)->where('status', 'draft')->sole();
        $this->assertSame('2.000000', $draft->lines()->sole()->quantity);
        Livewire::test(ReturnForm::class, ['publicId' => $draft->public_id])
            ->assertSeeHtml('href="'.route('returns.show', $draft->public_id).'"');
    }

    public function test_exhausted_sale_line_stays_visible_on_an_older_draft(): void
    {
        $invoice = $this->invoice();
        Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->set('lines.0.return_quantity', '2')->call('save', false)->assertHasNoErrors();
        $draft = SalesReturn::where('sales_invoice_id', $invoice->id)->sole();
        $this->salesReturn($invoice, '5');

        Livewire::test(ReturnForm::class, ['publicId' => $draft->public_id])
            ->assertSet('lines.0.return_quantity', '2.000000')
            ->assertSet('lines.0.max_returnable', '0.000000')
            ->assertHasErrors('lines.0.return_quantity')
            ->call('save', true)->assertHasErrors('lines.0.return_quantity');
        $this->assertTrue($draft->refresh()->isDraft());
    }

    public function test_empty_quantity_has_a_localized_field_error_and_draft_only_clerk_has_a_safe_exit(): void
    {
        $invoice = $this->invoice();
        $this->activate($this->customActor(['sales.invoice.view', 'sales.return.create']));
        $form = Livewire::test(ReturnForm::class, ['invoice_id' => $invoice->id])
            ->assertDontSeeHtml('data-mobile-confirm')
            ->call('save', false)
            ->assertHasErrors('lines.0.return_quantity')
            ->assertSee(__('return_workflow.enter_quantity'))
            ->assertSeeHtml('aria-describedby="sales-return-quantity-0-error"');

        $form->set('lines.0.return_quantity', '1')->call('save', false)
            ->assertHasNoErrors()->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue(SalesReturn::where('sales_invoice_id', $invoice->id)->sole()->isDraft());
    }

    public function test_fractional_zero_value_purchase_has_an_exact_source_limit_and_a_real_zero_preview(): void
    {
        $kg = Unit::where('company_id', $this->company->id)->where('code', 'kg')->sole();
        $product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'بن', 'name_en' => 'Coffee', 'sku' => 'COFFEE-KG',
            'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false,
            'base_unit_id' => $kg->id,
        ], $this->owner->id);
        $purchase = $this->createAndPostPurchase(['lines' => [
            ['product_id' => $product->id, 'quantity' => '2.375', 'unit_cost' => '0'],
        ]]);
        $line = $purchase->lines()->sole();

        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
                ->assertSee('2.375')->assertSee($locale === 'ar' ? $line->unit_name_ar : ($line->unit_name_en ?: $line->unit_name_ar))
                ->assertSee(__('return_workflow.source_line'))
                ->call('returnFullRemaining', 0)->assertSet('returnTotal', '0.000000')
                ->assertSee('0.00 ILS')->assertSee(__('return_workflow.value_basis'));
        }
        $this->assertFalse(PurchaseReturn::where('purchase_id', $purchase->id)->exists());
    }

    public function test_stale_purchase_shows_current_limit_and_retries_without_creating_a_second_draft(): void
    {
        $purchase = $this->createAndPostPurchase();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('notes', 'Keep this')->set('lines.0.return_quantity', '9');
        $this->createAndPostReturn($purchase, ['lines' => [['quantity' => '4']]]);
        $form->call('saveDraft')->assertHasErrors(['save', 'lines.0.return_quantity'])
            ->assertSet('notes', 'Keep this')
            ->assertSet('lines.0.return_quantity', '9')
            ->assertSet('lines.0.remaining_quantity', '6.000000')
            ->assertSet('lines.0.prior_returned_quantity', '4.000000')
            ->assertSet('returnTotal', null)
            ->assertSeeHtml('aria-describedby="purchase-return-quantity-0-error"')
            ->call('returnFullRemaining', 0)->assertHasNoErrors()
            ->call('saveDraft')->assertHasNoErrors();
        $draft = PurchaseReturn::where('purchase_id', $purchase->id)->where('status', 'draft')->sole();
        $this->assertSame('6.000000', $draft->lines()->sole()->quantity);
    }

    public function test_stock_shortage_keeps_the_purchase_draft_for_a_corrected_retry(): void
    {
        $purchase = $this->createAndPostPurchase();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->set('lines.0.return_quantity', '8');

        $this->invoice(stocked: true);
        $form->call('saveAndConfirm')->assertHasErrors('save')
            ->assertSet('mode', 'edit')->assertSet('lines.0.return_quantity', '8')
            ->assertSet('lines.0.available_quantity', '5.000000')
            ->assertDontSee('Insufficient stock for product');

        $draft = PurchaseReturn::where('purchase_id', $purchase->id)->sole();
        $this->assertTrue($draft->isDraft());
        $form->assertSet('returnPublicId', $draft->public_id)
            ->call('returnFullRemaining', 0)->assertHasNoErrors()
            ->call('saveAndConfirm')->assertHasNoErrors();
        $this->assertTrue($draft->refresh()->isPosted());
        $this->assertSame('5.000000', $draft->lines()->sole()->quantity);
        $this->assertSame(1, PurchaseReturn::where('purchase_id', $purchase->id)->count());
    }

    public function test_purchase_void_needs_a_reason_and_remains_findable_without_exposing_costs(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [['unit_cost' => '763.23']]]);
        $return = $this->createAndPostReturn($purchase);
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $return->public_id])
            ->call('openCorrection', 'delete')->set('correctionReason', '  x  ')
            ->call('previewCorrection')->assertHasErrors('reason')
            ->assertSee(__('return_workflow.specific_reason'))->assertSet('correctionPreview', null)
            ->set('correctionReason', 'Wrong shipment')->call('previewCorrection')->assertHasNoErrors()
            ->call('executeCorrection')->assertHasNoErrors();

        $this->activate($this->customActor(['purchasing.purchase.view']));
        $index = Livewire::test(PurchaseReturnIndex::class)
            ->set('search', $purchase->purchase_number)->set('statusFilter', 'void')
            ->assertSee($return->return_number)->assertDontSee('763.23')
            ->assertSeeHtml('data-restore-focus')->assertDontSee(route('vendors.show', $this->vendor->public_id));
        $this->assertSame(1, substr_count($index->html(false), 'data-row-link'));
        $index->set('statusFilter', 'posted')->assertDontSee($return->return_number);
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $return->public_id])
            ->assertSee('Wrong shipment')->assertSee(__('return_workflow.void'))
            ->assertDontSee(__('purchasing.purchase_return_posted_notice'))
            ->assertDontSee('763.23')->assertDontSeeHtml('wire:click="post"');
    }

    public function test_sale_detail_links_to_the_source_and_requires_a_specific_reason_before_review(): void
    {
        $invoice = $this->invoice();
        $return = $this->salesReturn($invoice, '1');
        $register = Livewire::test(ReturnIndex::class)->set('search', $invoice->invoice_number)
            ->assertSeeHtml('data-restore-focus')->assertSee($return->return_number);
        $this->assertSame(1, substr_count($register->html(false), 'data-row-link'));
        Livewire::test(ReturnDetail::class, ['publicId' => $return->public_id])
            ->assertSee(route('invoices.show', $invoice->public_id))
            ->call('openCorrection', 'delete')->set('correctionReason', '  ??? ')
            ->call('previewCorrection')->assertHasErrors('reason')
            ->assertSee(__('return_workflow.specific_reason'))->assertSet('correctionPreview', null);
        $this->assertTrue($return->refresh()->isPosted());
    }

    private function invoice(bool $stocked = false): SalesInvoice
    {
        if (! $stocked) {
            $this->createAndPostPurchase();
        }
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'زبون', 'created_by' => $this->owner->id]);
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id, 'warehouse_id' => $this->warehouse->id, 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'issue_date' => '2026-11-01', 'document_locale' => 'ar',
            'lines' => [['product_id' => $this->product->id, 'product_unit_id' => $this->unit->id, 'item_description' => 'زيت', 'quantity' => '5', 'unit_price' => '20']],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    private function salesReturn(SalesInvoice $invoice, string $quantity): SalesReturn
    {
        $draft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id, 'issue_date' => '2026-11-02',
            'lines' => [['sales_invoice_line_id' => $invoice->lines()->sole()->id, 'quantity' => $quantity]],
        ]);

        return app(PostSalesReturnAction::class)->execute($draft, $this->owner);
    }
}
