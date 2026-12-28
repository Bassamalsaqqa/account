<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Builder;

/** Exact codes have precedence over SKUs, including when the labelled pack is unavailable. */
final readonly class ProductCodeMatch
{
    private function __construct(
        public ?Product $product,
        public ?ProductUnit $unit = null,
        public bool $invalidUnit = false,
    ) {}

    public static function scan(int $companyId, string $term, bool $stockOnly): self
    {
        return self::barcode($companyId, $term, $stockOnly)
            ?? new self(self::products($companyId, $stockOnly)->where('sku', $term)->first());
    }

    /** Only a completely unassigned code permits a fallback search. */
    public static function barcode(int $companyId, string $term, bool $stockOnly): ?self
    {
        $code = ProductBarcode::where('company_id', $companyId)->where('barcode', $term)->first();
        if ($code === null) {
            return null;
        }

        $product = self::products($companyId, $stockOnly)->find($code->product_id);
        if ($product === null || $code->unit_id === null) {
            return new self($product);
        }

        $unit = self::units($product)->where('unit_id', $code->unit_id)->first();

        return $unit === null ? new self(null, invalidUnit: true) : new self($product, $unit);
    }

    /** @return Builder<Product> */
    private static function products(int $companyId, bool $stockOnly): Builder
    {
        $query = Product::where('company_id', $companyId)->where('active', true);
        if ($stockOnly) {
            $query->where('product_type', Product::TYPE_STOCK)->where('track_stock', true);
        }

        return $query;
    }

    /** @return Builder<ProductUnit> */
    public static function units(Product $product): Builder
    {
        return ProductUnit::where('company_id', $product->company_id)
            ->where('product_id', $product->id)->where('active', true)
            ->whereHas('unit', fn ($unit) => $unit->where('company_id', $product->company_id)->where('active', true))
            ->where(function (Builder $units) use ($product): void {
                $units->where(fn (Builder $base) => $base
                    ->where('unit_id', $product->base_unit_id)->where('is_base', true)->where('conversion_to_base', 1))
                    ->orWhere(fn (Builder $pack) => $pack
                        ->where('unit_id', '!=', $product->base_unit_id)->where('is_base', false)->where('conversion_to_base', '>', 0));
            });
    }
}
