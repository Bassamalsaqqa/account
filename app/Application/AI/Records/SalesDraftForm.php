<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Sales\SaleCandidates;
use App\Services\Sales\SalesDocumentRules;
use InvalidArgumentException;

final class SalesDraftForm
{
    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(array $form, bool $sale, ?string $today = null): array
    {
        $date = $sale ? 'due_date' : 'expiry_date';
        self::keys($form, ['customer', 'document_locale', 'lines', $date, ...($sale ? ['warehouse'] : [])]);
        if (! in_array($form['document_locale'], ['en', 'ar'], true)
            || ! is_array($form['lines']) || ! array_is_list($form['lines']) || ! $form['lines'] || count($form['lines']) > 12) {
            throw new InvalidArgumentException;
        }
        if ($form[$date] !== null) {
            if (! is_string($form[$date]) || ($today !== null && $form[$date] < $today)) {
                throw new InvalidArgumentException;
            }
            (new SalesDocumentRules)->date($form[$date]);
        }
        $form['customer'] = self::text($form['customer']);
        if ($sale && $form['warehouse'] !== null) {
            $form['warehouse'] = self::text($form['warehouse']);
        }
        foreach ($form['lines'] as $i => $line) {
            self::keys($line, ['product', 'unit_code', 'quantity', 'unit_price', 'tax_code']);
            $line['product'] = self::text($line['product']);
            foreach (['unit_code', 'tax_code'] as $field) {
                if ($line[$field] !== null) {
                    $line[$field] = self::text($line[$field], 32);
                }
            }
            if (! is_string($line['quantity']) || ! preg_match('/[1-9]/', $line['quantity']) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?\z/', $line['quantity'])
                || ($line['unit_price'] !== null && (! is_string($line['unit_price']) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $line['unit_price'])))) {
                throw new InvalidArgumentException;
            }
            $form['lines'][$i] = $line;
        }

        return $form;
    }

    /** @param list<string> $keys */
    private static function keys(mixed $value, array $keys): void
    {
        if (! is_array($value) || count($keys) !== count($value) || array_diff($keys, array_keys($value))) {
            throw new InvalidArgumentException;
        }
    }

    private static function text(mixed $value, int $limit = 200): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException;
        }

        return (string) preg_replace('/\A\s+|\s+\z/u', '', SaleCandidates::label($value, $limit));
    }
}
