<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Models\Company;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\DocumentIdentity;
use App\Support\Tenancy\CompanyContext;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PurchaseEntryReceivingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Product $product;

    private Vendor $vendor;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        app(CompanyContext::class)->clear();
        $this->owner = User::factory()->create();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'متجر الاستلام',
            'name_en' => 'Receiving Store',
        ]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->actingAs($this->owner);
        setPermissionsTeamId($this->company->id);
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $this->vendor = app(VendorCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => 'مورد الأغذية',
            'name_en' => 'Food supplier',
        ]);
        $this->warehouse = Warehouse::where('company_id', $this->company->id)->where('is_transit', false)->firstOrFail();
        $this->product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'قهوة مطحونة',
            'name_en' => 'Ground coffee',
            'sku' => 'COFFEE-125',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => true,
            'base_unit_id' => Unit::where('company_id', $this->company->id)->where('code', 'kg')->sole()->id,
            'default_purchase_cost_base' => '8.00',
        ], $this->owner->id);
    }

    public function test_one_search_one_editor_and_one_confirmation_in_both_languages(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $form = Livewire::test(PurchaseForm::class);
            $key = $form->get('lines.0.row_key');
            $empty = HTMLDocument::createFromString($form->html(false), LIBXML_NOERROR);
            $this->assertSame(1, $empty->querySelectorAll('#purchase-product-search')->length);
            $this->assertSame(1, $empty->querySelectorAll('[data-type="product"]')->length);
            $this->assertNull($empty->querySelector('[data-touch-stepper]'));
            $this->assertNull($empty->querySelector('[data-document-total]'));
            $this->assertNotNull($empty->querySelector('[aria-controls="purchase-scan"]'));
            $form->call('saveDraft')->assertHasErrors(['vendor_id', 'lines.0.product_id'])
                ->assertSeeHtml('id="purchase-product-search-error"')
                ->assertDontSeeHtml('id="line-product-0"')
                ->set('vendor_id', $this->vendor->id)
                ->call('quickAddProduct', $this->product->id)
                ->assertSet('lines.0.row_key', $key)
                ->assertHasNoErrors(['vendor_id', 'lines.0.product_id', 'quickProduct'])
                ->call('toggleDiscountControl');
            $html = $form->html(false);
            $cart = HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $this->assertSame(1, $cart->querySelectorAll('[data-document-row]')->length);
            $this->assertSame(1, $cart->querySelectorAll('[data-touch-stepper]')->length);
            $this->assertNotNull($cart->querySelector('details:not([open]) #line-product-0'));
            $this->assertSame(1, $cart->querySelectorAll('#purchase-discount-value')->length);
            $this->assertSame(1, $cart->querySelectorAll('[data-mobile-actions]')->length);
            $this->assertSame(1, $cart->querySelectorAll('[data-mobile-confirm]')->length);
            $this->assertSame(1, $cart->querySelectorAll('#purchase-confirm-hint')->length);
            $this->assertNotNull($cart->querySelector('.trade-summary-body > #purchase-confirm-hint'));
            $this->assertNull($cart->querySelector('[data-mobile-actions] #purchase-confirm-hint'));
            $this->assertStringContainsString('purchase-confirm-hint', $cart->querySelector('[data-mobile-confirm]')->getAttribute('x-bind:aria-describedby'));
            $form->assertSeeInOrder(['purchase-discount-type', 'data-document-total', 'purchase-settlement-mode-unpaid', 'purchase-confirm-hint', 'data-mobile-confirm'])
                ->call('removeLine', $key)
                ->assertSet('documentTotalsValid', false)
                ->assertDontSeeHtml('id="purchase-confirm-hint"')
                ->assertDontSeeHtml('data-document-total');
        }
        $this->assertDatabaseCount('purchases', 0);
    }

    public function test_losing_post_permission_removes_payment_and_leaves_one_working_draft_action(): void
    {
        $form = Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->call('quickAddProduct', $this->product->id)
            ->assertSeeHtml('data-mobile-confirm');
        Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole()
            ->revokePermissionTo('purchasing.purchase.post');
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $form->call('saveAndConfirm')->assertForbidden();
        $this->assertDatabaseCount('purchases', 0);

        $draft = Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->call('quickAddProduct', $this->product->id)
            ->assertDontSeeHtml('data-mobile-confirm')
            ->assertDontSeeHtml('id="purchase-settlement-mode-unpaid"');
        $html = HTMLDocument::createFromString($draft->html(false), LIBXML_NOERROR);
        $actions = $html->querySelectorAll('[data-mobile-actions] button:not([x-cloak])');
        $this->assertSame(1, $actions->length);
        $this->assertSame('handleSaveDraft()', $actions->item(0)?->getAttribute('x-on:click'));

        $recovery = $html->querySelectorAll('[data-mobile-actions] button[x-cloak]');
        $this->assertSame(2, $recovery->length);
        $this->assertSame('resetFailedUnits(true)', $recovery->item(0)?->getAttribute('x-on:click'));
        $this->assertSame('retryPurchasePreview()', $recovery->item(1)?->getAttribute('x-on:click'));
        $this->assertSame(2, $html->querySelectorAll('[data-mobile-actions] button[x-cloak][x-show]')->length);

        $draft->call('saveDraft')->assertHasNoErrors();
        $this->assertTrue(Purchase::sole()->isDraft());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_queued_steps_keep_a_reopened_automatic_lot_in_sync_without_changing_batch_identity(): void
    {
        Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->call('quickAddProduct', $this->product->id)
            ->call('saveDraft')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $edit = Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id]);
        $line = $edit->get('lines.0');
        $identity = [];
        foreach (DocumentIdentity::FIELDS as $field) {
            $identity[$field] = $line[$field] ?? null;
        }
        $edit->call('batchStepQuantity', 0, '1', $identity, ['up'])
            ->assertSet('lines.0.quantity', '1.001')
            ->call('batchStepQuantity', 0, '1.001', $identity, ['up'])
            ->assertSet('lines.0.quantity', '1.002')
            ->call('saveDraft')->assertHasNoErrors();
        $line = $purchase->fresh()->lines()->sole();
        $this->assertSame('1.002000', $line->quantity);
        $this->assertSame($line->quantity, $line->lots()->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_incomplete_delivery_can_be_saved_reopened_completed_and_retried_once(): void
    {
        $form = Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->set('warehouse_id', $this->warehouse->id)
            ->set('barcodeSearch', 'COFFEE-125')->call('scanBarcode')
            ->set('lines.0.quantity', '1.875')
            ->call('toggleDiscountControl')->set('discount_type', 'fixed')->set('discount_value', '1.50')
            ->call('customizeLots', 0)
            ->assertDispatched('purchase-lot-edit', field: 'lot-0-0-lot_number')
            ->set('lines.0.lots.0.quantity', '0.625')
            ->set('lines.0.lots.0.lot_number', 'FIRST')
            ->assertSee(__('purchase_entry.partial'))
            ->assertSeeText('1.25')
            ->call('saveAndConfirm')->assertHasErrors('lines.0.lots')
            ->assertSeeHtml('aria-describedby="lots-0-error"')
            ->assertSet('savedDraftPublicId', null);
        $this->assertDatabaseCount('purchases', 0);
        $form->call('saveDraft')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $this->assertTrue($purchase->isDraft());
        $this->assertSame('0.625000', $purchase->lines()->sole()->lots()->sole()->quantity);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('posting_batches', 0);

        $edit = Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id])
            ->assertSet('expandedLotCustomization.0', true)
            ->assertSet('previewGrandTotal', '13.50')
            ->assertSee(__('purchase_entry.remaining'))
            ->assertSee(__('purchasing.unknown_expiry'))
            ->set('settlement.mode', 'partial')
            ->set('settlement.amount', '5.00');
        $key = $edit->get('lines.0.row_key');
        $firstLot = $edit->get('lines.0.lots.0.lot_key');
        $edit->call('addLot', $key)
            ->assertDispatched('purchase-lot-edit', field: 'lot-0-1-lot_number')
            ->assertSet('lines.0.lots.0.lot_key', $firstLot)
            ->assertSet('lines.0.lots.1.quantity', '1.25')
            ->set('lines.0.lots.1.lot_number', 'SECOND')
            ->set('lines.0.lots.1.expiry_date', now()->addYear()->toDateString())
            ->assertSet('settlement.amount', '5.00')
            ->assertDontSee(__('purchase_entry.partial'));
        $snapshot = $edit->snapshot;
        $edit->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase->public_id));
        $edit->snapshot = $snapshot;
        $edit->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect(route('purchases.show', $purchase->public_id));
        $this->assertTrue($purchase->fresh()->isPosted());
        $this->assertSame('13.500000', $purchase->fresh()->grand_total_currency);
        $this->assertSame('5.000000', DB::table('vendor_payments')->sole()->amount);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('purchase_confirmation_receipts', 1);
        $this->assertDatabaseCount('posting_batches', 2);
    }

    public function test_lot_errors_are_adjacent_and_preserve_the_original_quantity_and_dates(): void
    {
        $form = Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->set('warehouse_id', $this->warehouse->id)
            ->call('quickAddProduct', $this->product->id)
            ->set('lines.0.quantity', '2')
            ->call('customizeLots', 0)
            ->set('lines.0.lots.0.lot_number', 'OLD')
            ->set('lines.0.lots.0.quantity', '2.01')
            ->assertSee(__('purchase_entry.excess'))
            ->call('saveDraft')->assertHasErrors('lines.0.lots')
            ->set('lines.0.lots.0.quantity', 'bad')
            ->call('saveDraft')->assertHasErrors('lines.0.lots.0.quantity')
            ->assertSeeHtml('aria-describedby="lot-0-0-quantity-error"')
            ->set('lines.0.lots.0.quantity', '1')
            ->set('lines.0.lots.0.expiry_date', '2026-02-30')
            ->call('saveDraft')->assertHasErrors('lines.0.lots.0.expiry_date')
            ->assertSeeHtml('aria-describedby="lot-0-0-expiry_date-error"')
            ->set('lines.0.lots.0.expiry_date', '2020-01-01')
            ->assertSee(__('inventory.lot_expired_status'));
        $form->call('changeUnit', 0, $form->get('lines.0.product_unit_id'))
            ->call('selectProduct', 0, $this->product->id)
            ->assertSet('lines.0.lots.0.lot_number', 'OLD')
            ->assertSet('lines.0.lots.0.expiry_date', '2020-01-01')
            ->assertSet('lines.0.lots.0.quantity', '1')
            ->call('saveDraft')->assertHasNoErrors();
        $lot = Purchase::sole()->lines()->sole()->lots()->sole();
        $this->assertSame('2020-01-01', $lot->expiry_date->toDateString());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_removing_the_last_lot_does_not_turn_an_unassigned_draft_into_a_full_receipt(): void
    {
        $form = Livewire::test(PurchaseForm::class)
            ->set('vendor_id', $this->vendor->id)
            ->set('warehouse_id', $this->warehouse->id)
            ->call('quickAddProduct', $this->product->id)
            ->call('customizeLots', 0);
        $form->call('removeLot', $form->get('lines.0.row_key'), $form->get('lines.0.lots.0.lot_key'))
            ->call('saveDraft')->assertHasNoErrors();
        $purchase = Purchase::sole();
        Livewire::test(PurchaseForm::class, ['publicId' => $purchase->public_id])
            ->assertSet('expandedLotCustomization.0', true)
            ->assertSet('lines.0.lots', [])
            ->assertSee(__('purchase_entry.partial'))
            ->call('saveAndConfirm')->assertHasErrors('lines.0.lots')
            ->assertSeeHtml('aria-describedby="lots-0-error"');
        $this->assertTrue($purchase->fresh()->isDraft());
        $this->assertDatabaseCount('purchase_line_lots', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
