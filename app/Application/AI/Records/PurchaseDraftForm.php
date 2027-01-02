<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Sales\SaleCandidates;
use App\Services\Purchasing\PurchaseDocumentRules;
use InvalidArgumentException;

final class PurchaseDraftForm
{
    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public static function normalize(array $form, ?string $today = null): array
    {
        self::keys($form, ['vendor', 'vendor_invoice_number', 'warehouse', 'document_locale', 'due_date', 'lines']);
        if (! in_array($form['document_locale'], ['en', 'ar'], true)
            || ! is_array($form['lines']) || ! array_is_list($form['lines']) || ! $form['lines'] || count($form['lines']) > 12) {
            throw new InvalidArgumentException;
        }
        if ($form['due_date'] !== null) {
            if (! is_string($form['due_date']) || ($today !== null && $form['due_date'] < $today)) {
                throw new InvalidArgumentException;
            }
            app(PurchaseDocumentRules::class)->date($form['due_date']);
        }
        $form['vendor'] = self::text($form['vendor']);
        $reference = self::text($form['vendor_invoice_number'], 128);
        // The canonical builder would silently turn this reference into null.
        if ($reference !== $form['vendor_invoice_number'] || $reference === '0') {
            throw new InvalidArgumentException;
        }
        if ($form['warehouse'] !== null) {
            $form['warehouse'] = self::text($form['warehouse']);
        }
        foreach ($form['lines'] as $i => $line) {
            self::keys($line, ['product', 'unit_code', 'quantity', 'unit_cost', 'tax_code']);
            $line['product'] = self::text($line['product']);
            foreach (['unit_code', 'tax_code'] as $field) {
                if ($line[$field] !== null) {
                    $line[$field] = self::text($line[$field], 32);
                }
            }
            if (! is_string($line['quantity']) || ! preg_match('/[1-9]/', $line['quantity'])
                || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?\z/', $line['quantity'])
                || ! is_string($line['unit_cost']) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $line['unit_cost'])) {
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
