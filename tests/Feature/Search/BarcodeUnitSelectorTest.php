<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Livewire\Pages\Inventory\OpeningStockForm;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Models\Company;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Search\SearchableSelectorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Phase5D\Phase5DTestCase;

final class BarcodeUnitSelectorTest extends Phase5DTestCase
{
    private ProductUnit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $catalog = app(ProductCatalogService::class);
        $carton = Unit::where('code', 'carton')->firstOrFail();
        $this->carton = $catalog->addOrUpdateAlternateUnit($this->product, $carton->id, '12', false, false);
        $catalog->addBarcode($this->product, 'OIL-CARTON', $carton->id, true);
        $catalog->addBarcode($this->product, 'OIL-BARE', null, false);
    }

    public function test_inactive_mapping_blocks_the_exact_code_even_if_it_matches_a_sku(): void
    {
        $this->carton->update(['active' => false]);
        $this->product->update(['sku' => 'OIL-CARTON']);

        foreach (['sales', 'quotation', 'purchasing', 'inventory'] as $context) {
            $result = app(SearchableSelectorService::class)->search(
                $this->company, $this->owner, 'product', 'OIL-CARTON', $this->expiryProduct->id, 1, ['context' => $context]
            );
            $this->assertSame([], $result['items'], $context);
            $this->assertFalse($result['has_more']);
            $this->assertNull($result['next_cursor']);
            $this->assertSame((string) $this->expiryProduct->id, $result['selected_item']['id']);
        }
    }

    public function test_a_unit_mapped_only_to_another_product_cannot_resolve_the_barcode(): void
    {
        // Simulate a stale catalog link that a new barcode cannot be saved with.
        DB::table('product_barcodes')->where('company_id', $this->company->id)
            ->where('barcode', 'OIL-CARTON')->update(['product_id' => $this->expiryProduct->id]);

        $this->assertSame([], $this->items('OIL-CARTON'));
    }

    public function test_inactive_unit_and_nonpositive_conversion_are_unusable(): void
    {
        $this->carton->unit->update(['active' => false]);
        $this->assertSame([], $this->items('OIL-CARTON'));

        $this->carton->unit->update(['active' => true]);
        $this->carton->update(['conversion_to_base' => '0']);
        $this->assertSame([], $this->items('OIL-CARTON'));
    }

    public function test_base_barcode_requires_the_declared_base_mapping_and_unit_conversion(): void
    {
        app(ProductCatalogService::class)->addBarcode($this->product, 'OIL-PIECE', $this->unit->unit_id, false);
        $this->assertSame($this->unit->id, $this->items('OIL-PIECE')[0]['meta']['matched_product_unit_id']);

        $this->unit->update(['is_base' => false]);
        $this->assertSame([], $this->items('OIL-PIECE'));
        $this->unit->update(['is_base' => true, 'conversion_to_base' => '2']);
        $this->assertSame([], $this->items('OIL-PIECE'));
    }

    public function test_inactive_product_barcode_cannot_quick_add_another_product_with_a_matching_sku(): void
    {
        $this->product->update(['active' => false]);
        $this->expiryProduct->update(['sku' => 'OIL-CARTON']);

        $this->assertSame([], $this->items('OIL-CARTON'));
        foreach ([InvoiceForm::class, QuotationForm::class, PurchaseForm::class] as $component) {
            $form = Livewire::test($component);
            $untouched = $form->get('lines');
            $form->call('scanCameraBarcode', 'OIL-CARTON')
                ->assertReturned(['ok' => false, 'message' => __('workflow.product_not_found')])
                ->assertHasErrors('barcodeSearch');
            $this->assertSame($untouched, $form->get('lines'));
        }
    }

    public function test_inventory_rechecks_a_stale_carton_without_replacing_the_previous_selection(): void
    {
        foreach ([OpeningStockForm::class, StockAdjustmentForm::class, StockTransferForm::class] as $component) {
            $this->carton->update(['active' => true]);
            $form = Livewire::test($component)
                ->call('selectProduct', $this->product->id, $this->carton->id)->assertReturned(true)
                ->assertSet('unit_id', $this->carton->unit_id)
                ->call('selectProduct', $this->expiryProduct->id)->assertReturned(true);
            $previous = $form->get('unit_id');
            $this->carton->update(['active' => false]);
            $form->call('selectProduct', $this->product->id, $this->carton->id)
                ->assertReturned(false)->assertSet('unit_id', $previous)
                ->assertSet('product_id', $this->expiryProduct->id)
                ->call('scanCameraBarcode', 'OIL-CARTON')
                ->assertReturned(['ok' => false, 'message' => __('refinement.invalid_unit')])
                ->assertSet('product_id', $this->expiryProduct->id);
        }
    }

    public function test_foreign_barcodes_and_foreign_units_are_never_resolved(): void
    {
        $other = Company::factory()->create();
        DB::table('product_barcodes')->insert([
            'company_id' => $other->id, 'product_id' => $this->product->id,
            'unit_id' => $this->carton->unit_id, 'barcode' => 'FOREIGN-ONLY',
        ]);
        $this->assertSame([], $this->items('FOREIGN-ONLY'));

        // Model guards prevent new cross-company links. Simulate a pre-existing inconsistency.
        DB::table('units')->where('id', $this->carton->unit_id)->update(['company_id' => $other->id]);
        $this->assertSame([], $this->items('OIL-CARTON'));
    }

    public function test_exact_selection_preserves_the_carton_and_its_prices_across_document_forms(): void
    {
        $this->product->update(['default_sale_price_base' => '5.00', 'default_purchase_cost_base' => '3.00']);
        $this->carton->update(['default_sale_price_base' => '55.00', 'default_purchase_price_base' => '32.00']);

        foreach ([InvoiceForm::class, QuotationForm::class, PurchaseForm::class] as $component) {
            $form = Livewire::test($component);
            $result = $form->instance()->searchSelector('product', 'OIL-CARTON');
            $this->assertSame([(string) $this->product->id], array_column($result['items'], 'id'));
            $meta = $result['items'][0]['meta'];
            $this->assertSame($this->carton->unit_id, $meta['matched_unit_id']);
            $this->assertSame($this->carton->id, $meta['matched_product_unit_id']);
            $purchase = $component === PurchaseForm::class;
            if (! $purchase) {
                $this->assertArrayNotHasKey('default_purchase_cost_base', $meta);
            }
            $form->call('quickAddProduct', $this->product->id, $meta['matched_product_unit_id'])
                ->assertReturned(true)->assertSet('lines.0.product_unit_id', $this->carton->id)
                ->assertSet($purchase ? 'lines.0.unit_cost' : 'lines.0.unit_price', $purchase ? '32.00' : '55.00');
        }
    }

    public function test_stale_quick_add_and_dedicated_scans_both_refuse_a_deactivated_carton(): void
    {
        $item = $this->items('OIL-CARTON')[0];
        $this->carton->update(['active' => false]);

        foreach ([InvoiceForm::class, QuotationForm::class, PurchaseForm::class] as $component) {
            $form = Livewire::test($component);
            $lines = $form->get('lines');
            $form->call('quickAddProduct', (int) $item['id'], $item['meta']['matched_product_unit_id'])
                ->assertReturned(false)->assertHasErrors('quickProduct');
            $this->assertSame($lines, $form->get('lines'));
            $form->call('scanCameraBarcode', 'OIL-CARTON')
                ->assertReturned(['ok' => false, 'message' => __('workflow.barcode_unit_mismatch')])
                ->assertHasErrors('barcodeSearch');
            $this->assertSame($lines, $form->get('lines'));
        }
    }

    public function test_bare_barcodes_and_ordinary_search_keep_the_default_piece_available(): void
    {
        $this->carton->update(['active' => false]);
        $bare = $this->items('OIL-BARE')[0];
        $this->assertSame('OIL-BARE', $bare['meta']['matched_barcode']);
        $this->assertNull($bare['meta']['matched_unit_id']);
        $this->assertNull($bare['meta']['matched_product_unit_id']);
        $ordinary = $this->items($this->product->sku)[0];
        $this->assertSame((string) $this->product->id, $ordinary['id']);
        $this->assertArrayNotHasKey('matched_barcode', $ordinary['meta']);
        $this->assertArrayNotHasKey('matched_product_unit_id', $ordinary['meta']);

        Livewire::test(InvoiceForm::class)->call('quickAddProduct', (int) $bare['id'], $bare['meta']['matched_product_unit_id'])
            ->assertReturned(true)->assertSet('lines.0.product_unit_id', $this->unit->id);
    }

    public function test_exact_match_requires_active_membership(): void
    {
        $this->company->users()->updateExistingPivot($this->owner->id, ['status' => 'inactive']);

        $this->expectException(AuthorizationException::class);
        $this->items('OIL-CARTON');
    }

    /** @return list<array<string, mixed>> */
    private function items(string $term): array
    {
        return app(SearchableSelectorService::class)->search(
            $this->company, $this->owner, 'product', $term, options: ['context' => 'sales']
        )['items'];
    }
}
