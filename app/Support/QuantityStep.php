<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Unit;

final class QuantityStep
{
    public static function scale(?Unit $unit): int
    {
        return $unit?->allows_fraction ? min(6, max(0, (int) $unit->decimal_places)) : 0;
    }

    /** Apply the same precision on an attempted tap and when recovering its visible value. */
    public static function normalize(mixed $value, ?Unit $unit): ?string
    {
        $scale = self::scale($unit);
        if (! is_string($value) || strlen($value) > 32) {
            return null;
        }
        $value = trim($value);
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        $pattern = $scale > 0 ? '/^\d{1,12}(?:\.\d{1,'.$scale.'})?$/D' : '/^\d{1,12}$/D';

        return preg_match($pattern, $value) === 1 ? $value : null;
    }

    /** Presentation quantum; canonical writers independently recheck the unit.
     * @param  list<string>  $historicalQuantities
     */
    public static function forUnit(?Unit $unit, array $historicalQuantities = []): string
    {
        $scale = self::scale($unit);
        foreach ($historicalQuantities as $quantity) {
            $fraction = explode('.', $quantity)[1] ?? '';
            $scale = max($scale, min(6, strlen(rtrim($fraction, '0'))));
        }

        return $scale > 0 ? '0.'.str_repeat('0', $scale - 1).'1' : '1';
    }
}
