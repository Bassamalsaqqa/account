<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\Inventory\PostOpeningStockAction;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\DocumentSequence;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\SalesInvoice;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Support\Str;

trait AssistantSaleFixture
{
    use SalesCorrectionFixtures;

    protected const SALE_EN = 'Sell 4 reams ST-301, 3 ST-302 and 2 ST-303 to Al Nada Books, ILS 100 cash received';

    protected const SALE_AR = 'بيع للندى ٤ رزم ورق A4 و٣ دفاتر جامعية وعلبتين حبر أقلام. قبضت ١٠٠';

    protected Warehouse $warehouse;

    /** @var list<Product> */
    protected array $products = [];

    protected SalesInvoice $priorInvoice;

    protected function assistantSaleFixture(): void
    {
        $this->salesFixtures();
        $this->customer->update(['name_ar' => 'الندى', 'name_en' => 'Al Nada Books']);
        $this->cash = MoneyAccount::where('company_id', $this->company->id)->where('currency_code', 'ILS')
            ->where('account_type', 'cash')->sole();
        $this->warehouse = Warehouse::where('company_id', $this->company->id)->where('is_default', true)->firstOrFail();
        $today = now($this->company->timezone);
        foreach ([
            ['A4 paper', 'ورق A4', 'ream', 'رزمة', '25'],
            ['College notebook', 'دفتر جامعي', 'notebook', 'دفتر', '12'],
            ['Pen ink', 'حبر أقلام', 'box', 'علبة', '18'],
        ] as $index => [$en, $ar, $unitName, $unitAr, $price]) {
            $unit = Unit::create(['company_id' => $this->company->id, 'code' => 'test-'.$unitName,
                'name_en' => $unitName, 'name_ar' => $unitAr, 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true]);
            $this->products[] = $product = Product::create(['company_id' => $this->company->id,
                'sku' => 'ST-30'.($index + 1), 'name_en' => $en, 'name_ar' => $ar, 'product_type' => 'stock',
                'track_stock' => true, 'base_unit_id' => $unit->id, 'default_sale_price_base' => $price,
                'active' => true, 'created_by' => $this->owner->id]);
            ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
                'unit_id' => $unit->id, 'is_base' => true, 'is_default_sale' => true, 'is_default_purchase' => true, 'conversion_to_base' => '1']);
            app(PostOpeningStockAction::class)->execute(company: $this->company, product: $product,
                warehouse: $this->warehouse, quantity: Quantity::of(50), unitCostBase: '4', user: $this->owner,
                idempotencyKey: (string) Str::ulid(), unitId: $unit->id, movementDate: $today->copy()->subDays(10)->toDateString());
        }
        DocumentSequence::updateOrCreate(['company_id' => $this->company->id,
            'document_type' => DocumentSequence::TYPE_SALES_INVOICE, 'year' => 0],
            ['prefix' => 'INV', 'padding' => 4, 'next_number' => 1032, 'reset_policy' => 'never']);
        $this->priorInvoice = $this->invoice('24', '1', 'ILS', [
            'warehouse_id' => $this->warehouse->id, 'issue_date' => $today->copy()->subDays(5)->toDateString(),
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper', 'quantity' => '6', 'unit_price' => '24']],
        ]);
    }
}
