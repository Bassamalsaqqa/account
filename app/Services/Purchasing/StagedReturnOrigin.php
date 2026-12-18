<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnAllocation;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

final readonly class StagedReturnOrigin
{
    /** @param list<StockTransferLineCommand> $lines */
    private function __construct(public Warehouse $warehouse, public array $lines) {}

    /** Called after locking the purchase, return and allocations and validating draft economics. */
    public static function resolve(Purchase $purchase, PurchaseReturn $return, Warehouse $transit): ?self
    {
        $company = (int) $purchase->company_id;
        $grnId = $return->origin_goods_receipt_note_id;
        $warehouseId = $return->origin_warehouse_id;
        if (($grnId === null) !== ($warehouseId === null)
            || (bool) $transit->is_transit !== (bool) $purchase->is_staged
            || (! $purchase->is_staged && $grnId !== null)) {
            throw new InvalidArgumentException('Invalid purchase return origin.');
        }
        if (! $purchase->is_staged) {
            return null;
        }

        $warehouse = null;
        $grn = null;
        if ($grnId !== null) {
            $grn = GoodsReceiptNote::where('company_id', $company)->where('purchase_id', $purchase->id)
                ->where('warehouse_id', $warehouseId)->where('status', GoodsReceiptNote::STATUS_POSTED)
                ->whereKey($grnId)->lockForUpdate()->first();
            $warehouse = Warehouse::where('company_id', $company)->whereKey($warehouseId)
                ->where('active', true)->where('is_transit', false)->lockForUpdate()->first();
            if (! $warehouse || ! $grn || $grn->receipt_date->lt($purchase->purchase_date)
                || $return->return_date->lt($grn->receipt_date)) {
                throw new InvalidArgumentException('Invalid physical receipt, warehouse or return date.');
            }
        }

        $lines = [];
        foreach ($return->lines as $line) {
            $original = PurchaseLine::where('company_id', $company)->where('purchase_id', $purchase->id)
                ->where('product_id', $line->product_id)->lockForUpdate()->findOrFail($line->purchase_line_id);
            $product = Product::where('company_id', $company)->lockForUpdate()->findOrFail($original->product_id);
            // Multiple allocations against the same receipt must share one limit.
            $requested = [];
            foreach ($line->allocations as $allocation) {
                $id = (int) $allocation->original_stock_movement_id;
                $requested[$id] = ($requested[$id] ?? BigDecimal::zero())->plus((string) $allocation->quantity_base);
            }
            foreach ($requested as $id => $quantity) {
                $receipt = StockMovement::where('company_id', $company)->where('source_type', 'purchase')
                    ->where('source_id', $purchase->id)->where('source_line_id', $original->id)
                    ->where('warehouse_id', $transit->id)->where('product_id', $original->product_id)
                    ->where('movement_type', StockMovement::TYPE_PURCHASE)->lockForUpdate()->findOrFail($id);
                self::assertAvailable($original, $receipt, $grn, $quantity);
                if ($grn !== null) {
                    $lines[] = new StockTransferLineCommand(
                        productId: (int) $original->product_id,
                        quantity: Quantity::of($quantity),
                        unitId: (int) $product->base_unit_id,
                        lotId: $receipt->lot_id,
                    );
                }
            }
        }

        return $warehouse === null ? null : new self($warehouse, $lines);
    }

    private static function assertAvailable(PurchaseLine $line, StockMovement $receipt, ?GoodsReceiptNote $grn, BigDecimal $quantity): void
    {
        $company = (int) $line->company_id;
        $received = GoodsReceiptNoteLine::query()
            ->join('goods_receipt_notes as g', 'g.id', '=', 'goods_receipt_note_lines.goods_receipt_note_id')
            ->where('g.company_id', $company)->where('g.purchase_id', $line->purchase_id)
            ->where('g.status', GoodsReceiptNote::STATUS_POSTED)
            ->where('goods_receipt_note_lines.company_id', $company)
            ->where('goods_receipt_note_lines.purchase_line_id', $line->id)
            ->where('goods_receipt_note_lines.lot_id', $receipt->lot_id)
            ->when($grn, fn ($query) => $query->where('g.id', $grn->id))
            ->lockForUpdate()->get(['goods_receipt_note_lines.*']);

        // Direct returns and posted receipts both consume original transit. A physical
        // return consumes only its selected receipt, already counted in that deduction.
        $available = $grn === null ? BigDecimal::of((string) $receipt->quantity_delta_base) : BigDecimal::zero();
        foreach ($received as $item) {
            if ((int) $item->product_id !== (int) $line->product_id || ! BigDecimal::of($item->quantity_base)->isPositive()) {
                throw new InvalidArgumentException('Invalid receipt line.');
            }
            if ($grn !== null) {
                self::verifyTransfer($grn, $item, (int) $receipt->warehouse_id);
                $available = $available->plus($item->quantity_base);
            } else {
                $available = $available->minus($item->quantity_base);
            }
        }
        $prior = PurchaseReturnAllocation::query()
            ->join('purchase_returns as r', 'r.id', '=', 'purchase_return_allocations.purchase_return_id')
            ->where('r.company_id', $company)->where('r.purchase_id', $line->purchase_id)
            ->where('r.status', PurchaseReturn::STATUS_POSTED)
            ->where('r.origin_goods_receipt_note_id', $grn?->id)
            ->where('purchase_return_allocations.company_id', $company)
            ->where('purchase_return_allocations.original_stock_movement_id', $receipt->id)
            ->lockForUpdate()->get(['purchase_return_allocations.quantity_base']);
        foreach ($prior as $allocation) {
            $available = $available->minus((string) $allocation->quantity_base);
        }
        if ($quantity->isGreaterThan($available)) {
            throw new PurchaseReturnValidationException('purchasing.return_quantity_exceeds_remaining',
                $grn === null ? 'Return exceeds the remaining purchase quantity in transit.' : 'Return exceeds remaining physical receipt quantity.');
        }
    }

    private static function verifyTransfer(GoodsReceiptNote $grn, GoodsReceiptNoteLine $item, int $transit): void
    {
        $qty = BigDecimal::of($item->quantity_base);
        foreach ([
            [$item->transfer_out_movement_id, StockMovement::TYPE_TRANSFER_OUT, $transit, $qty->negated()],
            [$item->transfer_in_movement_id, StockMovement::TYPE_TRANSFER_IN, $grn->warehouse_id, $qty],
        ] as [$id, $type, $warehouse, $delta]) {
            $movement = StockMovement::where('company_id', $grn->company_id)
                ->where('inventory_operation_id', $grn->inventory_operation_id)
                ->where('source_type', 'goods_receipt')->where('source_id', $grn->id)->where('source_line_id', $item->id)
                ->where('movement_type', $type)->where('warehouse_id', $warehouse)
                ->where('product_id', $item->product_id)->where('lot_id', $item->lot_id)
                ->lockForUpdate()->find($id);
            if (! $movement || ! $movement->movement_date->isSameDay($grn->receipt_date)
                || ! $delta->isEqualTo((string) $movement->quantity_delta_base)) {
                throw new InvalidArgumentException('Invalid goods receipt movement provenance.');
            }
        }
    }
}
