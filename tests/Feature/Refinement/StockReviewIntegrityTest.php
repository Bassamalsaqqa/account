<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Livewire\Pages\Inventory\OpeningStockForm;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Phase8\PositionTestCase;

final class StockReviewIntegrityTest extends PositionTestCase
{
    public function test_opening_rejects_a_changed_carton_until_review_and_posts_once_on_retry(): void
    {
        $carton = $this->carton('12');
        app(ProductCatalogService::class)->addBarcode($this->product, 'REVIEW-CTN', $carton->unit_id, true);
        $form = Livewire::test(OpeningStockForm::class)
            ->call('scanCameraBarcode', 'REVIEW-CTN')->assertSet('unit_id', $carton->unit_id)
            ->assertSee('12 '.$this->product->baseUnit->name())
            ->set('warehouse_id', $this->warehouseA->id)->set('quantity', '2')
            ->set('unit_cost_base', '3.45')->set('movement_date', '2026-10-01');
        $key = $form->get('formIdempotencyKey');

        $this->carton('6');
        $before = $this->stockAndLedger();
        $form->call('save')->assertHasErrors('unit_id')->assertSee(__('stock_workflow.review_unit'))
            ->assertSetStrict('quantity', '2')->assertSetStrict('unit_cost_base', '3.45')
            ->assertSet('formIdempotencyKey', $key)->assertSet('successMessage', null)
            ->call('save')->assertHasErrors('unit_id');
        $this->assertSame($before, $this->stockAndLedger());

        $form->call('scanCameraBarcode', 'REVIEW-CTN')->assertHasNoErrors()
            ->assertSee('6 '.$this->product->baseUnit->name())
            ->assertSetStrict('unit_cost_base', '3.45')->assertSet('formIdempotencyKey', $key)
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $movement = StockMovement::sole();
        $this->assertSame('2.000000', $movement->source_quantity);
        $this->assertSame('6.000000', $movement->conversion_to_base);
        $this->assertSame('12.000000', $movement->quantity_delta_base);
        $this->assertSame('41.400000', $movement->value_delta_base);
        $this->assertDatabaseCount('posting_batches', 1);
        $this->assertDatabaseCount('posting_lines', 2);

        $posted = $this->stockAndLedger();
        $form->set('formIdempotencyKey', $key)->set('quantity', '2')->set('unit_cost_base', '3.45')
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertSame($posted, $this->stockAndLedger());
    }

    public function test_deferred_unit_selection_uses_the_exact_options_shown_before_an_unrelated_render(): void
    {
        $carton = $this->carton('12.000001');
        $form = Livewire::test(StockAdjustmentForm::class)
            ->set('product_id', $this->product->id)->assertSee('12.000001')
            ->set('quantity', '2')->set('unit_cost_base', '4.50')->set('reason', 'Count');

        // The native unit select is deferred. Its first server update can arrive after the edit.
        $this->carton('12');
        $before = $this->stockAndLedger();
        $form->set('unit_id', $carton->unit_id)->set('warehouse_id', $this->warehouseA->id)
            ->call('save')->assertHasErrors('unit_id')->assertSet('successMessage', null);
        $this->assertSame($before, $this->stockAndLedger());

        $form->call('selectProduct', $this->product->id, $carton->id)
            ->assertSetStrict('unit_cost_base', '4.50')->assertSet('reason', 'Count')
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertSame('24.000000', StockMovement::sole()->quantity_delta_base);
    }

    public function test_changing_the_base_unit_invalidates_even_an_equal_conversion(): void
    {
        $form = Livewire::test(OpeningStockForm::class)
            ->call('selectProduct', $this->product->id, null)
            ->set('warehouse_id', $this->warehouseA->id)->set('quantity', '2')->set('unit_cost_base', '7.20');
        $catalog = app(ProductCatalogService::class);
        $product = $catalog->updateProduct($this->product, ['base_unit_id' => $this->baseUnit->id], $this->owner->id);
        $catalog->addOrUpdateAlternateUnit($product, $this->unit->unit_id, '1', false, false);

        $before = $this->stockAndLedger();
        $form->call('save')->assertHasErrors('unit_id')->assertSet('successMessage', null);
        $this->assertSame($before, $this->stockAndLedger());
        $form->call('selectProduct', $product->id, null)->assertSet('unit_id', $this->baseUnit->id)
            ->assertSetStrict('unit_cost_base', '');
    }

