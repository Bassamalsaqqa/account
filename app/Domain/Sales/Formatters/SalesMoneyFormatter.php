<?php

declare(strict_types=1);

namespace App\Domain\Sales\Formatters;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class SalesMoneyFormatter
{
    /** Human-facing amounts only. Stored values, calculations and exports retain their precision. */
    public static function displayMoney(string|int|BigDecimal|null $amount, ?string $currencyCode = null, int $scale = 2): string
    {
        return self::displayAmount($amount, exact: false);
    }

    /** Keep every significant digit for prices and amounts being approved or allocated. */
    public static function displayDecisionMoney(string|int|BigDecimal|null $amount): string
    {
        return self::displayAmount($amount, exact: true);
    }

    /** Issued invoice lines use the ordinary display. Quotes and settlements need exact figures. */
    public static function displayDocumentLine(string|int|BigDecimal|null $amount, string $type): string
    {
        return self::displayAmount($amount, exact: $type !== 'sales_invoice');
    }

    private static function displayAmount(string|int|BigDecimal|null $amount, bool $exact): string
    {
        if ($amount === null || $amount === '') {
            return '—';
        }
        if (! preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $amount)) {
            return (string) $amount;
        }

        if (! $exact) {
            $display = self::format($amount, scale: 2);
            if ($display !== '0.00' || self::isZero($amount)) {
                return $display;
            }
            // Rounding would hide a nonzero amount and possibly its sign.
        }

        $decimal = BigDecimal::of($amount)->strippedOfTrailingZeros();

        return self::format($decimal, scale: max(2, $decimal->getScale()));
    }

    public static function displayQuantity(string|int|BigDecimal|null $quantity): string
    {
        if ($quantity === null || $quantity === '') {
            return '—';
        }
        if (! preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $quantity)) {
            return (string) $quantity;
        }

        return self::formatQuantity($quantity);
    }

    /**
     * Format money for input fields: a minimum of two decimal places by default,
     * while preserving genuine existing fractional precision intact without silent rounding.
     */
    public static function formatMoneyInput(string|int|BigDecimal|null $amount, int $minimumScale = 2): string
    {
        if ($amount === null || trim((string) $amount) === '') {
            return '';
        }
        $str = trim((string) $amount);
        if (! preg_match('/^-?\d+(?:\.\d+)?$/D', $str)) {
            return $str;
        }
        $decimal = BigDecimal::of($str)->strippedOfTrailingZeros();

        return (string) $decimal->toScale(max(2, $decimal->getScale()));
    }

    /**
     * @var array<string, int>
     */
    private static array $minorUnitsMap = [
        'ILS' => 2,
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'JOD' => 3,
        'KWD' => 3,
        'BHD' => 3,
        'OMR' => 3,
    ];

    /**
     * Format a monetary amount to its exact string representation with currency-aware minor units.
     */
    public static function format(string|int|BigDecimal|null $amount, ?string $currencyCode = null, ?int $scale = null): string
    {
        if ($amount === null || $amount === '') {
            $amount = '0';
        }

        $minorUnits = $scale;
        if ($minorUnits === null && $currencyCode !== null) {
            $upperCode = strtoupper($currencyCode);
            if (isset(self::$minorUnitsMap[$upperCode])) {
                $minorUnits = self::$minorUnitsMap[$upperCode];
            } else {
                try {
                    $curr = Currency::find($upperCode);
                    $minorUnits = $curr ? (int) $curr->minor_units : 2;
                    self::$minorUnitsMap[$upperCode] = $minorUnits;
                } catch (\Throwable) {
                    $minorUnits = 2;
                }
            }
        }

        $minorUnits ??= 2;

        $decimal = BigDecimal::of((string) $amount)->toScale($minorUnits, RoundingMode::HALF_UP);
        $raw = (string) $decimal;

        $parts = explode('.', $raw);
        $intStr = $parts[0];
        $isNegative = str_starts_with($intStr, '-');
        $unsignedInt = $isNegative ? substr($intStr, 1) : $intStr;

        // Add thousands separator to integer portion purely via string operations
        $reversed = strrev($unsignedInt);
        $chunks = str_split($reversed, 3);
        $formattedInt = strrev(implode(',', $chunks));
        if ($isNegative && ! $decimal->isZero()) {
            $formattedInt = '-'.$formattedInt;
        }

        return isset($parts[1]) ? "{$formattedInt}.{$parts[1]}" : $formattedInt;
    }

    /**
     * Format a monetary amount with currency using the shared two-decimal display policy.
     */
    public static function formatCurrency(string|int|BigDecimal|null $amount, ?string $currencyCode = null): string
    {
        return self::displayMoney($amount === null || $amount === '' ? '0' : $amount, $currencyCode);
    }

    /**
     * Format a quantity without losing precision.
     */
    public static function formatQuantity(string|int|BigDecimal|null $quantity, int $maxScale = 6): string
    {
        if ($quantity === null || $quantity === '') {
            return '0';
        }

        $decimal = BigDecimal::of((string) $quantity);
        $str = (string) $decimal;

        if (str_contains($str, '.')) {
            $str = rtrim(rtrim($str, '0'), '.');
        }

        return $str === '' ? '0' : $str;
    }

    public static function isPositive(string|int|BigDecimal|null $amount): bool
    {
        if ($amount === null || $amount === '') {
            return false;
        }

        return BigDecimal::of((string) $amount)->isPositive();
    }

    public static function isNegative(string|int|BigDecimal|null $amount): bool
    {
        if ($amount === null || $amount === '') {
            return false;
        }

        return BigDecimal::of((string) $amount)->isNegative();
    }

    public static function isZero(string|int|BigDecimal|null $amount): bool
    {
        if ($amount === null || $amount === '') {
            return true;
        }

        return BigDecimal::of((string) $amount)->isZero();
    }
}
