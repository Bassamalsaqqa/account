<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Exceptions\NoActiveCompanyException;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Sales\SalesProductSelection;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

final class InvoiceAvailabilityTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    private Unit $baseUnit;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesFixtures();
        $this->baseUnit = Unit::create(['code' => 'decimal', 'name_ar' => 'Decimal', 'allows_fraction' => true, 'decimal_places' => 6, 'active' => true]);
        $this->warehouse = Warehouse::where('is_default', true)->firstOrFail();
    }

    public function test_draft_mount_and_warehouse_changes_refresh_only_display_quantities(): void
    {
        $base = $this->createProduct('Stock');
        $alternate = $this->alternate($base);
        $service = $this->createProduct('Service', false);
        $second = Warehouse::create(['code' => 'annex', 'name_ar' => 'Annex', 'active' => true]);
        $this->balance($base, $this->warehouse, '8.000001');
        $this->balance($base, $second, '2.012345');

        $invoice = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1',
            'issue_date' => '2026-11-29',
            'lines' => [
                $this->line($base),
                $this->line($alternate),
                $this->line($service),
                ['item_description' => 'Manual line', 'quantity' => '1', 'unit_price' => '19.00'],
            ],
        ]);

        $form = Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id])
            ->assertSetStrict('lines.0.available_quantity', '8.000001')
            ->assertSetStrict('lines.1.available_quantity', '2.285714')
            ->assertSetStrict('lines.2.available_quantity', null);
        $originalLines = $form->get('lines');
        $this->assertArrayNotHasKey('available_quantity', $originalLines[3]);

        $form->set('warehouse_id', $second->id)
            ->assertSetStrict('lines.0.available_quantity', '2.012345')
            ->assertSetStrict('lines.1.available_quantity', '0.574955')
            ->assertSetStrict('lines.2.available_quantity', null);

        $expected = $originalLines;
        $expected[0]['available_quantity'] = '2.012345';
        $expected[1]['available_quantity'] = '0.574955';
        $form->assertSetStrict('lines', $expected);

        $form->set('warehouse_id', null)
            ->assertSetStrict('lines.0.available_quantity', '10.012346')
            ->assertSetStrict('lines.1.available_quantity', '2.86067');
        $this->assertSame($this->warehouse->id, $invoice->fresh()->warehouse_id);
    }

    public function test_warehouse_refresh_excludes_other_companies_and_retains_default_unit_fallback(): void
    {
        $base = $this->createProduct('Stock');
        $alternate = $this->alternate($base);
        $base->update(['is_default_sale' => false]);
        $alternate->update(['is_default_sale' => true]);
        $this->balance($base, $this->warehouse, '8');
        $context = app(CompanyContext::class);
        $context->clear();
        $foreignCompany = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'Foreign company', 'base_currency_code' => 'ILS']);
        $context->setCompany($foreignCompany, $this->owner);
        $foreignWarehouse = Warehouse::where('is_default', true)->firstOrFail();
        $foreignProduct = Product::create([
            'company_id' => $foreignCompany->id,
            'name_ar' => 'Foreign product',
            'base_unit_id' => Unit::where('code', 'piece')->firstOrFail()->id,
            'product_type' => Product::TYPE_NON_STOCK,
        ]);
        $context->setCompany($this->company, $this->owner);

        // Simulate bad historical balances referencing an otherwise valid product or warehouse.
        DB::table('inventory_balances')->insert([
            ['company_id' => $this->company->id, 'product_id' => $base->product_id, 'warehouse_id' => $foreignWarehouse->id, 'quantity_base' => '100'],
            ['company_id' => $foreignCompany->id, 'product_id' => $base->product_id, 'warehouse_id' => $this->warehouse->id, 'quantity_base' => '200'],
        ]);

        $form = new InvoiceForm;
        $form->lines = [4 => ['product_id' => $base->product_id, 'product_unit_id' => null]];
        $form->warehouse_id = $foreignWarehouse->id;
        $form->updatedWarehouseId();
        $this->assertSame('0', $form->lines[4]['available_quantity']);
        $this->assertNull($form->lines[4]['product_unit_id']);

        $form->warehouse_id = null;
        $form->updatedWarehouseId();
        $this->assertSame('2.285714', $form->lines[4]['available_quantity']);

        $form->lines[4]['product_id'] = $foreignProduct->id;
        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage(Product::class);
        $form->updatedWarehouseId();
    }

    public function test_warehouse_refresh_query_budget_is_constant_for_distinct_stock_products(): void
    {
        $lines = [];
        for ($i = 1; $i <= 100; $i++) {
            $base = $this->createProduct("Stock {$i}");
            $this->balance($base, $this->warehouse, (string) $i);
            $lines[] = $this->line($base);
        }

        $queries = [];
        foreach ([1, 10, 100] as $count) {
            $form = new InvoiceForm;
            $form->warehouse_id = $this->warehouse->id;
            $form->lines = array_slice($lines, 0, $count);

            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $form->updatedWarehouseId();
                $queries[] = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $this->assertSame(array_map('strval', range(1, $count)), array_column($form->lines, 'available_quantity'));
        }

        $this->assertSame($queries[0], $queries[1]);
        $this->assertSame($queries[0], $queries[2]);
        $this->assertLessThanOrEqual(6, $queries[2]);
    }

    public function test_warehouse_refresh_preserves_prices_with_a_zero_foreign_rate(): void
    {
        $base = $this->createProduct('Stock');
        $line = $this->line($this->alternate($base));
        $this->balance($base, $this->warehouse, '8.000001');
        $form = new InvoiceForm;
        $form->currency_code = 'USD';
        $form->exchange_rate = '0';
        $form->warehouse_id = $this->warehouse->id;
        $form->lines = [$line];

        $form->updatedWarehouseId();

        $this->assertSame([$line + ['available_quantity' => '2.285714']], $form->lines);
        $this->assertSame('0', $form->exchange_rate);
    }

    public function test_price_selection_rejects_a_nonpositive_rate(): void
    {
        $selected = $this->alternate($this->createProduct('Stock'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A positive exchange rate is required.');
        app(SalesProductSelection::class)->select($selected->product_id, $selected->id, '0', $this->warehouse->id);
    }

    #[DataProvider('invalidSelections')]
    public function test_warehouse_refresh_preserves_refusals(string $problem, string $exception, string $message): void
    {
        $base = $this->createProduct('Stock');
        $selected = $this->alternate($base);
        $form = new InvoiceForm;

        match ($problem) {
            'inactive product' => $base->product->update(['active' => false]),
            'missing product' => $base->product->delete(),
            'wrong product unit' => $selected = $this->createProduct('Other stock'),
            'inactive product unit' => $selected->update(['active' => false]),
            'inactive unit' => $selected->unit->update(['active' => false]),
            'invalid base precision' => $this->baseUnit->update(['allows_fraction' => false]),
            'no default' => $base->update(['is_default_sale' => false]),
            'duplicate default' => $selected->update(['is_default_sale' => true]),
            'no context' => app(CompanyContext::class)->clear(),
        };

        $form->lines = [['product_id' => $base->product_id, 'product_unit_id' => $selected->id]];
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $form->updatedWarehouseId();
    }

    public static function invalidSelections(): array
    {
        return [
            'inactive product' => ['inactive product', InvalidArgumentException::class, 'Inactive products cannot be used'],
            'missing product' => ['missing product', ModelNotFoundException::class, Product::class],
            'wrong product unit' => ['wrong product unit', ModelNotFoundException::class, ProductUnit::class],
            'inactive product unit' => ['inactive product unit', InvalidUnitConversionException::class, 'is inactive'],
            'inactive unit' => ['inactive unit', InvalidUnitConversionException::class, 'is inactive'],
            'invalid base precision' => ['invalid base precision', InvalidQuantityException::class, 'does not allow fractional quantities'],
            'no default' => ['no default', InvalidArgumentException::class, 'Exactly one active default sales unit is required.'],
            'duplicate default' => ['duplicate default', InvalidArgumentException::class, 'Exactly one active default sales unit is required.'],
            'no context' => ['no context', NoActiveCompanyException::class, 'An active company context is required'],
        ];
    }

    private function createProduct(string $name, bool $trackStock = true): ProductUnit
    {
        $product = Product::create([
            'company_id' => $this->company->id,
            'name_ar' => $name,
            'base_unit_id' => $this->baseUnit->id,
            'product_type' => $trackStock ? Product::TYPE_STOCK : Product::TYPE_NON_STOCK,
            'track_stock' => $trackStock,
        ]);

        return ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $product->id,
            'unit_id' => $this->baseUnit->id,
            'conversion_to_base' => '1',
            'is_base' => true,
            'is_default_sale' => true,
        ]);
    }

    private function alternate(ProductUnit $base): ProductUnit
    {
        $pack = Unit::create(['code' => 'custom-pack', 'name_ar' => 'Pack', 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true]);

        return ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $base->product_id,
            'unit_id' => $pack->id,
            'conversion_to_base' => '3.5',
        ]);
    }

    private function balance(ProductUnit $base, Warehouse $warehouse, string $quantity): void
    {
        InventoryBalance::create(['product_id' => $base->product_id, 'warehouse_id' => $warehouse->id, 'quantity_base' => $quantity]);
    }

    private function line(ProductUnit $unit): array
    {
        return [
            'product_id' => $unit->product_id,
            'product_unit_id' => $unit->id,
            'item_description' => 'Item',
            'quantity' => '1',
            'unit_price' => '19.00',
        ];
    }
}
