<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StockTransferForm
{
    private const LIMITS = ['product' => 100, 'source' => 100, 'destination' => 100, 'unit_code' => 32,
        'quantity' => 21, 'lot_number' => 100, 'reason' => 200];

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(array $form): array
    {
        if (count($form) !== count(self::LIMITS) || ! array_key_exists('lot_number', $form)) {
            throw new InvalidArgumentException;
        }
        $normalized = [];
        foreach (self::LIMITS as $field => $limit) {
            $value = $form[$field] ?? null;
            $normalized[$field] = match ($field) {
                'quantity' => self::quantity($value),
                'lot_number' => $value === null ? null : self::text($value, $limit),
                default => self::text($value, $limit),
            };
        }
        if (mb_convert_case($normalized['source'], MB_CASE_FOLD, 'UTF-8') === mb_convert_case($normalized['destination'], MB_CASE_FOLD, 'UTF-8')
            || strcasecmp($normalized['source'], 'WH-TRANSIT') === 0 || strcasecmp($normalized['destination'], 'WH-TRANSIT') === 0) {
            throw new InvalidArgumentException;
        }

        return $normalized;
    }

    public static function text(mixed $value, int $limit): string
    {
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $limit || Str::trim($value) !== $value
            || preg_match('/[\p{Cc}\x{061c}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $value)) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    public static function quantity(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:[.][0-9]{1,6})?\z/', $value)
            || ! BigDecimal::of($value)->isPositive()) {
            throw new InvalidArgumentException;
        }

        return $value;
    }
}
