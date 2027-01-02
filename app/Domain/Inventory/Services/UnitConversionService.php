<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Services;

use App\Domain\Inventory\Exceptions\HistoricalConversionLockedException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class UnitConversionService
{
    /**
     * Convert quantity in specified unit to base quantity.
     */
    public function toBase(Quantity|string $quantity, ProductUnit $productUnit): Quantity
    {
        $qty = $quantity instanceof Quantity ? $quantity : Quantity::of($quantity);

        if (! $productUnit->active) {
            throw new InvalidUnitConversionException("Product unit [{$productUnit->id}] is inactive.");
        }

        $unit = $productUnit->unit;
        if ($unit !== null) {
            if (! $unit->active) {
                throw new InvalidUnitConversionException("Unit [{$unit->id}] is inactive.");
            }
            $qty->validateUnitConstraints($unit);
        }

        $conversion = BigDecimal::of((string) $productUnit->conversion_to_base);
        if ($conversion->isLessThanOrEqualTo(0)) {
            throw InvalidUnitConversionException::zeroOrNegative((string) $conversion);
        }

        if ($productUnit->is_base && ! $conversion->isEqualTo(BigDecimal::one())) {
            throw new InvalidUnitConversionException("Base product unit must have conversion factor of exactly 1.000000. Given [{$conversion}].");
        }

        $this->validateProductBaseInvariants($productUnit);

        return $qty->multiply($conversion);
    }

    /**
     * Convert base quantity to quantity in specified unit.
     */
    public function fromBase(Quantity|string $baseQuantity, ProductUnit $productUnit): Quantity
    {
        $qty = $baseQuantity instanceof Quantity ? $baseQuantity : Quantity::of($baseQuantity);

        if (! $productUnit->active) {
            throw new InvalidUnitConversionException("Product unit [{$productUnit->id}] is inactive.");
        }

        $unit = $productUnit->unit;
        if ($unit !== null && ! $unit->active) {
            throw new InvalidUnitConversionException("Unit [{$unit->id}] is inactive.");
        }

        $conversion = BigDecimal::of((string) $productUnit->conversion_to_base);
        if ($conversion->isLessThanOrEqualTo(0)) {
            throw InvalidUnitConversionException::zeroOrNegative((string) $conversion);
        }

        if ($productUnit->is_base && ! $conversion->isEqualTo(BigDecimal::one())) {
            throw new InvalidUnitConversionException("Base product unit must have conversion factor of exactly 1.000000. Given [{$conversion}].");
        }

        $this->validateProductBaseInvariants($productUnit);

        $converted = $qty->divide($conversion, Quantity::DEFAULT_SCALE, RoundingMode::HALF_UP);

        if ($unit !== null) {
            $converted->validateUnitConstraints($unit);
        }

        return $converted;
    }

    /**
     * Validate product declared base unit correspondence and exactly-one base row invariant.
     */
    public function validateProductBaseInvariants(ProductUnit $productUnit): void
    {
        /** @var Product|null $product */
        $product = $productUnit->product ?? Product::find($productUnit->product_id);
        if ($product === null) {
            throw new InvalidUnitConversionException("ProductUnit [{$productUnit->id}] references non-existent product [{$productUnit->product_id}].");
        }

        $unit = $productUnit->unit ?? Unit::find($productUnit->unit_id);
        $this->assertProductUnitCoherence($productUnit, $product, $unit instanceof Unit ? $unit : null);

        // Validate and fetch healthy base ProductUnit
        $this->getHealthyBaseUnit($product);
    }

    /**
     * Validate and retrieve the healthy base ProductUnit for a product under locks.
     */
    public function getHealthyBaseUnit(Product $product): ProductUnit
    {
        return $this->getHealthyBaseUnitForProduct($product);
    }

    /**
     * Validate the base configuration using current reads for both unit rows.
     */
    public function getHealthyBaseUnitWithLockedDeclaredUnit(Product $product): ProductUnit
    {
        return $this->getHealthyBaseUnitForProduct($product, lockDeclaredUnit: true);
    }

    /**
     * Freshly lock and validate the product, default sales unit, base unit invariants,
     * and selected sales unit in one cohesive operation, enforcing base quantity constraints.
     */
    public function resolveSelectedSalesUnitToBase(
        int $companyId,
        int $productId,
        ?int $selectedId,
        Quantity $quantity,
    ): ProductUnit {
        /** @var Product|null $product */
        $product = Product::where('company_id', $companyId)
            ->whereKey($productId)
            ->lockForUpdate()
            ->first();
        if ($product === null) {
            throw new InvalidUnitConversionException("Product [{$productId}] does not exist in company [{$companyId}].");
        }
        if (! $product->active) {
            throw new InvalidArgumentException('Inactive products cannot be used in a new sales document.');
        }

        $defaults = ProductUnit::where('company_id', $product->company_id)
            ->where('product_id', $product->id)
            ->where('active', true)
            ->where('is_default_sale', true)
            ->with('unit')
            ->lockForUpdate()
            ->get();
        if ($defaults->count() !== 1) {
            throw new InvalidArgumentException('Exactly one active default sales unit is required.');
        }

        /** @var ProductUnit $default */
        $default = $defaults->first();
        $defaultLoadedUnit = $default->getRelation('unit');
        $defaultUnit = $this->assertProductUnitCoherence(
            $default,
            $product,
            $defaultLoadedUnit instanceof Unit ? $defaultLoadedUnit : null
        );

        if ($selectedId === null || $selectedId === (int) $default->id) {
            $selected = $default;
            $selectedUnit = $defaultUnit;
        } else {
            /** @var ProductUnit $selected */
            $selected = ProductUnit::where('company_id', $product->company_id)
                ->where('product_id', $product->id)
                ->with('unit')
                ->whereKey($selectedId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $selected->active) {
                throw new InvalidUnitConversionException("Product unit [{$selected->id}] is inactive.");
            }

            $selectedLoadedUnit = $selected->getRelation('unit');
            $selectedUnit = $this->assertProductUnitCoherence(
                $selected,
                $product,
                $selectedLoadedUnit instanceof Unit ? $selectedLoadedUnit : null
            );
        }

        return $this->validateSalesSelection($product, $defaultUnit, $selected, $selectedUnit, $quantity);
    }

    /**
     * Lock the complete sales configuration for a single quote. No state survives
     * revision or confirmation. Unit choices use unit IDs, not membership IDs.
     *
     * @param  list<array{product:int,unit:int,quantity:Quantity}>  $lines
     * @return list<ProductUnit>
     */
    public function resolveQuoteUnits(int $companyId, array $lines): array
    {
        $choices = [];
        foreach ($lines as $line) {
            $choices[$line['product']][$line['unit']] = true;
        }
        $ids = array_keys($choices);
        $products = Product::where('company_id', $companyId)->whereKey($ids)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $memberships = ProductUnit::where('company_id', $companyId)->whereIn('product_id', $ids)
            ->where(function ($query) use ($choices) {
                $query->where('is_base', true)->orWhere('is_default_sale', true);
                foreach ($choices as $productId => $units) {
                    $query->orWhere(fn ($q) => $q->where('product_id', $productId)->whereIn('unit_id', array_keys($units)));
                }
            })
            ->orderBy('id')->lockForUpdate()->get();
        $units = Unit::where('company_id', $companyId)->whereIn('id', $memberships->pluck('unit_id')->unique())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $byProduct = $memberships->groupBy('product_id');
        $resolved = [];
        foreach ($lines as $line) {
            $product = $products->get($line['product']);
            $rows = $byProduct->get($line['product']);
            if (! $product?->active || ! $rows) {
                throw new InvalidArgumentException('Active product and sales mapping required.');
            }
            $active = $rows->where('active', true);
            $defaults = $active->where('is_default_sale', true);
            $matches = $active->where('unit_id', $line['unit']);
            if ($defaults->count() !== 1 || $matches->count() !== 1) {
                throw new InvalidArgumentException('Exactly one default and one selected sales mapping are required.');
            }
            $default = $defaults->sole();
            $selected = $matches->sole();
            $defaultUnit = $this->assertProductUnitCoherence($default, $product, $units->get($default->unit_id));
            $unit = $this->assertProductUnitCoherence($selected, $product, $units->get($selected->unit_id));
            $baseUnit = $units->get($product->base_unit_id);
            if (! $baseUnit) {
                throw new InvalidUnitConversionException('Declared base unit is missing.');
            }
            $selected->setRelation('unit', $unit);
            $resolved[] = $this->validateSalesSelection($product, $defaultUnit, $selected, $unit,
                $line['quantity'], $rows->where('is_base', true), $baseUnit);
        }

        return $resolved;
    }

    /** @param  Collection<int, ProductUnit>|null  $baseRows */
    private function validateSalesSelection(Product $product, Unit $defaultUnit, ProductUnit $selected, Unit $selectedUnit, Quantity $quantity, ?Collection $baseRows = null, ?Unit $baseUnit = null): ProductUnit
    {
        $quantity->validateUnitConstraints($selectedUnit);

        $conversion = BigDecimal::of((string) $selected->conversion_to_base);
        if ($conversion->isLessThanOrEqualTo(0)) {
            throw InvalidUnitConversionException::zeroOrNegative((string) $conversion);
        }
        if ($selected->is_base && ! $conversion->isEqualTo(BigDecimal::one())) {
            throw new InvalidUnitConversionException("Base product unit must have conversion factor of exactly 1.000000. Given [{$conversion}].");
        }

        // Reuse only units freshly queried in this invocation to avoid duplicate DB lookups.
        $fresh = [(int) $defaultUnit->id => $defaultUnit, (int) $selectedUnit->id => $selectedUnit];
        if ($baseUnit !== null) {
            $fresh[(int) $baseUnit->id] = $baseUnit;
        }
        $baseRow = $this->getHealthyBaseUnitForProduct($product, $fresh, lockedBaseRows: $baseRows);
        /** @var Unit $declaredBaseUnit */
        $declaredBaseUnit = $baseRow->getRelation('unit');

        $baseQuantity = $quantity->multiply($conversion);
        $baseQuantity->validateUnitConstraints($declaredBaseUnit);

        $selected->setRelation('product', $product);

        return $selected;
    }

    private function assertProductUnitCoherence(ProductUnit $productUnit, Product $product, ?Unit $unit): Unit
    {
        if ((int) $product->company_id !== (int) $productUnit->company_id) {
            throw new InvalidUnitConversionException("ProductUnit company [{$productUnit->company_id}] does not match Product company [{$product->company_id}].");
        }

        if ($unit === null) {
            throw new InvalidUnitConversionException("ProductUnit [{$productUnit->id}] references non-existent unit [{$productUnit->unit_id}].");
        }
        if ((int) $unit->company_id !== (int) $product->company_id) {
            throw new InvalidUnitConversionException("Unit [{$unit->id}] company [{$unit->company_id}] does not match Product company [{$product->company_id}].");
        }
        if (! $unit->active) {
            throw new InvalidUnitConversionException("Unit [{$unit->id}] is inactive.");
        }

        $isDeclaredBase = (int) $product->base_unit_id === (int) $productUnit->unit_id;
        if ($isDeclaredBase && ! $productUnit->is_base) {
            throw new InvalidUnitConversionException("Product [{$product->id}] declared base unit [{$productUnit->unit_id}] must have is_base=true.");
        }
        if (! $isDeclaredBase && $productUnit->is_base) {
            throw new InvalidUnitConversionException("ProductUnit [{$productUnit->id}] has is_base=true but unit [{$productUnit->unit_id}] does not match declared product base unit [{$product->base_unit_id}].");
        }

        return $unit;
    }

    /**
     * @param  array<int, Unit>  $freshUnitsById
     * @param  Collection<int, ProductUnit>|null  $lockedBaseRows
     */
    private function getHealthyBaseUnitForProduct(Product $product, array $freshUnitsById = [], bool $lockDeclaredUnit = false, ?Collection $lockedBaseRows = null): ProductUnit
    {
        // 1. Product declared base unit must exist, belong to same company, and be active
        $declaredBaseId = (int) $product->base_unit_id;
        $candidateUnit = $freshUnitsById[$declaredBaseId] ?? null;
        /** @var Unit|null $declaredBaseUnit */
        $declaredBaseUnit = ($candidateUnit instanceof Unit && (int) $candidateUnit->company_id === (int) $product->company_id)
            ? $candidateUnit
            : Unit::where('company_id', $product->company_id)
                ->where('id', $declaredBaseId)
                ->lock($lockDeclaredUnit ? true : null)
                ->first();
        if ($declaredBaseUnit === null) {
            throw new InvalidUnitConversionException("Product [{$product->id}] declared base unit [{$product->base_unit_id}] does not exist in company [{$product->company_id}].");
        }
        if (! $declaredBaseUnit->active) {
            throw new InvalidUnitConversionException("Product [{$product->id}] declared base unit [{$declaredBaseUnit->id}] is inactive.");
        }

        // 2. Exactly one base row invariant per product matching products.base_unit_id
        $baseRows = $lockedBaseRows ?? ProductUnit::where('company_id', $product->company_id)
            ->where('product_id', $product->id)
            ->where('is_base', true)
            ->lockForUpdate()
            ->get();

        if ($baseRows->isEmpty()) {
            throw new InvalidUnitConversionException("Product [{$product->id}] has no base ProductUnit row.");
        }

        if ($baseRows->count() > 1) {
            throw new InvalidUnitConversionException("Product [{$product->id}] has multiple [{$baseRows->count()}] base unit rows.");
        }

        /** @var ProductUnit $baseRow */
        $baseRow = $baseRows->first();
        if ((int) $baseRow->unit_id !== $declaredBaseId) {
            throw new InvalidUnitConversionException("Base ProductUnit unit_id [{$baseRow->unit_id}] does not match product base_unit_id [{$product->base_unit_id}].");
        }
        if (! $baseRow->active) {
            throw new InvalidUnitConversionException("Base ProductUnit for product [{$product->id}] is inactive.");
        }
        $baseConv = BigDecimal::of((string) $baseRow->conversion_to_base);
        if (! $baseConv->isEqualTo(BigDecimal::one())) {
            throw new InvalidUnitConversionException("Base ProductUnit must have conversion factor of exactly 1.000000. Given [{$baseConv}].");
        }

        $baseRow->setRelation('unit', $declaredBaseUnit);

        return $baseRow;
    }

    /**
     * Assert that unit conversion can be mutated for product.
     * Locked if any stock movements exist for this product.
     */
    public function assertCanMutateConversion(Product $product, int $unitId): void
    {
        $movement = StockMovement::where('company_id', $product->company_id)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first(['id']);

        if ($movement !== null) {
            throw HistoricalConversionLockedException::cannotMutateConversion($product->id, $unitId);
        }
    }
}
