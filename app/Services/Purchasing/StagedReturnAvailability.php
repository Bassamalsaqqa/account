<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\InventoryBalance;
use App\Models\InventoryLotBalance;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\Warehouse;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/** Draft guidance. Stock is neither reserved nor transferred until posting. */
final class StagedReturnAvailability
{
    /**
     * @return array{warehouse_id:int,warehouse_name:string,receipt_id:?int,receipt_date:?string,lines:array<int,array{quantity:string,lots:array<int,string>,stock_base:string}>}
     */
    public function forSource(Purchase $purchase, string $source): array
    {
        $tenant = $purchase->company_id;
        if (! $purchase->is_staged || ! $purchase->isPosted() || app(CompanyContext::class)->companyId() !== $tenant) {
            throw $this->unavailable();
        }
        $notes = GoodsReceiptNote::where('company_id', $tenant)
            ->where('purchase_id', $purchase->id)->where('status', GoodsReceiptNote::STATUS_POSTED);
        $receipt = null;
        if ($source !== 'transit') {
            $notes->where('public_id', $source);
            $receipt = (clone $notes)->first() ?? throw $this->unavailable();
        }
        $warehouse = Warehouse::where('company_id', $tenant)->where('active', true)
            ->where('is_transit', $receipt === null)
            ->find($receipt->warehouse_id ?? $purchase->warehouse_id) ?? throw $this->unavailable();

        $lines = $purchase->lines()->where('company_id', $tenant)->with(['lots', 'productUnit.unit', 'product.baseUnit'])->get();
        $stock = InventoryBalance::where('company_id', $tenant)->where('warehouse_id', $warehouse->id)
            ->whereIn('product_id', $lines->pluck('product_id'))->pluck('quantity_base', 'product_id');
        $lotStock = InventoryLotBalance::where('company_id', $tenant)->where('warehouse_id', $warehouse->id)
            ->whereIn('lot_id', $lines->flatMap(fn ($line) => $line->lots->pluck('created_inventory_lot_id')))
            ->pluck('quantity_base', 'lot_id');

        // Physical returns consume their own receipt, never the remaining transit entitlement.
        $received = GoodsReceiptNoteLine::where('company_id', $tenant)
            ->whereIn('goods_receipt_note_id', $notes->select('id'))
            ->selectRaw('purchase_line_id, COALESCE(lot_id, 0) AS lot_key, SUM(quantity_base) AS received')
            ->groupBy('purchase_line_id', 'lot_id')->get()->groupBy('purchase_line_id');
        $returned = DB::table('purchase_return_allocations as a')
            ->join('purchase_return_lines as l', 'l.id', '=', 'a.purchase_return_line_id')
            ->join('purchase_returns as r', 'r.id', '=', 'a.purchase_return_id')
            ->whereColumn('l.purchase_return_id', 'r.id')
            ->where('r.company_id', $tenant)->where('l.company_id', $tenant)->where('a.company_id', $tenant)
            ->where('r.purchase_id', $purchase->id)->where('r.status', PurchaseReturn::STATUS_POSTED)
            ->where('r.origin_goods_receipt_note_id', $receipt?->id)
            ->selectRaw('l.purchase_line_id, COALESCE(a.inventory_lot_id, 0) AS lot_key, SUM(a.quantity_base) AS returned')
            ->groupBy('l.purchase_line_id', 'a.inventory_lot_id')->get()->groupBy('purchase_line_id');

        $limits = [];
        foreach ($lines as $line) {
            $ratio = BigDecimal::of($line->unit_conversion_ratio);
            $unit = $line->productUnit->unit;
            $baseUnit = $line->product->baseUnit;
            $scale = $unit->allows_fraction ? min(6, (int) $unit->decimal_places) : 0;
            $baseScale = $baseUnit->allows_fraction ? min(6, (int) $baseUnit->decimal_places) : 0;
            $in = $received->get($line->id, collect())->pluck('received', 'lot_key');
            $out = $returned->get($line->id, collect())->pluck('returned', 'lot_key');
            $available = BigDecimal::of($stock->get($line->product_id, '0'));
            $lots = [];
            $total = BigDecimal::zero();
            // Key zero denotes the single non-lot allocation.
            foreach ($line->lots->isEmpty() ? [null] : $line->lots as $lot) {
                if ($lot !== null && ($lot->created_inventory_lot_id === null || $lot->stock_movement_id === null)) {
                    continue;
                }
                $id = $lot->created_inventory_lot_id ?? 0;
                $ordered = BigDecimal::of($lot->quantity_base ?? $line->quantity_base);
                $amount = BigDecimal::of($in->get($id, '0'));
                $entitled = ($receipt ? $amount : $ordered->minus($amount))->minus($out->get($id, '0'));
                $balance = $lot ? $lotStock->get($id, '0') : $available;
                $limit = $this->documentUnits(BigDecimal::min($entitled, $available, $balance), $ratio, $scale, $baseScale);
                if ($lot !== null) {
                    $lots[$lot->id] = (string) $limit;
                }
                $total = $total->plus($limit);
            }
            $limits[$line->id] = ['quantity' => (string) BigDecimal::min($total, $this->documentUnits($available, $ratio, $scale, $baseScale)), 'lots' => $lots, 'stock_base' => (string) $available];
        }

        return [
            'warehouse_id' => $warehouse->id, 'warehouse_name' => $warehouse->displayName(),
            'receipt_id' => $receipt?->id, 'receipt_date' => $receipt?->receipt_date->toDateString(), 'lines' => $limits,
        ];
    }

