<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class QuotationConversionMatch
{
    /** Recheck immutable quotation provenance across draft, posted, and cancelled states.
     *
     * @param  array<string,mixed>  $terms
     * @param  list<array<string,mixed>>  $evidence
     */
    public static function matches(SalesInvoice $invoice, Quotation $quotation, array $terms, array $evidence): bool
    {
        if (! is_array($terms['form'] ?? null)
            || ! is_array($terms['source'] ?? null)
            || ! is_array($terms['lines'] ?? null)) {
            return false;
        }

        try {
            if ((int) $quotation->company_id !== (int) $invoice->company_id
                || (int) $invoice->quotation_id !== (int) $quotation->id
                || (int) $quotation->customer_id !== (int) $invoice->customer_id
                || $quotation->public_id !== ($terms['source']['id'] ?? null)
                || $quotation->quotation_number !== ($terms['form']['quotation_number'] ?? null)
                || $quotation->status !== Quotation::STATUS_CONVERTED
                || (int) $quotation->converted_to_invoice_id !== (int) $invoice->id
                || $quotation->converted_at === null
                || $quotation->getRawOriginal('issue_date') !== ($terms['source']['issue_date'] ?? null)
                || $quotation->getRawOriginal('expiry_date') !== ($terms['source']['expiry_date'] ?? null)
                || $quotation->document_locale !== ($terms['document_locale'] ?? null)
                || $quotation->currency_code !== ($terms['currency'] ?? null)
                || $quotation->currency_minor_units !== 2
                || ! QuotationConversion::isOne($quotation->exchange_rate, 10)
                || $quotation->pricing_tier !== 'regular'
                || (bool) $quotation->include_product_images
                || $quotation->notes !== null
                || $quotation->terms !== null
                || ! QuotationConversion::hasNoHeaderDiscount($quotation)) {
                return false;
            }

            if (! self::headerTotalsMatch($quotation, $terms)) {
                return false;
            }

            $quoteLines = $quotation->lines()->with(['product', 'productUnit.unit'])->lockForUpdate()->get();
            if ($quoteLines->isEmpty() || $quoteLines->count() !== count($terms['lines']) || $quoteLines->count() !== count($evidence)) {
                return false;
            }

            foreach ($quoteLines as $index => $qLine) {
                /** @var QuotationLine $qLine */
                if ((int) $qLine->company_id !== (int) $quotation->company_id
                    || ! is_array($evidence[$index] ?? null)
                    || ! self::lineMatches($qLine, $index, $terms['lines'][$index], $evidence[$index])) {
                    return false;
                }
            }

            // Posting may refresh invoice snapshots. Only drafts must still match the full review.
            if ($invoice->status !== SalesInvoice::STATUS_DRAFT) {
                return true;
            }

            if (! is_array($terms['customer'] ?? null)
                || ! is_array($terms['warehouse'] ?? null)
                || $invoice->invoice_number !== null
                || $invoice->posting_batch_id !== null
                || $invoice->getRawOriginal('issue_date') !== ($terms['issue_date'] ?? null)
                || $invoice->getRawOriginal('due_date') !== ($terms['due_date'] ?? null)
                || $invoice->document_locale !== ($terms['document_locale'] ?? null)
                || $invoice->currency_code !== ($terms['currency'] ?? null)
                || $invoice->currency_minor_units !== 2
                || ! QuotationConversion::isOne($invoice->exchange_rate, 10)
                || $invoice->notes !== null
                || $invoice->terms !== null
                || ! QuotationConversion::hasNoHeaderDiscount($invoice)
                || ! QuotationConversion::zeroDecimal($invoice->cogs_total_base)
                || $invoice->customer()->value('public_id') !== ($terms['customer']['id'] ?? null)
                || $invoice->warehouse_id === null
                || $invoice->warehouse()->value('public_id') !== ($terms['warehouse']['id'] ?? null)
                || $invoice->customer_snapshot !== $quotation->customer_snapshot
                || $invoice->company_snapshot !== $quotation->company_snapshot) {
                return false;
            }

            if (! self::headerTotalsMatch($invoice, $terms)) {
                return false;
            }

            $invoiceLines = $invoice->lines()->with(['product', 'productUnit.unit'])->lockForUpdate()->get();
            if ($invoiceLines->count() !== count($terms['lines'])) {
                return false;
            }

            foreach ($invoiceLines as $index => $line) {
                /** @var SalesInvoiceLine $line */
                if ((int) $line->company_id !== (int) $invoice->company_id
                    || ! self::lineMatches($line, $index, $terms['lines'][$index], $evidence[$index])
                    || $line->stock_movement_id !== null
                    || $line->sales_tax_account_id !== null
                    || ! QuotationConversion::zeroDecimal($line->cogs_total_base)
                    || ! QuotationConversion::zeroDecimal($line->cogs_unit_base)) {
                    return false;
                }
            }
        } catch (InvalidArgumentException|MathException) {
            return false;
        }

        return true;
    }

    /** @param array<string,mixed> $terms */
    private static function headerTotalsMatch(Quotation|SalesInvoice $document, array $terms): bool
    {
        foreach ([
            'subtotal' => $terms['subtotal'] ?? null,
            'discount_total' => '0',
            'tax_total' => $terms['tax_amount'] ?? null,
            'grand_total' => $terms['total'] ?? null,
        ] as $field => $amount) {
            if ($amount === null) {
                return false;
            }
            foreach (['base', 'currency'] as $suffix) {
                if (! QuotationConversion::exactDecimal($document->getAttribute($field.'_'.$suffix), 6)->isEqualTo($amount)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  array<string,mixed>  $evidence
     */
    private static function lineMatches(QuotationLine|SalesInvoiceLine $line, int $index, array $expected, array $evidence): bool
    {
        foreach (['product_id', 'product_unit_id', 'tax_rate_id', 'unit_name_ar', 'unit_name_en',
            'product_sku', 'product_name_ar', 'product_name_en'] as $field) {
            if (! array_key_exists($field, $evidence) || $line->getAttribute($field) !== $evidence[$field]) {
                return false;
            }
        }

        $tax = $expected['tax'] ?? null;
        if ((int) $line->line_number !== $index + 1
            || $line->product_id === null
            || $line->product_unit_id === null
            || $line->product?->public_id !== ($expected['product']['id'] ?? null)
            || $line->productUnit?->product_id !== $line->product_id
            || $line->productUnit?->unit?->public_id !== ($expected['unit']['id'] ?? null)
            || $line->item_description !== ($expected['product']['label'] ?? null)
            || ($line->tax_rate_id === null) !== ($tax === null)
            || ($evidence['tax_inclusive'] ?? null) !== (bool) $line->tax_inclusive
            || ! array_key_exists('tax_rate_snapshot', $evidence)
            || $evidence['tax_rate_snapshot'] !== ($tax['rate'] ?? null)
            || (bool) $line->tax_inclusive !== (($tax['calculation'] ?? null) === 'inclusive')
            || ($tax === null
                ? $line->tax_rate_snapshot !== null
                : ! QuotationConversion::exactDecimal($line->tax_rate_snapshot, 6)->isEqualTo($tax['rate']))
            || ! self::lineDiscountsAreZero($line)) {
            return false;
        }

        $ratio = QuotationConversion::exactDecimal($line->unit_conversion_ratio, 6);
        $qty = QuotationConversion::exactDecimal($line->quantity, 6);
        $qtyBase = QuotationConversion::exactDecimal($line->quantity_base, 6);
        if (! $ratio->isPositive()
            || ! $ratio->isEqualTo(QuotationConversion::exactDecimal($evidence['ratio'] ?? null, 6))
            || ! $qtyBase->isEqualTo(QuotationConversion::exactDecimal($evidence['quantity_base'] ?? null, 6))
            || ! $qty->isEqualTo($expected['quantity'])
            || ! QuotationConversion::exactDecimal($line->unit_price, 6)->isEqualTo($expected['unit_price'])
            || ! $qtyBase->isEqualTo($qty->multipliedBy($ratio)->toScale(6, RoundingMode::UNNECESSARY))) {
            return false;
        }

        foreach ([
            'line_subtotal' => $qty->multipliedBy($expected['unit_price'])->toScale(2, RoundingMode::HALF_UP),
            'line_discount' => '0',
            'line_tax' => $expected['tax_amount'],
            'line_total' => $expected['total'],
        ] as $field => $amount) {
            if (! QuotationConversion::exactDecimal($line->getAttribute($field), 6)->isEqualTo($amount)
                || (($line instanceof SalesInvoiceLine || $field === 'line_total')
                    && ! QuotationConversion::exactDecimal($line->getAttribute($field.'_base'), 6)->isEqualTo($amount))) {
                return false;
            }
        }

        return true;
    }

    private static function lineDiscountsAreZero(QuotationLine|SalesInvoiceLine $line): bool
    {
        return $line->discount_type === null
            && QuotationConversion::zeroDecimal($line->discount_value)
            && QuotationConversion::zeroDecimal($line->getAttribute('manual_discount_amount') ?? '0')
            && QuotationConversion::zeroDecimal($line->getAttribute('allocated_document_discount') ?? '0');
    }
}
