<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnAllocation;
use Brick\Math\BigDecimal;

final class PurchaseReceiptTotals
{
    /** @var array<int, BigDecimal> */
    private array $received = [];

    /** @var array<int, BigDecimal> */
    private array $returned = [];

    /** @var array<int, array<int, BigDecimal>> */
    private array $consumedByLot = [];

    /** @var array<int, BigDecimal> */
    private array $receivedUnits = [];

    /** @var array<int, BigDecimal> */
    private array $returnedUnits = [];

    /** @param iterable<int> $lineIds */
    public function __construct(int $companyId, iterable $lineIds)
    {
        $ids = collect($lineIds)->all();
        $receipts = GoodsReceiptNoteLine::where('company_id', $companyId)
            ->whereIn('purchase_line_id', $ids)
            ->whereHas('goodsReceiptNote', fn ($q) => $q->where('company_id', $companyId)->where('status', GoodsReceiptNote::STATUS_POSTED))
            ->selectRaw('purchase_line_id, lot_id, SUM(quantity_base) AS total, SUM(quantity) AS units')
            ->groupBy('purchase_line_id', 'lot_id')->toBase()->get();

        foreach ($receipts as $row) {
            $this->receivedUnits[$row->purchase_line_id] = $this->receivedUnits($row->purchase_line_id)->plus($row->units);
            $this->received[$row->purchase_line_id] = $this->received($row->purchase_line_id)->plus($row->total);
            if ($row->lot_id !== null) {
                $this->consumedByLot[$row->purchase_line_id][$row->lot_id] = BigDecimal::of($row->total);
            }
        }

        // Physical returns already consumed transit entitlement at GRN posting.
        $returns = PurchaseReturnAllocation::query()
            ->join('purchase_return_lines as line', 'line.id', '=', 'purchase_return_allocations.purchase_return_line_id')
            ->where('purchase_return_allocations.company_id', $companyId)
            ->where('line.company_id', $companyId)
            ->whereIn('line.purchase_line_id', $ids)
            ->whereHas('purchaseReturn', fn ($q) => $q->where('company_id', $companyId)
                ->where('status', PurchaseReturn::STATUS_POSTED)->whereNull('origin_goods_receipt_note_id')
                ->where(fn ($w) => $w->whereNull('origin_warehouse_id')->orWhereColumn('origin_warehouse_id', 'warehouse_id')))
            ->selectRaw('line.purchase_line_id, inventory_lot_id, SUM(purchase_return_allocations.quantity_base) AS total, SUM(purchase_return_allocations.quantity) AS units')
            ->groupBy('line.purchase_line_id', 'inventory_lot_id')->toBase()->get();

        foreach ($returns as $row) {
            $id = $row->purchase_line_id;
            $this->returnedUnits[$id] = $this->returnedUnits($id)->plus($row->units);
            $this->returned[$id] = $this->returned($id)->plus($row->total);
            if ($row->inventory_lot_id !== null) {
                $this->consumedByLot[$id][$row->inventory_lot_id] = $this->consumed($id, $row->inventory_lot_id)->plus($row->total);
            }
        }
    }

    public function receivedUnits(int $lineId): BigDecimal
    {
        return $this->receivedUnits[$lineId] ?? BigDecimal::zero();
    }

    public function returnedUnits(int $lineId): BigDecimal
    {
        return $this->returnedUnits[$lineId] ?? BigDecimal::zero();
    }

    public function received(int $lineId): BigDecimal
    {
        return $this->received[$lineId] ?? BigDecimal::zero();
    }

    public function returned(int $lineId): BigDecimal
    {
        return $this->returned[$lineId] ?? BigDecimal::zero();
    }

    public function consumed(int $lineId, int $lotId): BigDecimal
    {
        return $this->consumedByLot[$lineId][$lotId] ?? BigDecimal::zero();
    }

    public function remaining(PurchaseLine $line): BigDecimal
    {
        $remaining = BigDecimal::of($line->quantity_base)->minus($this->received($line->id))->minus($this->returned($line->id));

        return $remaining->isNegative() ? BigDecimal::zero() : $remaining;
    }
}
