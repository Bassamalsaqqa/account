<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class SalesDraftMatch
{
    /**
     * Identical text can represent different explicitly chosen products. Only
     * separate them when the revised line retains its original sealed identity.
     *
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $proposal
     */
    public static function sameSelector(array $before, array $proposal, int $old, int $next): bool
    {
        if ($before['form']['lines'][$old]['product'] !== $proposal['terms']['form']['lines'][$next]['product']) {
            return false;
        }
        $pin = $proposal['private']['handoff']['product'.$next] ?? null;

        // A removed or moved duplicate must not inherit another line's pin.
        return $pin === null || $pin[1] !== ($before['lines'][$next]['product']['id'] ?? null)
            || $pin[1] === $before['lines'][$old]['product']['id']
            || ($proposal['private']['handoff']['product'.$old][1] ?? null) !== $before['lines'][$old]['product']['id'];
    }

    /**
     * A retained product and unit must carry exactly the same base quantity per
     * unit, even if the merchant switched from a barcode to a SKU or reordered lines.
     *
     * @param  array<string,mixed>  $before
     * @param  list<array<string,mixed>>  $evidence
     * @param  array<string,mixed>  $proposal
     */
    public static function preserveConversions(array $before, array $evidence, array $proposal): void
    {
        foreach ($proposal['terms']['lines'] as $i => $next) {
            foreach ($before['lines'] as $j => $prior) {
                if ($prior['product']['id'] !== $next['product']['id'] || $prior['unit']['id'] !== $next['unit']['id']) {
                    continue;
                }
                if ($evidence[$j]['mapping'] !== $proposal['private']['data']['lines'][$i]['product_unit_id']
                    || ! BigDecimal::of($evidence[$j]['ratio'])->isEqualTo($proposal['private']['ratios'][$i])) {
                    throw AssistantFault::stale();
                }
            }
        }
    }

    /** Compare the saved economics, never reprice an existing draft from today's catalogue.
     *
     * @param  array<string,mixed>  $terms
     * @param  list<array<string,mixed>>  $evidence
     */
    public static function matches(Quotation|SalesInvoice $document, array $terms, array $evidence): bool
    {
        $form = $terms['form'];
        if ($document->getRawOriginal('issue_date') !== $terms['issue_date'] || $document->document_locale !== $form['document_locale']
            || $document->currency_code !== $terms['currency'] || $document->currency_minor_units !== 2
            || ! BigDecimal::of($document->exchange_rate)->isEqualTo(1)
            || $document->notes !== null || $document->terms !== null || $document->discount_type !== null
            || ! BigDecimal::of($document->discount_value)->isZero()
            || $document->customer()->value('public_id') !== $terms['customer']['id']) {
            return false;
        }
        if ($document instanceof Quotation) {
            if ($document->getRawOriginal('expiry_date') !== $form['expiry_date'] || $document->include_product_images
                || $document->pricing_tier !== 'regular' || $document->converted_to_invoice_id !== null) {
                return false;
            }
        } elseif ($document->getRawOriginal('due_date') !== $form['due_date'] || $document->invoice_number !== null
            || $document->quotation_id !== null || $document->posting_batch_id !== null
            || ($document->warehouse_id === null) !== ($terms['warehouse'] === null)
            || $document->warehouse()->value('public_id') !== ($terms['warehouse']['id'] ?? null)) {
            return false;
        }
        foreach (['subtotal' => $terms['subtotal'], 'discount_total' => '0', 'tax_total' => $terms['tax_amount'], 'grand_total' => $terms['total']] as $field => $amount) {
            foreach (['base', 'currency'] as $suffix) {
                if (! BigDecimal::of($document->getAttribute($field.'_'.$suffix))->isEqualTo($amount)) {
                    return false;
                }
            }
        }
        $lines = $document->lines()->with(['product', 'productUnit.unit', 'taxRate'])->lockForUpdate()->get();
        if ($lines->count() !== count($terms['lines'])) {
            return false;
        }
        foreach ($lines as $i => $line) {
            $expected = $terms['lines'][$i];
            $proof = $evidence[$i];
            if ((int) $line->product_unit_id !== $proof['mapping'] || $line->tax_rate_id !== $proof['tax']
                || ! BigDecimal::of($line->unit_conversion_ratio)->isEqualTo($proof['ratio'])
                || ! BigDecimal::of($line->quantity_base)->isEqualTo(BigDecimal::of($expected['quantity'])->multipliedBy($proof['ratio']))) {
                return false;
            }
            $tax = $expected['tax'];
            $subtotal = BigDecimal::of($expected['quantity'])->multipliedBy($expected['unit_price'])->toScale(2, RoundingMode::HALF_UP);
            if ((int) $line->line_number !== $i + 1 || $line->product?->public_id !== $expected['product']['id']
                || $line->productUnit?->product_id !== $line->product_id || $line->productUnit?->unit?->public_id !== $expected['unit']['id']
                || $line->item_description !== $expected['product']['label']
                || ! BigDecimal::of($line->quantity)->isEqualTo($expected['quantity'])
                || ! BigDecimal::of($line->unit_price)->isEqualTo($expected['unit_price'])
                || $line->discount_type !== null || ! BigDecimal::of($line->discount_value)->isZero()
                || ($line->tax_rate_id === null) !== ($tax === null) || $line->taxRate?->code !== ($tax['code'] ?? null)
                || $line->tax_rate_snapshot !== ($tax['rate'] ?? null) || $line->tax_inclusive !== (($tax['calculation'] ?? null) === 'inclusive')
                || ! BigDecimal::of($line->line_total_base)->isEqualTo($expected['total'])) {
                return false;
            }
            foreach (['line_subtotal' => $subtotal, 'line_discount' => '0', 'line_tax' => $expected['tax_amount'], 'line_total' => $expected['total']] as $field => $amount) {
                if (! BigDecimal::of($line->getAttribute($field))->isEqualTo($amount)
                    || ($document instanceof SalesInvoice && ! BigDecimal::of($line->getAttribute($field.'_base'))->isEqualTo($amount))) {
                    return false;
                }
            }
        }

        return true;
    }
}