    private function documentUnits(BigDecimal $base, BigDecimal $ratio, int $scale, int $baseScale): BigDecimal
    {
        if (! $base->isPositive() || ! $ratio->isPositive()) {
            return BigDecimal::zero();
        }

        // In the smallest permitted units, a ratio p/q requires a multiple of q steps.
        $step = $ratio->withPointMovedRight($baseScale - $scale)->toBigRational()->simplified()->getDenominator();
        $units = $base->dividedBy($ratio, $scale, RoundingMode::DOWN)->getUnscaledValue();

        return BigDecimal::ofUnscaledValue($units->quotient($step)->multipliedBy($step), $scale);
    }

    public static function baseQuantity(PurchaseLine $line, Quantity $quantity): BigDecimal
    {
        try {
            $quantity->validateUnitConstraints($line->productUnit->unit);
            $base = Quantity::of($quantity->toBigDecimal()->multipliedBy($line->unit_conversion_ratio));
            $base->validateUnitConstraints($line->product->baseUnit);

            return $base->toBigDecimal()->toScale(6);
        } catch (InvalidQuantityException) {
            throw new PurchaseReturnValidationException('return_origin.unit', 'Return quantity does not fit the purchase or base unit.');
        }
    }

    public function bindDraft(Purchase $purchase, PurchaseReturn $draft, string $source): void
    {
        $draft->assertMutableDraft();
        if ($draft->company_id !== $purchase->company_id || $draft->purchase_id !== $purchase->id) {
            throw $this->unavailable();
        }
        $capacity = $this->forSource($purchase, $source);
        if ($capacity['receipt_date'] !== null && $draft->return_date->toDateString() < $capacity['receipt_date']) {
            throw new PurchaseReturnValidationException('return_origin.before_receipt', 'Return cannot precede the selected receipt.');
        }
        $byProduct = [];
        foreach ($draft->lines()->with('allocations')->get() as $line) {
            $limit = $capacity['lines'][$line->purchase_line_id] ?? throw $this->unavailable();
            $product = $line->product_id;
            $byProduct[$product] = ($byProduct[$product] ?? BigDecimal::zero())->plus($line->quantity_base);
            if ($byProduct[$product]->isGreaterThan($limit['stock_base'])
                || BigDecimal::of($line->quantity)->isGreaterThan($limit['quantity'])) {
                throw $this->unavailable();
            }
            $requested = [];
            foreach ($line->allocations as $allocation) {
                $lot = $allocation->purchase_line_lot_id;
                if ($lot !== null) {
                    $requested[$lot] = ($requested[$lot] ?? BigDecimal::zero())->plus($allocation->quantity);
                    if ($requested[$lot]->isGreaterThan($limit['lots'][$lot] ?? '0')) {
                        throw $this->unavailable();
                    }
                }
            }
        }
        $draft->origin_goods_receipt_note_id = $capacity['receipt_id'];
        $draft->origin_warehouse_id = $capacity['receipt_id'] === null ? null : $capacity['warehouse_id'];
        $draft->save();
    }

    private function unavailable(): PurchaseReturnValidationException
    {
        return new PurchaseReturnValidationException('return_origin.unavailable', 'Return source or quantity is unavailable.');
    }
}
