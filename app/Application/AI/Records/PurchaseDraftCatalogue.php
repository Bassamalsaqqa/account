<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Models\CompanyPurchaseSetting;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\Unit;
use App\Models\Vendor;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class PurchaseDraftCatalogue
{
    public function __construct(private int $companyId) {}

    public function vendor(string $name, string $reference, ?Purchase $existing = null): Vendor
    {
        $vendor = $this->exact(Vendor::where('company_id', $this->companyId)->where('status', 'active'),
            ['name_en', 'name_ar', 'code', 'business_name_en', 'business_name_ar'], $name);
        // The company lock serializes this check with ordinary draft creation.
        $duplicates = Purchase::where('company_id', $this->companyId)->where('vendor_id', $vendor->id)
            ->where('vendor_invoice_number', $reference)->where('status', '!=', Purchase::STATUS_VOID);
        if ($existing !== null) {
            if ($existing->company_id !== $this->companyId || $existing->vendor_id !== $vendor->id) {
                throw new InvalidArgumentException;
            }
            $duplicates->whereKeyNot($existing->id);
        }
        if ($duplicates->lockForUpdate()->first()) {
            throw new InvalidArgumentException;
        }

        return $vendor;
    }

    public function warehouse(?string $name): Warehouse
    {
        if ($name === null) {
            $id = CompanyPurchaseSetting::where('company_id', $this->companyId)->lockForUpdate()->value('default_receiving_warehouse_id');
            if ($id !== null) {
                $warehouse = Warehouse::where('company_id', $this->companyId)->where('active', true)
                    ->where('is_transit', false)->whereKey($id)->lockForUpdate()->first();
                if ($warehouse) {
                    return $warehouse;
                }
            }
        }

        return (new SalesDraftCatalogue($this->companyId))->warehouse($name);
    }

    /** @return array{Product,ProductUnit,Unit,?ProductBarcode,Unit} */
    public function item(string $name, ?string $code): array
    {
        $barcodes = ProductBarcode::where('company_id', $this->companyId)->where('barcode', $name)->limit(2)->lockForUpdate()->get();
        $barcode = $barcodes->first();
        $products = Product::where('company_id', $this->companyId)->where('active', true);
        $fields = ['name_en', 'name_ar', 'sku'];
        if ($barcode) {
            if ($barcodes->count() !== 1 || $barcode->barcode !== $name) {
                throw new InvalidArgumentException;
            }
            $product = (clone $products)->whereKey($barcode->product_id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
            $direct = $products->whereAny($fields, '=', $name)->limit(2)->lockForUpdate()->get();
            if ($direct->isNotEmpty() && ($barcode->unit_id !== null || $direct->count() !== 1 || ! $product->is($direct->first()))) {
                throw new InvalidArgumentException;
            }
        } else {
            $product = $this->exact($products, $fields, $name);
        }

        $units = Unit::where('company_id', $this->companyId)->where('active', true);
        $base = (clone $units)->whereKey($product->base_unit_id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
        $selection = ProductUnit::where('company_id', $this->companyId)->where('product_id', $product->id)->where('active', true);
        if ($code === null) {
            $selection->where('is_default_purchase', true);
        } else {
            $selection->where('unit_id', $this->exact(clone $units, ['code'], $code)->id);
        }
        $matches = $selection->limit(2)->lockForUpdate()->get();
        $mapping = $matches->first();
        if (! $mapping || $matches->count() !== 1 || ($barcode?->unit_id !== null && (int) $barcode->unit_id !== (int) $mapping->unit_id)) {
            throw new InvalidArgumentException;
        }
        $unit = $units->whereKey($mapping->unit_id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
        if (mb_strlen((string) $product->sku) > 128 || mb_strlen((string) $unit->name_ar) > 128 || mb_strlen((string) $unit->name_en) > 128) {
            throw new InvalidArgumentException;
        }

        return [$product, $mapping, $unit, $barcode, $base];
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $fields
     * @return T
     */
    private function exact(Builder $query, array $fields, string $value): Model
    {
        $matches = $query->whereAny($fields, '=', $value)->limit(2)->lockForUpdate()->get();
        $record = $matches->first();
        if (! $record || $matches->count() !== 1 || ! in_array($value, $record->only($fields), true)) {
            throw new InvalidArgumentException;
        }

        return $record;
    }
}
