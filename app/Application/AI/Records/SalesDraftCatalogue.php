<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\CompanyInventorySettings;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Sales\SalesDocumentRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class SalesDraftCatalogue
{
    public function __construct(private int $companyId) {}

    public function customer(string $name, ?string $publicId = null): Customer
    {
        return $this->exact(Customer::where('company_id', $this->companyId)->where('status', 'active')
            ->when($publicId !== null, fn ($q) => $q->where('public_id', $publicId)),
            ['name_en', 'name_ar', 'code', 'business_name_en', 'business_name_ar'], $name);
    }

    public function warehouse(?string $name, ?string $publicId = null): Warehouse
    {
        $query = Warehouse::where('company_id', $this->companyId)->where('active', true)->where('is_transit', false)
            ->when($publicId !== null, fn ($q) => $q->where('public_id', $publicId));
        if ($name !== null) {
            return $this->exact($query, ['name_en', 'name_ar', 'code'], $name);
        }
        $id = CompanyInventorySettings::where('company_id', $this->companyId)->lockForUpdate()->value('default_warehouse_id');

        return $query->whereKey($id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
    }

    public function tax(?string $code): ?TaxRate
    {
        if ($code === null) {
            return null;
        }
        $tax = $this->exact(TaxRate::where('company_id', $this->companyId)->where('active', true), ['code'], $code);
        if (! in_array($tax->calculation, [TaxRate::CALC_INCLUSIVE, TaxRate::CALC_EXCLUSIVE], true)) {
            throw new InvalidArgumentException;
        }

        return $tax;
    }

    /** @return array{Product,ProductUnit,Unit,?ProductBarcode} */
    public function item(string $name, ?string $code, Quantity $quantity, ?string $publicId = null): array
    {
        // A handoff carries an already selected product label, never a barcode scan.
        $barcode = $publicId !== null ? null : ProductBarcode::where('company_id', $this->companyId)->where('barcode', $name)->lockForUpdate()->first();
        if ($barcode && $barcode->barcode !== $name) {
            throw new InvalidArgumentException;
        }
        $products = Product::where('company_id', $this->companyId)->where('active', true)
            ->when($publicId !== null, fn ($q) => $q->where('public_id', $publicId));
        $fields = ['name_en', 'name_ar', 'sku'];
        if ($barcode) {
            $product = (clone $products)->whereKey($barcode->product_id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
            $direct = $products->whereAny($fields, '=', $name)->limit(2)->lockForUpdate()->get();
            if ($direct->isNotEmpty() && ($barcode->unit_id !== null || $direct->count() !== 1 || ! $product->is($direct->first()))) {
                throw new InvalidArgumentException;
            }
        } else {
            $product = $this->exact($products, $fields, $name);
        }

        $units = Unit::where('company_id', $this->companyId)->where('active', true);
        $unitId = $barcode?->unit_id;
        if ($code !== null) {
            $unit = $this->exact(clone $units, ['code'], $code);
            if ($unitId !== null && (int) $unitId !== (int) $unit->id) {
                throw new InvalidArgumentException;
            }
            $unitId = $unit->id;
        }
        $selection = ProductUnit::where('company_id', $this->companyId)->where('product_id', $product->id)->where('active', true);
        $matches = ($code === null ? $selection->where('is_default_sale', true) : $selection->where('unit_id', $unitId))
            ->limit(2)->lockForUpdate()->get();
        if ($matches->count() !== 1 || ! ($selected = $matches->first())) {
            throw new InvalidArgumentException;
        }
        if ($unitId !== null && (int) $selected->unit_id !== (int) $unitId) {
            throw new InvalidArgumentException;
        }
        $unit = $units->whereKey($selected->unit_id)->lockForUpdate()->first() ?? throw new InvalidArgumentException;
        // Both document types snapshot both translations. A catalogue name
        // can be longer than the corresponding field in a saved document.
        if (mb_strlen((string) $product->sku) > 64 || mb_strlen((string) $unit->name_ar) > 100 || mb_strlen((string) $unit->name_en) > 100) {
            throw new InvalidArgumentException;
        }
        $mapping = app(SalesDocumentRules::class)->selectedUnit($product, (int) $selected->id, $quantity);

        return [$product, $mapping, $unit, $barcode];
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
