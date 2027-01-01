<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessWorkflow;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\Inventory\InventoryOverview;
use App\Livewire\Pages\Products\ProductDetail;
use App\Models\InventoryCostState;
use App\Models\PostingBatch;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class InventoryPresentationTest extends Phase5ETestCase
{
    public function test_valuation_sums_exact_company_values_before_rounding_and_skips_restricted_reads(): void
    {
        $this->activate($this->owner);
        Livewire::test(InventoryOverview::class)->assertViewHas('totalValuation', '0.00');

        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة أخرى', 'name_en' => 'Other company', 'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        $foreign = $this->product->replicate(['public_id']);
        $foreign->company_id = $other->id;
        $foreign->base_unit_id = Unit::where('code', 'piece')->firstOrFail()->id;
        $foreign->save();
        InventoryCostState::create(['company_id' => $other->id, 'product_id' => $foreign->id, 'inventory_value_base' => '123.45']);
        $this->activate($this->owner);
        $this->createAndPostPurchase();
        $second = $this->product->replicate(['public_id']);
        $second->sku = 'VALUATION-02';
        $second->save();
        foreach ([[$this->product, '90071992547409.991000'], [$second, '0.004000']] as [$product, $value]) {
            InventoryCostState::updateOrCreate(
                ['company_id' => $this->company->id, 'product_id' => $product->id],
                ['inventory_value_base' => $value],
            );
        }

        DB::enableQueryLog();
        try {
            Livewire::test(InventoryOverview::class)
                ->assertViewHas('totalValuation', '90,071,992,547,410.00')
                ->assertViewHas('stockBalances', fn ($rows) => $rows->total() === 1)
                ->set('search', 'NO-MATCH-VALUATION')
                ->assertViewHas('stockBalances', fn ($rows) => $rows->total() === 0)
                ->assertViewHas('totalValuation', '90,071,992,547,410.00');
            $costReads = static fn () => collect(DB::getQueryLog())
                ->filter(fn ($entry) => str_contains($entry['query'], 'inventory_cost_states'));
            $this->assertCount(2, $costReads());
            foreach ($costReads() as $read) {
                $this->assertStringContainsString('sum(', strtolower($read['query']));
                $this->assertContains($this->company->id, $read['bindings']);
            }

            $this->activate($this->customActor(['inventory.stock.view']));
            DB::flushQueryLog();
            Livewire::test(InventoryOverview::class)->assertOk()->assertDontSee('90,071,992,547,410.00');
            $this->assertEmpty($costReads());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_location_search_uses_real_barcodes_and_shared_page_sizes_without_writes(): void
    {
        $this->createAndPostPurchase(['lines' => [['quantity' => '3', 'unit_cost' => '13.57']]]);
        $this->product->update(['minimum_stock_base' => '5']);
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $this->product->id,
            'barcode' => 'SYNTHETIC-LOCATION-BARCODE', 'type' => 'code128', 'is_primary' => true]);
        $before = [PostingBatch::count(), StockMovement::count()];
        $this->activate($this->customActor(['inventory.stock.view']));
        Livewire::test(InventoryOverview::class)
            ->assertViewHas('stockBalances', fn ($rows) => $rows->perPage() === 50)
            ->set('perPage', 200)
            ->assertViewHas('stockBalances', fn ($rows) => $rows->perPage() === 200)
            ->set('search', 'SYNTHETIC-LOCATION-BARCODE')
            ->assertViewHas('stockBalances', fn ($rows) => $rows->total() === 1)
            ->set('stockFilter', 'low_stock')
            ->assertViewHas('stockBalances', fn ($rows) => $rows->total() === 1)
            ->set('stockFilter', 'out_of_stock')
            ->assertViewHas('stockBalances', fn ($rows) => $rows->total() === 0)
            ->assertDontSee('13.57');
        $this->assertSame($before, [PostingBatch::count(), StockMovement::count()]);
    }

    public function test_stock_packages_and_warehouse_remainders_are_bilingual_read_only_and_cost_redacted(): void
    {
        $carton = Unit::create(['company_id' => $this->company->id, 'code' => 'carton-test', 'name_ar' => 'كرتونة', 'name_en' => 'Carton', 'active' => true, 'allows_fraction' => false, 'decimal_places' => 0]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->product->id, 'unit_id' => $carton->id,
            'conversion_to_base' => '24', 'active' => true]);
        $this->product->update(['minimum_stock_base' => '60']);
        $this->createAndPostPurchase(['lines' => [['quantity' => '53', 'unit_cost' => '13.57']]]);
        $before = [PostingBatch::count(), StockMovement::count()];
        $reader = $this->customActor(['inventory.stock.view']);
        $this->activate($reader);
        foreach (['ar' => 'كرتونة', 'en' => 'Carton'] as $locale => $label) {
            app()->setLocale($locale);
            Livewire::test(ProductDetail::class, ['publicId' => $this->product->public_id])->assertViewHas('stockTotal', '53.000000')->assertSee('53')->assertDontSee('53.000000')->assertSee($label)->assertDontSee('13.57')
                ->call('setTab', 'warehouses')->assertSee($label);
            Livewire::test(InventoryOverview::class)->assertSee($label)->assertDontSee('13.57');
        }
        $this->assertSame($before, [PostingBatch::count(), StockMovement::count()]);
    }
}
