<?php

declare(strict_types=1);

namespace App\Support\Mobile;

use App\Support\Mobile\Contract\Exceptions\CanonicalSerializationException;
use App\Support\Mobile\Contract\StrictJsonObject;
use App\Support\Mobile\Contract\StrictJsonParser;
use App\Support\Mobile\Receipt\NativeWriteContextResolver;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ProductCreationInput
{
    private const array FIELDS = [
        'name', 'name_ar', 'name_en', 'sku', 'barcode', 'base_unit_id',
        'price_ils', 'cost_ils', 'default_sale_price_base', 'default_purchase_cost_base',
    ];

    /** @return array<string, mixed> */
    public static function fieldsFromJson(string $json): array
    {
        try {
            $object = StrictJsonParser::parse($json);
        } catch (CanonicalSerializationException) {
            throw ValidationException::withMessages(['product' => 'Send each field once and use decimal strings for price and cost.']);
        }
        if (! $object instanceof StrictJsonObject || array_diff(array_keys($object->properties), self::FIELDS)) {
            throw ValidationException::withMessages(['product' => 'Send only product names, SKU, barcode, base unit, price and cost.']);
        }

        return $object->toNative();
    }

    /**
     * Hash only caller intent in a fixed order. Resolve defaults and generate a SKU
     * in the receipt executor so a retry never depends on mutable catalog state.
     *
     * @param  array<string, mixed>  $fields
     * @return array{name_ar: ?string, name_en: ?string, sku: ?string, barcode: ?string, base_unit_id: ?string, default_sale_price_base: ?string, default_purchase_cost_base?: ?string}
     */
    public static function validate(array $fields): array
    {
        $unit = null;
        if (array_key_exists('base_unit_id', $fields)) {
            $unit = $fields['base_unit_id'];
            if (! is_string($unit) || ! preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $unit)) {
                throw ValidationException::withMessages(['base_unit_id' => 'Select a valid unit from the current catalog.']);
            }
        }

        $name = self::text($fields, 'name', 255);
        $ar = self::text($fields, 'name_ar', 255) ?? $name;
        $en = self::text($fields, 'name_en', 255);
        if ($name !== null && $ar !== $name) {
            throw ValidationException::withMessages(['name' => 'Send one value for the Arabic product name.']);
        }
        if ($ar === null && $en === null) {
            throw ValidationException::withMessages(['name' => 'Enter a product name in Arabic or English.']);
        }

        $input = [
            'name_ar' => $ar,
            'name_en' => $en,
            'sku' => self::text($fields, 'sku', 128),
            'barcode' => self::text($fields, 'barcode', 128),
            'base_unit_id' => $unit,
            'default_sale_price_base' => self::amount($fields, 'price_ils', 'default_sale_price_base'),
        ];
        if (array_key_exists('cost_ils', $fields) || array_key_exists('default_purchase_cost_base', $fields)) {
            $input['default_purchase_cost_base'] = self::amount($fields, 'cost_ils', 'default_purchase_cost_base');
        }

        return $input;
    }

    /** @param array<string, mixed> $fields */
    private static function text(array $fields, string $key, int $limit): ?string
    {
        $value = $fields[$key] ?? '';
        if (! is_string($value) || preg_match('/\p{Cc}/u', $value)) {
            throw ValidationException::withMessages([$key => "Use plain text for {$key}."]);
        }
        $value = Str::trim($value);
        if (mb_strlen($value) > $limit) {
            throw ValidationException::withMessages([$key => "Use up to {$limit} characters for {$key}."]);
        }

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $fields */
    private static function amount(array $fields, string $key, string $legacy): ?string
    {
        $amount = self::decimal($fields[$key] ?? null, $key, 2);
        if (! array_key_exists($legacy, $fields)) {
            return $amount;
        }
        // Legacy base fields may carry six-place storage padding, never fractional cents.
        $base = self::decimal($fields[$legacy], $legacy, 6);
        if (array_key_exists($key, $fields) && $amount !== $base) {
            throw ValidationException::withMessages([$key => "Send one consistent value for {$key}."]);
        }

        return $base;
    }

    private static function decimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null) {
            return null;
        }
        try {
            if (! is_string($value) || strlen($value) > 21 || trim($value) !== $value || str_starts_with($value, '-')) {
                throw new InvalidArgumentException;
            }
            $exact = BigDecimal::of(NativeWriteContextResolver::validateDecimalString(
                $value, $field, $scale, strictlyPositive: false, allowZero: true
            ));
            if ($exact->isGreaterThan('99999999999999.99') || $exact->strippedOfTrailingZeros()->getScale() > 2) {
                throw new InvalidArgumentException;
            }
        } catch (InvalidArgumentException) {
            $label = str_contains($field, 'cost') ? 'purchase cost' : 'sale price';
            throw ValidationException::withMessages([$field => "Enter a non-negative {$label} with up to 14 whole digits and two decimal places."]);
        }

        return (string) $exact->toScale(6);
    }
}
