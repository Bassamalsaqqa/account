<?php

declare(strict_types=1);

namespace Tests\Feature\ProductExperience;

use App\Actions\Purchasing\VoidPurchaseAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Livewire\Pages\Products\ProductDetail;
use App\Livewire\Pages\Products\ProductForm;
use App\Livewire\Pages\Products\ProductIndex;
use App\Models\Customer;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\StockMovement;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class ProductShopWorkflowTest extends Phase5ETestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function locales(): array
    {
        return [
            'Arabic' => ['ar', 'rtl', 'زيت زيتون'],
            'English' => ['en', 'ltr', 'Olive oil'],
        ];
    }

    public function test_clear_product_filters_returns_to_the_first_page_and_keeps_the_page_size(): void
    {
        Livewire::test(ProductIndex::class)
            ->set('perPage', 100)
            ->set('search', 'missing-item')
            ->set('cameraBarcode', 'not-a-match')
            ->set('categoryFilter', '123')
            ->set('brandFilter', '456')
            ->set('statusFilter', 'inactive')
            ->set('lowStockOnly', true)
            ->set('expiryOnly', true)
            ->call('gotoPage', 2)
            ->assertSee(__('stock_workflow.reset'))
            ->call('resetFilters')
            ->assertSetStrict('search', '')
            ->assertSetStrict('cameraBarcode', null)
            ->assertSetStrict('categoryFilter', '')
            ->assertSetStrict('brandFilter', '')
            ->assertSetStrict('statusFilter', 'all')
            ->assertSetStrict('lowStockOnly', false)
            ->assertSetStrict('expiryOnly', false)
            ->assertSet('paginators.page', 1)
            ->assertSet('perPage', 100)
            ->assertDontSeeHtml('wire:click="resetFilters"');
    }

    #[DataProvider('locales')]
    public function test_one_save_area_and_recoverable_validation_in_the_current_language(string $locale, string $direction, string $name): void
    {
        app()->setLocale($locale);
        session(['locale' => $locale]);
        $before = [StockMovement::count(), PostingBatch::count()];
        $form = Livewire::test(ProductForm::class)
            ->assertSeeHtml('data-entry-start="name"')
            ->assertSeeHtmlInOrder([
                'id="product-name-'.$locale.'"', 'dir="'.$direction.'"',
                'id="product-base-unit-id"', 'id="product-suggested-sale-price"', 'id="product-sku"',
                'id="product-tracking"', 'id="product-options"', 'data-mobile-actions',
            ])
            ->assertSee(__('products.more_with_cost'));
        $html = $form->html(false);
        $this->assertSame(1, substr_count($html, 'data-mobile-actions'));
        $this->assertSame(1, substr_count($html, 'type="submit"'));
        $this->assertSame(1, substr_count($html, 'saveProduct(true)'));
        foreach (['name_ar', 'name_en', 'sku', 'new_barcode'] as $field) {
            $this->assertSame(1, substr_count($html, 'wire:model="'.$field.'"'));
        }
        $this->assertDoesNotMatchRegularExpression('/<details id="product-(tracking|options)"[^>]*\sopen[\s>]/', $html);

        $form->set('sku', $this->product->sku)
            ->set('suggested_sale_price', '25.125')
            ->set('minimum_stock', '-1')
            ->call('save', true)
            ->assertNoRedirect()
            ->assertHasErrors(['name_ar', 'name_en', 'sku' => 'unique', 'minimum_stock'])
            ->assertSee(__('products.sku_taken'))
            ->assertSeeHtml('data-form-attention')
            ->assertSeeHtml('aria-describedby="product-name-'.$locale.'-error"')
            ->assertSeeHtml('aria-describedby="product-minimum-stock-error"')
            ->assertSet('suggested_sale_price', '25.125');
        $this->assertSame(1, substr_count($form->html(false), e(__('products.sku_taken'))));
        $this->assertMatchesRegularExpression('/<details id="product-tracking"[^>]*\sopen[\s>]/', $form->html(false));

        $form->set('name_'.$locale, $name)
            ->set('sku', 'SHOP-OIL')
            ->set('minimum_stock', '0')
            ->call('save', false)
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSet('isEditing', true)
            ->assertSee(__('inventory.product_saved_success'))
            ->assertSeeHtml('id="product-packages"')
            ->assertDontSeeHtml('saveProduct(true)');
        $item = Product::where('company_id', $this->company->id)->where('sku', 'SHOP-OIL')->sole();
        $this->assertSame($name, $item->name());
        $this->assertSame('25.125000', $item->default_sale_price_base);

        $form->set('suggested_sale_price', '0.00')->call('save')->assertHasNoErrors();
        $this->assertSame('0.000000', $item->fresh()->default_sale_price_base);
        Livewire::test(ProductIndex::class)->set('search', 'SHOP-OIL')
            ->assertSee($name)->assertSee('0.00')->assertSee(__('products.stock'))
            ->assertSeeHtml('href="'.route('products.show', $item->public_id).'" data-row-link');
        $this->assertSame($before, [StockMovement::count(), PostingBatch::count()]);
    }

    public function test_barcode_is_a_draft_until_added_and_a_duplicate_reopens_the_section(): void
    {
        $form = Livewire::test(ProductForm::class)
            ->set('name_en', 'New size')
            ->set('sku', 'SIZE-2')
            ->call('scanCameraBarcode', '00098123')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('new_barcode', '00098123')
            ->assertSee(__('products.barcode_pending'));
        $this->assertSame(0, ProductBarcode::count());

        $form->call('addBarcode')->assertHasNoErrors()->assertSee(__('products.barcode_added'));
        $this->assertSame(1, ProductBarcode::where('barcode', '00098123')->count());
        $duplicate = Livewire::test(ProductForm::class, ['publicId' => $this->product->public_id])
            ->set('new_barcode', '00098123')
            ->call('addBarcode')
            ->assertHasErrors(['new_barcode' => 'unique'])
            ->assertSee(__('products.barcode_taken'))
            ->assertSeeHtml('aria-describedby="product-new-barcode-error"')
            ->assertSet('new_barcode', '00098123');
        $this->assertMatchesRegularExpression('/<details id="product-barcodes"[^>]*\sopen[\s>]/', $duplicate->html(false));
        $this->assertSame(1, ProductBarcode::count());
    }

    public function test_restricted_manager_can_edit_a_product_without_reading_or_overwriting_costs(): void
    {
        $this->product->update(['default_purchase_cost_base' => '847.651234']);
        $purchase = $this->createAndPostPurchase(['lines' => [['quantity' => '2', 'unit_cost' => '135.79']]]);
        $this->activate($this->customActor(['inventory.product.manage', 'inventory.stock.view']));
        $params = ['publicId' => $this->product->public_id];
        $form = Livewire::test(ProductForm::class, $params)
            ->assertSet('suggested_purchase_cost', '')
            ->assertDontSeeHtml('id="product-suggested-purchase-cost"')
            ->assertDontSee(__('products.more_with_cost'))
            ->assertSee(__('products.more'));
        $this->assertStringNotContainsString('847.65', $form->html());
        $form->set('suggested_sale_price', '25.50')
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertSame('847.651234', $this->product->fresh()->default_purchase_cost_base);

        Livewire::test(ProductIndex::class)->assertSee('25.50')
            ->assertDontSee('135.79')->assertDontSee('271.58')->assertDontSee('847.65');
        Livewire::withQueryParams(['tab' => 'purchase_history'])->test(ProductDetail::class, $params)
            ->assertSet('activeTab', 'overview')
            ->assertDontSee(__('purchasing.purchase_price_history'))
            ->assertDontSee('135.79')->assertDontSee('271.58')
            ->call('setTab', 'movements')
            ->assertViewHas('movementSources', [])
            ->assertViewHas('movements', fn ($rows) => $rows->total() === 1
                && ! array_intersect(['unit_cost_base', 'value_delta_base', 'average_cost_after'], array_keys($rows->first()->getAttributes())))
            ->assertDontSee(route('purchases.show', $purchase->public_id))
            ->assertDontSee(__('products.correction'))
            ->assertDontSee('135.79')->assertDontSee('271.58')->assertDontSee('847.65');
    }

    public function test_sales_and_return_documents_need_their_own_view_permissions(): void
    {
        $purchase = $this->createAndPostPurchase();
        $customer = Customer::create([
            'company_id' => $this->company->id, 'created_by' => $this->owner->id,
            'name_ar' => 'زبون', 'preferred_locale' => 'ar', 'default_currency_code' => 'ILS', 'status' => 'active',
        ]);
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'issue_date' => '2026-10-02', 'lines' => [[
                'product_id' => $this->product->id, 'item_description' => 'Small pack', 'quantity' => '2', 'unit_price' => '25',
            ]],
        ]);
        $invoice = app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        $returnDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id, 'issue_date' => '2026-10-02',
            'lines' => [['sales_invoice_line_id' => $invoice->lines()->firstOrFail()->id, 'quantity' => '1']],
        ]);
        $return = app(PostSalesReturnAction::class)->execute($returnDraft, $this->owner);
        $params = ['publicId' => $this->product->public_id];

        $this->activate($this->customActor(['inventory.stock.view', 'sales.invoice.view']));
        Livewire::test(ProductDetail::class, $params)->call('setTab', 'movements')
            ->assertSee(route('invoices.show', $invoice->public_id))
            ->assertDontSee(route('returns.show', $return->public_id))
            ->assertDontSee(route('purchases.show', $purchase->public_id));

        $this->activate($this->customActor(['inventory.stock.view', 'sales.return.view']));
        Livewire::test(ProductDetail::class, $params)->call('setTab', 'movements')
            ->assertSee(route('returns.show', $return->public_id))
            ->assertDontSee(route('invoices.show', $invoice->public_id));
    }

    public function test_returning_to_movements_keeps_source_links_separate_from_cost_and_stock(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [['quantity' => '4', 'unit_cost' => '13.57']]]);
        $return = $this->createAndPostReturn($purchase);
        $before = [StockMovement::count(), PostingBatch::count()];
        $this->activate($this->customActor(['inventory.stock.view', 'purchasing.purchase.view']));

        Livewire::withQueryParams(['tab' => 'movements'])
            ->test(ProductDetail::class, ['publicId' => $this->product->public_id])
            ->assertSet('activeTab', 'movements')
            ->assertViewHas('stockTotal', '3.000000')
            ->assertSeeHtml('aria-labelledby="tab-movements"')
            ->assertSee(__('products.movement_hint'))->assertSee(__('products.correction'))
            ->assertSeeHtml('href="'.route('purchases.show', $purchase->public_id).'" data-row-link')
            ->assertSeeHtml('href="'.route('purchase-returns.show', $return->public_id).'" data-row-link')
            ->assertSeeHtml('<bdi dir="ltr">+4</bdi>')->assertSeeHtml('<bdi dir="ltr">-1</bdi>')
            ->assertDontSee('13.57')
            ->call('setTab', 'warehouses')->assertSeeHtml('aria-labelledby="tab-warehouses"');
        $this->assertSame($before, [StockMovement::count(), PostingBatch::count()]);
    }

    public function test_cancelled_purchase_is_distinguished_from_a_return_and_opens_the_same_purchase(): void
    {
        $purchase = $this->createAndPostPurchase();
        app(VoidPurchaseAction::class)->execute($purchase, $this->owner, 'Wrong delivery', '2026-10-02');
        $component = Livewire::test(ProductDetail::class, ['publicId' => $this->product->public_id])
            ->call('setTab', 'movements')
            ->assertViewHas('stockTotal', '0.000000')
            ->assertSee(__('products.purchase_void'))
            ->assertDontSee(__('inventory.type_purchase_return'));
        $this->assertSame(2, substr_count($component->html(false), 'href="'.route('purchases.show', $purchase->public_id).'"'));
    }

    public function test_untracked_stock_and_unavailable_tabs_do_not_imply_a_zero_balance(): void
    {
        $this->product->update(['track_stock' => false, 'product_type' => Product::TYPE_SERVICE]);
        Livewire::test(ProductIndex::class)->assertSee(__('products.not_tracked'));
        Livewire::withQueryParams(['tab' => 'lots'])
            ->test(ProductDetail::class, ['publicId' => $this->product->public_id])
            ->assertSet('activeTab', 'overview')
            ->assertSee(__('products.not_tracked'))
            ->assertDontSeeHtml('id="tab-lots"')
            ->assertDontSee(__('inventory.stock_value_short'))
            ->set('activeTab', 'missing')->assertSet('activeTab', 'overview');
    }
}
