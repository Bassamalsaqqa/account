<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\Inventory\ExpiryCenter;
use App\Livewire\Pages\Inventory\InventoryOverview;
use App\Livewire\Pages\Inventory\OpeningStockForm;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockMovementIndex;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Livewire\Pages\Products\ProductDetail;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\Tenancy\CompanyContext;
use Livewire\Livewire;
use Tests\Feature\Phase8\PositionTestCase;

final class StockWorkflowTest extends PositionTestCase
{
    public function test_filtered_stock_opens_the_right_warehouse_history_and_permitted_documents(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [['quantity' => '10', 'unit_cost' => '13.57']]]);
        $return = $this->createAndPostReturn($purchase);
        $scope = ['product' => $this->product->id, 'warehouse' => $this->warehouse->id];
        $purchaseUrl = route('purchases.show', $purchase->public_id);
        $returnUrl = route('purchase-returns.show', $return->public_id);

        $this->assertZeroEconomicWrites(function () use ($scope, $purchaseUrl, $returnUrl): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                Livewire::withQueryParams(['search' => $this->product->sku, 'stock' => 'in_stock', 'warehouse' => $this->warehouse->id])
                    ->test(InventoryOverview::class)
                    ->assertSet('search', $this->product->sku)
                    ->assertSet('stockFilter', 'in_stock')
                    ->assertSet('selectedWarehouseId', $this->warehouse->id)
                    ->assertSeeHtml('href="'.e(route('inventory.movements', $scope)).'"')
                    ->assertViewHas('stockBalances', fn ($rows) => $rows->sole()->quantity_base === '9.000000');

                Livewire::withQueryParams($scope)->test(StockMovementIndex::class)
                    ->assertViewHas('movements', fn ($rows) => $rows->total() === 2)
                    ->assertSee(__('stock_workflow.movement_hint'))->assertSee('+10')->assertSee('-1')
                    ->assertSee($this->product->baseUnit->name())
                    ->assertSeeHtml(['href="'.$purchaseUrl.'"', 'href="'.$returnUrl.'"', 'data-restore-focus'])
                    ->set('fromDate', '2000-01-01')
                    ->assertViewHas('movements', fn ($rows) => $rows->total() === 2)
                    ->set('toDate', '1999-12-31')
                    ->assertSee(__('stock_workflow.movement_dates'))
                    ->assertSeeHtml('aria-describedby="movement-date-error"')
                    ->assertDontSee(__('stock_workflow.no_movements'))
                    ->assertViewHas('movements', fn ($rows) => $rows->isEmpty())
                    ->set('toDate', '2000-01-01')
                    ->assertDontSeeHtml('movement-date-error')
                    ->assertSee(__('stock_workflow.no_movements'))
                    ->set('fromDate', '')
                    ->set('toDate', '2099-12-31')
                    ->assertViewHas('movements', fn ($rows) => $rows->total() === 2)
                    ->set('typeFilter', StockMovement::TYPE_PURCHASE_RETURN)
                    ->assertDontSeeHtml('href="'.$purchaseUrl.'"')->assertSeeHtml('href="'.$returnUrl.'"');
            }
        });

        $this->activate($this->customActor(['inventory.stock.view', 'inventory.stock.adjust']));
        Livewire::test(InventoryOverview::class)
            ->assertSeeHtml('href="'.route('inventory.adjustments.create').'"')
            ->assertDontSeeHtml('href="'.route('inventory.opening-stock.create').'"')
            ->assertDontSee(__('stock_workflow.company_value'));
        Livewire::withQueryParams(['tab' => 'movements'])
            ->test(ProductDetail::class, ['publicId' => $this->product->public_id])
            ->assertViewHas('movementSources', [])->assertViewHas('movementReasons', [])
            ->assertDontSeeHtml([$purchaseUrl, $returnUrl, $purchase->purchase_number, $return->return_number]);
        Livewire::test(StockMovementIndex::class)
            ->assertViewHas('movementReasons', [])
            ->assertViewHas('movements', fn ($rows) => $rows->every(fn (StockMovement $movement) => ! array_intersect(['unit_cost_base', 'value_delta_base', 'average_cost_after'], array_keys($movement->getAttributes()))))
            ->assertDontSeeHtml([$purchaseUrl, $returnUrl, $purchase->public_id, $return->public_id])
            ->assertDontSee(__('inventory.unit_cost'))->assertDontSee('13.57')->assertDontSee('135.70');

        $this->activate($this->customActor(['inventory.stock.view', 'purchasing.purchase.view']));
        Livewire::test(StockMovementIndex::class)
            ->assertSeeHtml([$purchaseUrl, $returnUrl])
            ->assertDontSee(__('inventory.unit_cost'))->assertDontSee('13.57');
    }

    public function test_transfer_pairs_and_current_stock_have_distinct_quantities_without_costs(): void
    {
        $opening = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '17', '73.123456', lotNumber: 'T-1');
        $this->postStockTransfer($this->warehouseA, $this->warehouseB, $this->stockProduct, '4', lotId: $opening->lot_id);
        $this->activate($this->customActor(['inventory.stock.view']));
        $this->assertZeroEconomicWrites(function (): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                Livewire::test(InventoryOverview::class)
                    ->set('selectedWarehouseId', $this->warehouseA->id)
                    ->assertViewHas('stockBalances', fn ($rows) => $rows->sole()->quantity_base === '13.000000')
                    ->assertSee($this->baseUnit->name())
                    ->assertSeeHtml(e(route('inventory.expiry', ['product' => $this->stockProduct->id, 'warehouse' => $this->warehouseA->id])));
                Livewire::test(StockMovementIndex::class)->set('productFilter', (string) $this->stockProduct->id)
                    ->assertSee('+17')->assertSee('-4')->assertSee('+4')
                    ->assertSee($this->warehouseB->name())->assertSee($this->baseUnit->name())
                    ->assertSee(__('inventory.lot_unknown_expiry'))
                    ->assertDontSee('73.12')->assertDontSee(__('stock_workflow.open_source'))
                    ->set('warehouseFilter', (string) $this->warehouseA->id)
                    ->assertSee('-4')->assertDontSee('+4')
                    ->assertSee(__('stock_workflow.to'))->assertSee($this->warehouseB->name());
            }
        });
    }

    public function test_unknown_expiry_is_searchable_and_distinct_from_disposable_stock(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(12, 0));
        $this->postOpeningStock($this->stockProduct, $this->warehouseA, '5', '73.123456', lotNumber: 'LOT-UNKNOWN');
        $expired = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '2', '73.123456', lotNumber: 'LOT-OLD', expiryDate: '2026-10-14');
        $balance = $expired->lot->balances()->firstOrFail();
        $this->activate($this->customActor(['inventory.stock.view', 'inventory.stock.adjust']));
        $this->assertZeroEconomicWrites(function () use ($balance): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                Livewire::test(ExpiryCenter::class)
                    ->set('timeframeFilter', 'unknown')
                    ->assertSee('LOT-UNKNOWN')->assertDontSee('LOT-OLD')
                    ->assertDontSeeHtml('wire:click="openDisposalModal(')
                    ->assertDontSee(__('inventory.approximate_valuation'))->assertDontSee('73.12')
                    ->call('resetFilters')->set('search', 'LOT-OLD')
                    ->assertSee('LOT-OLD')->assertDontSee('LOT-UNKNOWN')
                    ->call('openDisposalModal', $balance->id)
                    ->assertSee(__('stock_workflow.disposal_hint'))->assertSee('2026-10-14')
                    ->assertSetStrict('disposalQuantity', '2')
                    ->set('disposalQuantity', '3')->call('confirmDisposal')
                    ->assertSet('showDisposalModal', true)->assertSetStrict('disposalQuantity', '3')
                    ->assertHasErrors(['disposalQuantity'])->assertSee(__('stock_workflow.insufficient'))
                    ->assertDontSee('Insufficient stock for product');
            }
        });
    }

    public function test_product_search_and_exact_pack_scan_do_not_submit_or_replace_other_draft_input(): void
    {
        $pack = Unit::create(['company_id' => $this->company->id, 'code' => 'PACK12', 'name_en' => 'Pack',
            'name_ar' => 'عبوة', 'active' => true, 'allows_fraction' => false, 'decimal_places' => 0]);
        $mapping = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->stockProduct->id,
            'unit_id' => $pack->id, 'conversion_to_base' => '12', 'is_base' => false, 'active' => true]);
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $this->stockProduct->id,
            'unit_id' => $pack->id, 'barcode' => 'PACK-012', 'type' => 'code128', 'is_primary' => true]);

        $this->assertZeroEconomicWrites(function () use ($mapping, $pack): void {
            foreach ([OpeningStockForm::class, StockAdjustmentForm::class, StockTransferForm::class] as $component) {
                $form = Livewire::test($component)
                    ->set('quantity', '3')->set('reason', 'Keep me')
                    ->call('scanCameraBarcode', 'PACK-01')->assertSet('product_id', null)
                    ->call('scanCameraBarcode', 'PACK-012')->assertSet('product_id', $this->stockProduct->id)
                    ->assertSet('unit_id', $pack->id)->assertSee($pack->name())
                    ->call('selectProduct', $this->stockProduct->id, $mapping->id)
                    ->assertSet('unit_id', $pack->id)->assertSetStrict('quantity', '3')->assertSet('reason', 'Keep me')
                    ->assertSeeHtmlInOrder(['role="combobox"', '<form novalidate', 'type="submit"']);
                $this->assertSame(1, substr_count($form->html(false), 'type="submit"'));
            }
        });

        Livewire::test(OpeningStockForm::class)
            ->call('scanCameraBarcode', 'PACK-012')->set('quantity', '2')
            ->set('warehouse_id', $this->warehouseA->id)->set('unit_cost_base', '3.45')
            ->set('movement_date', '2026-10-01')->set('expiry_date', '2026-12-01')
            ->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        Livewire::test(StockMovementIndex::class)
            ->assertSee('+24')->assertSee($this->baseUnit->name())
            ->assertSee(__('stock_workflow.entered'))->assertSee($pack->name())
            ->assertSeeHtml('>2</bdi> '.$pack->name());
    }

    public function test_entry_directions_required_dates_and_restricted_back_links(): void
    {
        $this->assertZeroEconomicWrites(function (): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                Livewire::test(OpeningStockForm::class)->set('product_id', $this->stockProduct->id)
                    ->set('warehouse_id', $this->warehouseA->id)->set('quantity', '2')
                    ->assertSetStrict('unit_cost_base', '50.00')->call('save')
                    ->assertHasErrors(['expiry_date'])->assertSetStrict('quantity', '2')
                    ->assertDontSee(__('stock_workflow.unknown_hint'));
                Livewire::test(StockAdjustmentForm::class)->set('product_id', $this->stockProduct->id)
                    ->assertSee(__('stock_workflow.add_qty'))->assertSee(__('stock_workflow.unknown_hint'))
                    ->set('type', StockMovement::TYPE_ADJUSTMENT_DECREASE)
                    ->assertSee(__('stock_workflow.remove_qty'))->assertDontSee(__('stock_workflow.unknown_hint'))
                    ->assertDontSeeHtml('id="stock-adjustment-unit-cost"');
                Livewire::test(StockTransferForm::class)->set('source_warehouse_id', $this->warehouseA->id)
                    ->set('destination_warehouse_id', $this->warehouseA->id)
                    ->call('save')->assertHasErrors(['destination_warehouse_id'])
                    ->assertSee(__('stock_workflow.different_warehouse'));
            }
        });
        $this->activate($this->customActor(['inventory.stock.transfer']));
        Livewire::test(StockTransferForm::class)
            ->assertSeeHtml('href="'.route('dashboard').'"')
            ->assertDontSeeHtml('href="'.route('inventory.overview').'"');
    }

    public function test_an_open_register_cannot_follow_a_company_switch(): void
    {
        $overview = Livewire::test(InventoryOverview::class);
        $movements = Livewire::test(StockMovementIndex::class);
        $expiry = Livewire::test(ExpiryCenter::class);
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        $overview->set('search', 'SKU')->assertForbidden();
        $movements->call('searchSelector', 'product', 'SKU')->assertForbidden();
        $expiry->set('search', 'SKU')->assertForbidden();
    }
}
