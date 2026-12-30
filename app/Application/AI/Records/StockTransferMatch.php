<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Models\InventoryOperation;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryMovementService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class StockTransferMatch
{
    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(StockTransferCommand $command, array $terms, array $record): void
    {
        $operation = InventoryOperation::where('company_id', $command->companyId)
            ->where('idempotency_key', $command->idempotencyKey)->lockForUpdate()->first();
        if (! $operation || $operation->idempotency_key !== $command->idempotencyKey
            || $operation->operation_type !== InventoryOperation::TYPE_TRANSFER || $operation->line_count !== 1
            || $operation->created_by !== $command->createdBy
            || $operation->request_hash !== app(InventoryMovementService::class)->computeTransferRequestHash($command)) {
            throw AssistantFault::unavailable();
        }
        $pair = StockMovement::where('company_id', $command->companyId)->where('inventory_operation_id', $operation->id)
            ->orderBy('id')->limit(3)->lockForUpdate()->get();
        if ($pair->count() !== 2) {
            throw AssistantFault::unavailable();
        }
        [$out, $in] = $pair->all();
        $line = $command->lines[0];
        $quantity = $line->quantity->toBigDecimal()->multipliedBy($terms['conversion_to_base'])->toScale(6);
        $cost = BigDecimal::of($out->unit_cost_base);
        $value = $cost->multipliedBy($quantity)->toScale(6, RoundingMode::HALF_UP);
        if (! $quantity->isPositive() || (string) $quantity !== $terms['quantity_base'] || $cost->isNegative()
            || $out->quantity_after_product_company !== $in->quantity_after_product_company
            || BigDecimal::of($out->quantity_after_product_company)->isLessThan($quantity)
            || $out->public_id !== $record['id'] || $in->public_id !== $record['incoming_id']
            || $out->warehouse_id !== $command->sourceWarehouseId || $in->warehouse_id !== $command->destinationWarehouseId
            || $out->movement_type !== StockMovement::TYPE_TRANSFER_OUT || $in->movement_type !== StockMovement::TYPE_TRANSFER_IN
            || $out->idempotency_key !== $command->idempotencyKey.':out' || $in->idempotency_key !== $command->idempotencyKey.':in'
            || $out->quantity_delta_base !== (string) $quantity->negated() || $in->quantity_delta_base !== (string) $quantity
            || $out->value_delta_base !== (string) $value->negated() || $in->value_delta_base !== (string) $value) {
            throw AssistantFault::unavailable();
        }
        foreach ($pair as $row) {
            if ($row->created_by !== $command->createdBy || $row->getRawOriginal('movement_date') !== $command->movementDate
                || $row->source_type !== $command->sourceType || $row->source_id !== $command->sourceId
                || $row->source_line_id !== null || $row->reversal_of_id !== null || $row->reason !== $command->reason
                || $row->product_id !== $line->productId || $row->unit_id !== $line->unitId || $row->lot_id !== $line->lotId
                || $row->source_quantity !== $line->quantity->toScale() || $row->conversion_to_base !== $terms['conversion_to_base']
                || $row->unit_cost_base !== $out->unit_cost_base || $row->average_cost_after !== $out->unit_cost_base) {
                throw AssistantFault::unavailable();
            }
        }
    }
}
