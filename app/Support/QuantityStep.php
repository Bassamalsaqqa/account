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

    /** The caller validates decimal syntax and its own integer limit. */
    public static function fitsUnitPrecision(string $decimal, ?Unit $unit): bool
    {
        return self::fractionDigits($decimal) <= self::scale($unit);
    }

    private static function fractionDigits(string $decimal): int
    {
        return strlen(rtrim(explode('.', $decimal, 2)[1] ?? '', '0'));
    }

    /** The 12-digit integer limit applies to taps, including older single-step controls. */
    public static function normalize(mixed $value, ?Unit $unit): ?string
    {
        // Never turn a grouping separator or malformed decimal into a valid tap.
        if (! is_string($value) || preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $value) !== 1
            || ! self::fitsUnitPrecision($value, $unit)) {
            return null;
        }

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** Presentation quantum; canonical writers independently recheck the unit.
     * @param  list<string>  $historicalQuantities
     */
    public static function forUnit(?Unit $unit, array $historicalQuantities = []): string
    {
        $scale = self::scale($unit);
        foreach ($historicalQuantities as $quantity) {
            $scale = max($scale, min(6, self::fractionDigits($quantity)));
        }

        return $scale > 0 ? '0.'.str_repeat('0', $scale - 1).'1' : '1';
    }
}
