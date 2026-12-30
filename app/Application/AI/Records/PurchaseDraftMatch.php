<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Models\Purchase;
use Brick\Math\BigDecimal;

final class PurchaseDraftMatch
{
    private const HEADER = ['vendor_id', 'vendor_invoice_number', 'warehouse_id', 'purchase_date', 'due_date',
        'currency_code', 'currency_minor_units', 'base_currency_code', 'document_locale', 'notes',
        'discount_type', 'discount_scope', 'discount_basis', 'discount_calculation_version', 'vendor_snapshot', 'company_snapshot'];

    private const HEADER_DECIMALS = ['exchange_rate', 'discount_value', 'subtotal_currency', 'discount_total_currency',
        'tax_total_currency', 'grand_total_currency', 'subtotal_base', 'discount_total_base', 'tax_total_base', 'grand_total_base'];

    private const LINE = ['line_number', 'product_id', 'product_unit_id', 'item_description', 'discount_type', 'tax_rate_id',
        'tax_inclusive', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'];

    private const LINE_DECIMALS = ['quantity', 'quantity_base', 'unit_cost', 'discount_value', 'manual_discount_amount',
        'allocated_document_discount', 'line_discount', 'tax_rate_snapshot', 'line_subtotal', 'line_tax', 'line_total',
        'line_subtotal_base', 'line_discount_base', 'line_tax_base', 'line_total_base', 'unit_conversion_ratio'];

    /**
     * Match retained selections across reordered lines and changes of product alias.
     *
     * @param  array<string,mixed>  $oldQuote
     * @param  array<string,mixed>  $newQuote
     */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        $before = $oldQuote['terms'];
        $after = $newQuote['terms'];
        $oldVersions = $oldQuote['private']['dependencies'];
        $newVersions = $newQuote['private']['dependencies'];
        if ($before['purchase_date'] !== $after['purchase_date'] || $oldVersions['company'] !== $newVersions['company']
            || ($before['form']['document_locale'] === $after['form']['document_locale'] && $oldVersions['language'] !== $newVersions['language'])) {
            throw AssistantFault::stale();
        }
        foreach (['vendor', 'warehouse'] as $field) {
            $same = $before[$field]['id'] === $after[$field]['id'];
            if ((! $same && $before['form'][$field] === $after['form'][$field]) || ($same && $oldVersions[$field] !== $newVersions[$field])) {
                throw AssistantFault::stale();
            }
        }
        foreach ($after['form']['lines'] as $i => $line) {
            $next = $after['lines'][$i];
            $new = $newQuote['private']['data']['lines'][$i];
            $selection = $newQuote['private']['selections'][$i];
            foreach ($before['form']['lines'] as $j => $old) {
                $prior = $before['lines'][$j];
                $original = $oldQuote['private']['data']['lines'][$j];
                $previous = $oldQuote['private']['selections'][$j];
                $sameProduct = $prior['product']['id'] === $next['product']['id'];
                $sameUnit = $prior['unit']['id'] === $next['unit']['id'];
                if (($old['product'] === $line['product'] && (! $sameProduct || $previous['barcode'] !== $selection['barcode']))
                    || ($old['unit_code'] === $line['unit_code'] && ($sameProduct || $line['unit_code'] !== null) && ! $sameUnit)
                    || ($sameProduct && ($previous['base'] !== $selection['base'] || $previous['product'] !== $selection['product']))
                    || ($sameUnit && $previous['unit'] !== $selection['unit'])
                    || ($sameProduct && $sameUnit && ($original['product_unit_id'] !== $new['product_unit_id']
                        || $previous['mapping'] !== $selection['mapping'] || $previous['ratio'] !== $selection['ratio']))
                    || ($old['tax_code'] !== null && $old['tax_code'] === $line['tax_code']
                        && ($original['tax_rate_id'] !== $new['tax_rate_id'] || $prior['tax'] !== $next['tax'] || $previous['tax'] !== $selection['tax']))) {
                    throw AssistantFault::stale();
                }
            }
        }
    }

    /**
     * Compare the same projection of the canonical builder and the persisted rows.
     * Decimal scale padding and JSON object key order are not changes of intent.
     *
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $header
     * @param  list<array<string,mixed>>  $lines
     * @return array{snapshot:string}
     */
    public static function evidence(array $terms, array $header, array $lines): array
    {
        $snapshot = [$terms, self::fields($header, self::HEADER, self::HEADER_DECIMALS)];
        foreach ($lines as $line) {
            $snapshot[] = self::fields($line, self::LINE, self::LINE_DECIMALS);
        }

        return ['snapshot' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))];
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  list<string>  $fields
     * @param  list<string>  $decimals
     * @return array<string,mixed>
     */
    private static function fields(array $row, array $fields, array $decimals): array
    {
        $values = [];
        foreach ($fields as $key) {
            $value = $row[$key];
            if (is_array($value)) {
                ksort($value);
            }
            $values[$key] = $value;
        }
        foreach ($decimals as $key) {
            $values[$key] = $row[$key] === null ? null : (string) BigDecimal::of($row[$key])->strippedOfTrailingZeros();
        }

        return $values;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<mixed>  $evidence
     */
    public static function status(Purchase $purchase, array $terms, array $evidence): string
    {
        if (! is_string($evidence['snapshot'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $evidence['snapshot'])) {
            return 'unverified';
        }
        if ($purchase->is_staged || $purchase->getRawOriginal('response_snapshot') !== null
            || array_filter($purchase->only(Purchase::RESERVED_FIELDS), static fn ($value) => $value !== null)
            || $purchase->landedCostAllocations()->lockForUpdate()->first() || $purchase->goodsReceiptNotes()->lockForUpdate()->first()
            || $purchase->paymentAllocations()->lockForUpdate()->first()) {
            return 'changed';
        }
        $header = $purchase->only([...self::HEADER, ...self::HEADER_DECIMALS]);
        $header['purchase_date'] = $purchase->getRawOriginal('purchase_date');
        $header['due_date'] = $purchase->getRawOriginal('due_date');
        $rows = $purchase->lines()->with(['lots' => fn ($query) => $query->lockForUpdate()])->lockForUpdate()->get();
        $lines = [];
        foreach ($rows as $line) {
            if ($line->lots->isNotEmpty() || $line->stock_movement_id !== null || $line->purchase_tax_account_id !== null
                || $line->inventory_unit_cost_base !== null || $line->landed_cost_allocated_base === null
                || ! BigDecimal::of($line->landed_cost_allocated_base)->isZero()) {
                return 'changed';
            }
            $lines[] = $line->only([...self::LINE, ...self::LINE_DECIMALS]);
        }

        if (self::evidence($terms, $header, $lines) !== $evidence) {
            return 'changed';
        }
        // The edit builder and revision must use these same locked lines and lots.
        $purchase->setRelation('lines', $rows);

        return 'draft';
    }
}
