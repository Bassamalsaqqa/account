<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SalesProductSelection
{
    /** @return array{product_id: int, product_unit_id: int, item_description: string, unit_price: string, available_quantity: ?string} */
    public function select(int $productId, ?int $unitId, string $exchangeRate, ?int $warehouseId = null): array
    {
        $company = app(CompanyContext::class)->company();

        return DB::transaction(function () use ($company, $productId, $unitId, $exchangeRate, $warehouseId): array {
            $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($productId);
            $rules = app(SalesDocumentRules::class);
            $unit = $rules->selectedUnit($product, $unitId, Quantity::of('1'));
            $freshProduct = $unit->product instanceof Product ? $unit->product : $product;
            $rate = $this->positiveRate($exchangeRate);
            $price = $rules->suggestedPrice($freshProduct, $unit, $rate) ?? BigDecimal::zero()->toScale(2);
            $available = $this->selectionAvailability($freshProduct, $unit, $warehouseId);

            return ['product_id' => $productId, 'product_unit_id' => (int) $unit->id, 'item_description' => $freshProduct->displayName(), 'unit_price' => (string) $price, 'available_quantity' => $available];
        });
    }

    /** @return array{product_unit_id: int, available_quantity: ?string} */
    public function restoreDraftUnit(int $productId, int $unitId, mixed $quantity, ?int $warehouseId): array
    {
        $companyId = app(CompanyContext::class)->companyId();
        $rules = app(SalesDocumentRules::class);
        $quantity = $rules->quantity($quantity);

        return DB::transaction(function () use ($companyId, $rules, $productId, $unitId, $quantity, $warehouseId): array {
            $product = Product::where('company_id', $companyId)->lockForUpdate()->findOrFail($productId);
            $unit = $rules->selectedUnit($product, $unitId, $quantity);
            $freshProduct = $unit->product instanceof Product ? $unit->product : $product;

            return [
                'product_unit_id' => (int) $unit->id,
                'available_quantity' => $this->selectionAvailability($freshProduct, $unit, $warehouseId),
            ];
        });
    }

    private function selectionAvailability(Product $product, ProductUnit $unit, ?int $warehouseId): ?string
    {
        if (! $product->track_stock) {
            return null;
        }

        $query = InventoryBalance::where('company_id', $product->company_id)->where('product_id', $product->id);
        if ($warehouseId !== null) {
            $query->where('warehouse_id', $warehouseId);
        }

        return $this->formatAvailability((string) $query->sum('quantity_base'), $unit);
    }

    /**
     * Refresh display quantities for the selected lines in one invoice warehouse.
     *
     * @param  array<int, array{product_id: int, product_unit_id: ?int}>  $lines
     * @return array<int, ?string>
     */
    public function availableQuantities(array $lines, string $exchangeRate, ?int $warehouseId): array
    {
        if ($lines === []) {
            return [];
        }

        $companyId = app(CompanyContext::class)->companyId();
        $productIds = array_unique(array_column($lines, 'product_id'));
        $unitIds = array_unique(array_filter(array_column($lines, 'product_unit_id'), static fn (?int $id): bool => $id !== null));
        $products = Product::where('company_id', $companyId)->whereIn('id', $productIds)
            ->get(['id', 'company_id', 'base_unit_id', 'active', 'track_stock'])->keyBy('id');
        $unitsByProduct = ProductUnit::where('company_id', $companyId)->whereIn('product_id', $productIds)
            ->where(fn ($query) => $query->where('is_base', true)->orWhere('is_default_sale', true)->orWhereIn('id', $unitIds))
            ->with('unit:id,company_id,active,allows_fraction,decimal_places,name_ar')
            ->get(['id', 'company_id', 'product_id', 'unit_id', 'active', 'is_base', 'is_default_sale', 'conversion_to_base'])
            ->groupBy('product_id');

        $availability = [];
        $stockSelections = [];
        $rate = null;
        foreach ($lines as $index => $line) {
            $product = $products->get($line['product_id']);
            $units = $unitsByProduct->get($line['product_id'], collect());
            $unit = $this->availableUnit($product, $units, $line['product_unit_id']);

            if ($product === null || $unit === null) {
                // Let the canonical selector report invalid or inconsistent catalog data.
                [$product, $unit] = DB::transaction(function () use ($companyId, $line): array {
                    $lockedProduct = Product::where('company_id', $companyId)->lockForUpdate()->findOrFail($line['product_id']);
                    $unit = app(SalesDocumentRules::class)->selectedUnit($lockedProduct, $line['product_unit_id'], Quantity::of('1'));
                    $freshProduct = $unit->product instanceof Product ? $unit->product : $lockedProduct;

                    return [$freshProduct, $unit];
                });
            }

            $rate ??= $this->positiveRate($exchangeRate);
            $availability[$index] = null;
            if ($product->track_stock) {
                $stockSelections[$index] = $unit;
            }
        }

        if ($stockSelections !== []) {
            $balances = InventoryBalance::where('company_id', $companyId)
                ->whereIn('product_id', array_unique(array_map(static fn (ProductUnit $unit): int => $unit->product_id, $stockSelections)))
                ->whereHas('warehouse', fn ($query) => $query->withTrashed()->where('company_id', $companyId))
                ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
                ->groupBy('product_id')
                ->selectRaw('product_id, SUM(quantity_base) as on_hand')
                ->pluck('on_hand', 'product_id');

            foreach ($stockSelections as $index => $unit) {
                $availability[$index] = $this->formatAvailability((string) $balances->get($unit->product_id, '0'), $unit);
            }
        }

        return $availability;
    }

    /**
     * Recognize healthy selections using the loaded catalog facts. Other cases
     * go through SalesDocumentRules for the same validation and exception.
     *
     * @param  Collection<int, ProductUnit>  $units
     */
    private function availableUnit(?Product $product, Collection $units, ?int $unitId): ?ProductUnit
    {
        if ($product === null || ! $product->active) {
            return null;
        }

        $baseRows = $units->where('is_base', true);
        $base = $baseRows->first();
        if ($baseRows->count() !== 1 || $base === null || ! $base->active || $base->unit_id !== $product->base_unit_id
            || $base->unit === null || ! $base->unit->active || $base->unit->company_id !== $product->company_id
            || ! BigDecimal::of($base->conversion_to_base)->isEqualTo(1)) {
            return null;
        }

        $defaults = $units->where('is_default_sale', true)->where('active', true);
        $default = $defaults->first();
        $selected = $unitId === null ? $default : $units->firstWhere('id', $unitId);
        if ($defaults->count() !== 1 || $default === null || $selected === null || ! $selected->active) {
            return null;
        }

        foreach ([$default, $selected] as $unit) {
            if ($unit->unit === null || ! $unit->unit->active || $unit->unit->company_id !== $product->company_id
                || $unit->is_base !== ($unit->unit_id === $product->base_unit_id)) {
                return null;
            }
        }

        $conversion = BigDecimal::of($selected->conversion_to_base);
        if (! $conversion->isPositive()) {
            return null;
        }

        try {
            $one = Quantity::of('1');
            $one->validateUnitConstraints($selected->unit);
            $one->multiply($conversion)->validateUnitConstraints($base->unit);
        } catch (InvalidQuantityException) {
            return null;
        }

        return $selected;
    }

    /**
     * Refresh a whole document from the selected units or leave every price untouched.
     * A manual line, missing suggestion or retired unit needs explicit review.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, string>|null
     */
    public function suggestedPrices(array $lines, string $exchangeRate): ?array
    {
        $companyId = app(CompanyContext::class)->companyId();
        $products = Product::where('company_id', $companyId)->whereIn('id', array_column($lines, 'product_id'))
            ->with(['productUnits' => fn ($units) => $units->where('company_id', $companyId)->with('unit')])
            ->get(['id', 'company_id', 'base_unit_id', 'active', 'default_sale_price_base'])->keyBy('id');
        $rate = $this->positiveRate($exchangeRate);
        $rules = app(SalesDocumentRules::class);
        $prices = [];
        foreach ($lines as $index => $line) {
            $product = $products->get((int) ($line['product_id'] ?? 0));
            if ($product === null || empty($line['product_unit_id'])) {
                return null;
            }
            $unit = $this->availableUnit($product, $product->productUnits, (int) $line['product_unit_id']);
            if ($unit === null || ($price = $rules->suggestedPrice($product, $unit, $rate)) === null) {
                return null;
            }
            $prices[$index] = (string) $price;
        }

        return $prices;
    }

    private function positiveRate(string $exchangeRate): BigDecimal
    {
        $rate = BigDecimal::of($exchangeRate);
        if (! $rate->isPositive()) {
            throw new InvalidArgumentException('A positive exchange rate is required.');
        }

        return $rate;
    }

    private function formatAvailability(string $quantityBase, ProductUnit $unit): string
    {
        $quantity = BigDecimal::of($quantityBase)->dividedBy($unit->conversion_to_base, 6, RoundingMode::FLOOR);

        return SalesMoneyFormatter::formatQuantity((string) $quantity);
    }
}