    public function test_a_transfer_drafted_before_the_first_receipt_cannot_move_a_different_pack_size(): void
    {
        $carton = $this->carton('12');
        $form = Livewire::test(StockTransferForm::class)
            ->set('source_warehouse_id', $this->warehouseA->id)
            ->set('destination_warehouse_id', $this->warehouseB->id)
            ->call('selectProduct', $this->product->id, $carton->id)
            ->set('quantity', '2')->set('movement_date', '2026-10-02');

        $this->carton('6');
        $this->postOpeningStock($this->product, $this->warehouseA, '30', '2.00');
        $before = $this->stockAndLedger();
        $form->call('save')->assertHasErrors('unit_id')->assertSet('successMessage', null);
        $this->assertSame($before, $this->stockAndLedger());

        $form->call('selectProduct', $this->product->id, $carton->id)
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $this->assertSame('-12.000000', StockMovement::where('movement_type', StockMovement::TYPE_TRANSFER_OUT)->sole()->quantity_delta_base);
        $this->assertSame('12.000000', StockMovement::where('movement_type', StockMovement::TYPE_TRANSFER_IN)->sole()->quantity_delta_base);
    }

    public function test_adjustment_clears_product_cost_and_lot_only_when_switching_products(): void
    {
        $catalog = app(ProductCatalogService::class);
        $catalog->addBarcode($this->stockProduct, 'TRACKED', null, true);
        $catalog->addBarcode($this->product, 'OTHER', null, true);
        $lot = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '5', '1.25', lotNumber: 'OLD');
        $before = $this->stockAndLedger();
        foreach (['selectProduct', 'scanCameraBarcode', 'property'] as $method) {
            $form = Livewire::test(StockAdjustmentForm::class)
                ->set('warehouse_id', $this->warehouseA->id)->call('selectProduct', $this->stockProduct->id)
                ->set('quantity', '3')->set('reason', 'Shelf count')->set('unit_cost_base', '7.25')
                ->set('lot_id', $lot->lot_id)->set('lot_number', 'NEW')->set('expiry_date', '2027-10-01')
                ->call('selectProduct', $this->stockProduct->id, null)->call('scanCameraBarcode', 'TRACKED')
                ->assertSetStrict('unit_cost_base', '7.25')->assertSet('lot_id', $lot->lot_id)
                ->assertSet('lot_number', 'NEW')->assertSet('expiry_date', '2027-10-01');

            match ($method) {
                'selectProduct' => $form->call('selectProduct', $this->product->id, null),
                'scanCameraBarcode' => $form->call('scanCameraBarcode', 'OTHER'),
                'property' => $form->set('product_id', $this->product->id),
            };
            $form->assertSet('product_id', $this->product->id)->assertSet('unit_id', $this->unit->unit_id)
                ->assertSetStrict('unit_cost_base', '')->assertSet('lot_id', null)
                ->assertSetStrict('lot_number', '')->assertSetStrict('expiry_date', '')
                ->assertSetStrict('quantity', '3')->assertSet('reason', 'Shelf count')
                ->call('save')->assertSet('successMessage', null);
        }
        $this->assertSame($before, $this->stockAndLedger());
    }

    public function test_explicit_base_selection_and_exact_package_scans_are_distinct_on_every_stock_form(): void
    {
        $carton = $this->carton('12');
        app(ProductCatalogService::class)->addBarcode($this->product, 'CARTON', $carton->unit_id, true);
        foreach ([OpeningStockForm::class, StockAdjustmentForm::class, StockTransferForm::class] as $component) {
            Livewire::test($component)->call('selectProduct', $this->product->id, $carton->id)
                ->assertSet('unit_id', $carton->unit_id)
                ->call('selectProduct', $this->product->id, null)->assertReturned(true)
                ->assertSet('unit_id', $this->unit->unit_id)
                ->call('scanCameraBarcode', 'CARTON')->call('scanCameraBarcode', 'CARTON')
                ->assertSet('unit_id', $carton->unit_id)
                ->call('selectProduct', $this->product->id, $carton->id)->assertSet('unit_id', $carton->unit_id);
        }
    }

    private function carton(string $conversion): ProductUnit
    {
        $unit = Unit::where('code', 'carton')->firstOrFail();

        return app(ProductCatalogService::class)->addOrUpdateAlternateUnit($this->product, $unit->id, $conversion, false, false);
    }

    /** @return array<string, string> */
    private function stockAndLedger(): array
    {
        $state = [];
        foreach (['stock_movements', 'inventory_operations', 'inventory_balances', 'inventory_cost_states',
            'inventory_lots', 'inventory_lot_balances', 'posting_batches', 'posting_lines', 'document_sequences'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $state;
    }
}
