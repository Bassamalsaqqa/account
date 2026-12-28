<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory;

use App\Domain\Inventory\Exceptions\IdempotencyConflictException;
use App\Domain\Inventory\Exceptions\InsufficientStockException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Exceptions\LotAllocationException;
use Throwable;

/** Keep service diagnostics, document keys and valuation details off the client. */
final class StockFormFeedback
{
    /** @return array<string, string> */
    public static function fields(): array
    {
        return [
            'product_id' => __('inventory.product'),
            'warehouse_id' => __('inventory.warehouse'),
            'source_warehouse_id' => __('stock_workflow.from'),
            'destination_warehouse_id' => __('stock_workflow.to'),
            'type' => __('inventory.movement_type'),
            'quantity' => __('inventory.quantity'),
            'unit_id' => __('inventory.unit'),
            'unit_cost_base' => __('stock_workflow.base_cost'),
            'lot_number' => __('inventory.lot_number'),
            'lot_id' => __('inventory.lot_number'),
            'expiry_date' => __('inventory.expiry_date'),
            'movement_date' => __('inventory.movement_date'),
            'reason' => __('inventory.reason'),
            'disposalDate' => __('inventory.disposal_date'),
            'disposalReason' => __('inventory.disposal_reason'),
            'disposalQuantity' => __('inventory.disposal_quantity'),
            'warningDays' => __('inventory.warning_days'),
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'product_id.required' => __('inventory.select_product'),
            'warehouse_id.required' => __('inventory.select_warehouse'),
            'source_warehouse_id.required' => __('inventory.select_source_warehouse'),
            'destination_warehouse_id.required' => __('inventory.select_destination_warehouse'),
            'destination_warehouse_id.not_in' => __('stock_workflow.different_warehouse'),
            'quantity.regex' => __('stock_workflow.positive'),
            'quantity.gt' => __('stock_workflow.positive'),
            'disposalQuantity.regex' => __('stock_workflow.positive'),
            'disposalQuantity.gt' => __('stock_workflow.positive'),
            'unit_cost_base.regex' => __('stock_workflow.non_negative'),
        ];
    }

    /** @return array{?string, string} */
    public static function failure(Throwable $error): array
    {
        return match (true) {
            $error instanceof InsufficientStockException => ['quantity', __('stock_workflow.insufficient')],
            $error instanceof InvalidQuantityException => ['quantity', __('stock_workflow.quantity_precision')],
            $error instanceof InvalidUnitConversionException => ['unit_id', __('refinement.invalid_unit')],
            $error instanceof LotAllocationException => ['lot_id', __('inventory.lot_unavailable')],
            $error instanceof IdempotencyConflictException => [null, __('stock_workflow.conflict')],
            default => [null, __('stock_workflow.failure')],
        };
    }
}
