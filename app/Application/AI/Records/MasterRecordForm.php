<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Sales\SaleCandidates;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class MasterRecordForm
{
    private const PARTY = ['name_ar', 'name_en', 'code', 'phone', 'preferred_locale', 'currency'];

    private const PRODUCT = ['name_ar', 'name_en', 'sku', 'unit_code', 'barcode', 'sale_price', 'track_expiry'];

    /** @param array<string,mixed> $form
     * @return array<string,mixed> */
    public static function normalize(string $action, array $form): array
    {
        $product = $action === 'product.create';
        $fields = $product ? self::PRODUCT : self::PARTY;
        if (count($form) !== count($fields) || array_diff($fields, array_keys($form))) {
            throw new InvalidArgumentException;
        }
        $names = ['name_ar' => self::text($form['name_ar'], 200), 'name_en' => self::text($form['name_en'], 200)];
        if ($names['name_ar'] === null && $names['name_en'] === null) {
            throw new InvalidArgumentException;
        }
        if (! $product) {
            if ($form['currency'] !== 'ILS' || ! in_array($form['preferred_locale'], ['en', 'ar'], true)) {
                throw new InvalidArgumentException;
            }
            $code = self::text($form['code'], 64);

            return $names + [
                'code' => $action === 'vendor.create' && $code !== null ? strtoupper($code) : $code,
                'phone' => self::text($form['phone'], 64), 'preferred_locale' => $form['preferred_locale'], 'currency' => 'ILS',
            ];
        }
        $sku = self::text($form['sku'], 64);
        $code = self::text($form['unit_code'], 32);
        $barcode = self::text($form['barcode'], 64);
        $price = $form['sale_price'];
        // Mobile V1 cannot represent an active product with a blank SKU.
        if ($sku === null || $code === null || ! is_bool($form['track_expiry']) || ($price !== null
            && (! is_string($price) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $price)))) {
            throw new InvalidArgumentException;
        }

        return $names + ['sku' => $sku, 'unit_code' => $code, 'barcode' => $barcode, 'sale_price' => $price,
            'track_expiry' => $form['track_expiry']];
    }

    private static function text(mixed $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException;
        }
        $text = Str::trim(SaleCandidates::label($value, $limit));
        if ($text === '') {
            throw new InvalidArgumentException;
        }

        return $text;
    }
}
