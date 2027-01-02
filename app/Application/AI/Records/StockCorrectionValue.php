<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Models\StockMovement;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/** Independent check of the movement engine's valuation, never a writer. */
final class StockCorrectionValue
{
    use ResolvesStock;

    /**
     * Read in posting order, including both legs of each earlier transfer.
     * The residual at full depletion cannot be inferred from rounded average cost.
     *
     * @return array<string,mixed>
     */
    public static function history(int $company, int $product, int $warehouse, ?int $lot, ?int $before = null): array
    {
        $rows = StockMovement::where('company_id', $company)->where('product_id', $product)->lockForUpdate();
        if ($before !== null) {
            $rows->where('id', '<', $before);
        }
        $last = (clone $rows)->latest('id')->first();
        $totals = $rows->toBase()->selectRaw('SUM(quantity_delta_base) AS qty, SUM(value_delta_base) AS amount,
            COUNT(CASE WHEN warehouse_id = ? THEN 1 END) AS warehouse_movements,
            SUM(CASE WHEN warehouse_id = ? THEN quantity_delta_base ELSE 0 END) AS warehouse_qty,
            SUM(CASE WHEN warehouse_id = ? AND lot_id = ? THEN quantity_delta_base ELSE 0 END) AS lot_qty',
            [$warehouse, $warehouse, $warehouse, $lot])->first() ?? throw new InvalidArgumentException;
        $quantity = self::decimal(BigDecimal::of($totals->qty ?? '0'));
        $average = self::decimal(BigDecimal::of($last?->getRawOriginal('average_cost_after') ?? '0'));
        $value = self::decimal(BigDecimal::of($totals->amount ?? '0'));
        $stock = self::decimal(BigDecimal::of($totals->warehouse_qty ?? '0'));
        $tracked = self::decimal(BigDecimal::of($totals->lot_qty ?? '0'));
        if (($last && $last->getRawOriginal('quantity_after_product_company') !== $quantity)
            || (BigDecimal::of($quantity)->isZero() && ($value !== '0.000000' || $average !== '0.000000'))
            || BigDecimal::of($stock)->isGreaterThan($quantity) || BigDecimal::of($tracked)->isGreaterThan($stock)) {
            throw new InvalidArgumentException;
        }

        return ['last' => $last?->id, 'first_in_warehouse' => (int) $totals->warehouse_movements === 0] + compact('quantity', 'average', 'value', 'stock', 'tracked');
    }

    /**
     * @param  array<string,mixed>  $history
     * @return array<string,string>
     */
    public static function expected(array $history, BigDecimal $delta, ?string $price): array
    {
        $remaining = self::balanceAfter($history['quantity'], $delta);
        $cost = BigDecimal::of($price ?? $history['average']);
        $value = BigDecimal::of($history['value']);
        $change = $delta->multipliedBy($cost)->toScale(6, RoundingMode::HALF_UP);
        if ($delta->isPositive()) {
            if ($price === null && $history['quantity'] === '0.000000') {
                throw new InvalidArgumentException;
            }
            $average = $value->plus($change)->dividedBy($remaining, 6, RoundingMode::HALF_UP);
        } else {
            $empty = $remaining === '0.000000';
            if ($empty || $change->abs()->isGreaterThan($value)) {
                $change = $value->negated();
            }
            $average = $empty ? BigDecimal::zero() : $cost;
        }

        return ['unit_cost_base' => self::decimal($cost), 'value_delta_base' => (string) $change,
            'quantity_after_product_company' => $remaining, 'average_cost_after' => self::decimal($average),
            'inventory_value_base' => self::decimal($value->plus($change))];
    }
}
