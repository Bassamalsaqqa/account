<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class QuotationConversionMatch
{
    /** Recheck immutable quotation provenance across draft, posted, and cancelled states.
     *
     * @param  array<string,mixed>  $terms
     */
    public static function provenanceMatches(SalesInvoice $invoice, Quotation $quotation, array $terms): bool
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

            $quoteLines = $quotation->lines()->with(['product', 'productUnit.unit', 'taxRate'])->lockForUpdate()->get();
            if ($quoteLines->count() !== count($terms['lines'])) {
                return false;
            }

            foreach ($quoteLines as $index => $qLine) {
                /** @var QuotationLine $qLine */
                if (! self::quotationLineMatches($qLine, $index, $terms['lines'][$index])) {
                    return false;
                }
            }
        } catch (InvalidArgumentException|MathException) {
            return false;
        }

        return true;
    }

    /** Compare saved draft economics and quotation provenance without repricing from today's catalogue.
     *
     * @param  array<string,mixed>  $terms
     */
    public static function matches(SalesInvoice $invoice, Quotation $quotation, array $terms): bool
    {
        if (! self::provenanceMatches($invoice, $quotation, $terms)
            || ! is_array($terms['customer'] ?? null)
            || ! is_array($terms['warehouse'] ?? null)) {
            return false;
        }

        try {
            if ($invoice->status !== SalesInvoice::STATUS_DRAFT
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

            $quoteLines = $quotation->lines()->lockForUpdate()->get();
            $invoiceLines = $invoice->lines()->with(['product', 'productUnit.unit', 'taxRate'])->lockForUpdate()->get();
            if ($invoiceLines->count() !== count($terms['lines']) || $quoteLines->count() !== $invoiceLines->count()) {
                return false;
            }

            foreach ($invoiceLines as $index => $line) {
                /** @var SalesInvoiceLine $line */
                /** @var QuotationLine $qLine */
                $qLine = $quoteLines[$index];
                $expected = $terms['lines'][$index];
                $tax = $expected['tax'];
                $subtotal = BigDecimal::of($expected['quantity'])->multipliedBy($expected['unit_price'])->toScale(2, RoundingMode::HALF_UP);

                if ((int) $line->company_id !== (int) $invoice->company_id
                    || (int) $line->line_number !== $index + 1
                    || $line->product_id === null
                    || $line->product_unit_id === null
                    || (int) $line->product_id !== (int) $qLine->product_id
                    || (int) $line->product_unit_id !== (int) $qLine->product_unit_id
                    || $line->tax_rate_id !== $qLine->tax_rate_id
                    || ($qLine->tax_rate_snapshot === null
                        ? $line->tax_rate_snapshot !== null
                        : ($line->tax_rate_snapshot === null || ! QuotationConversion::exactDecimal($line->tax_rate_snapshot, 6)->isEqualTo($qLine->tax_rate_snapshot)))
                    || (bool) $line->tax_inclusive !== (bool) $qLine->tax_inclusive
                    || $line->item_description !== $qLine->item_description
                    || $line->unit_name_ar !== $qLine->unit_name_ar
                    || $line->unit_name_en !== $qLine->unit_name_en
                    || $line->product_sku !== $qLine->product_sku
                    || $line->product_name_ar !== $qLine->product_name_ar
                    || $line->product_name_en !== $qLine->product_name_en
                    || $line->stock_movement_id !== null
                    || $line->sales_tax_account_id !== null
                    || ! QuotationConversion::zeroDecimal($line->cogs_total_base)
                    || ! QuotationConversion::zeroDecimal($line->cogs_unit_base)
                    || ! self::lineIdentityMatches($line, $expected, $tax)
                    || ! self::lineQuantitiesMatch($line, $qLine, $expected)
                    || ! self::lineDiscountsAreZero($line)) {
                    return false;
                }

                foreach ([
                    'line_subtotal' => $subtotal,
                    'line_discount' => '0',
                    'line_tax' => $expected['tax_amount'],
                    'line_total' => $expected['total'],
                ] as $field => $amount) {
                    if (! QuotationConversion::exactDecimal($line->getAttribute($field), 6)->isEqualTo($amount)
                        || ! QuotationConversion::exactDecimal($line->getAttribute($field.'_base'), 6)->isEqualTo($amount)) {
                        return false;
                    }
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

    /** @param array<string,mixed> $expected */
    private static function quotationLineMatches(QuotationLine $line, int $index, array $expected): bool
    {
        $tax = $expected['tax'] ?? null;
        $subtotal = BigDecimal::of($expected['quantity'])->multipliedBy($expected['unit_price'])->toScale(2, RoundingMode::HALF_UP);

        if ((int) $line->line_number !== $index + 1
            || $line->product_id === null
            || $line->product_unit_id === null
            || ! self::lineIdentityMatches($line, $expected, $tax)
            || ! self::lineDiscountsAreZero($line)) {
            return false;
        }

        $ratio = QuotationConversion::exactDecimal($line->unit_conversion_ratio, 6);
        $qty = QuotationConversion::exactDecimal($line->quantity, 6);
        $qtyBase = QuotationConversion::exactDecimal($line->quantity_base, 6);
        if (! $ratio->isPositive()
            || ! $qty->isEqualTo($expected['quantity'])
            || ! QuotationConversion::exactDecimal($line->unit_price, 6)->isEqualTo($expected['unit_price'])
            || ! $qtyBase->isEqualTo($qty->multipliedBy($ratio)->toScale(6, RoundingMode::UNNECESSARY))) {
            return false;
        }

        return QuotationConversion::exactDecimal($line->line_subtotal, 6)->isEqualTo($subtotal)
            && QuotationConversion::zeroDecimal($line->line_discount)
            && QuotationConversion::exactDecimal($line->line_tax, 6)->isEqualTo($expected['tax_amount'])
            && QuotationConversion::exactDecimal($line->line_total, 6)->isEqualTo($expected['total'])
            && QuotationConversion::exactDecimal($line->line_total_base, 6)->isEqualTo($expected['total']);
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  array<string,mixed>|null  $tax
     */
    private static function lineIdentityMatches(QuotationLine|SalesInvoiceLine $line, array $expected, ?array $tax): bool
    {
        if ($line->product?->public_id !== ($expected['product']['id'] ?? null)
            || $line->productUnit?->product_id !== $line->product_id
            || $line->productUnit?->unit?->public_id !== ($expected['unit']['id'] ?? null)
            || $line->item_description !== ($expected['product']['label'] ?? null)
            || ($line->tax_rate_id === null) !== ($tax === null)
            || $line->taxRate?->code !== ($tax['code'] ?? null)) {
            return false;
        }

        if ($tax === null) {
            return $line->tax_rate_snapshot === null && ! (bool) $line->tax_inclusive;
        }

        return $line->tax_rate_snapshot !== null
            && QuotationConversion::exactDecimal($line->tax_rate_snapshot, 6)->isEqualTo($tax['rate'])
            && (bool) $line->tax_inclusive === (($tax['calculation'] ?? null) === 'inclusive');
    }

    /** @param array<string,mixed> $expected */
    private static function lineQuantitiesMatch(SalesInvoiceLine $line, QuotationLine $qLine, array $expected): bool
    {
        $ratio = QuotationConversion::exactDecimal($line->unit_conversion_ratio, 6);
        $qty = QuotationConversion::exactDecimal($line->quantity, 6);
        $qtyBase = QuotationConversion::exactDecimal($line->quantity_base, 6);

        return $ratio->isPositive()
            && $ratio->isEqualTo(QuotationConversion::exactDecimal($qLine->unit_conversion_ratio, 6))
            && $qty->isEqualTo($expected['quantity'])
            && $qty->isEqualTo(QuotationConversion::exactDecimal($qLine->quantity, 6))
            && QuotationConversion::exactDecimal($line->unit_price, 6)->isEqualTo($expected['unit_price'])
            && QuotationConversion::exactDecimal($line->unit_price, 6)->isEqualTo(QuotationConversion::exactDecimal($qLine->unit_price, 6))
            && $qtyBase->isEqualTo(QuotationConversion::exactDecimal($qLine->quantity_base, 6))
            && $qtyBase->isEqualTo($qty->multipliedBy($ratio)->toScale(6, RoundingMode::UNNECESSARY));
    }

    private static function lineDiscountsAreZero(QuotationLine|SalesInvoiceLine $line): bool
    {
        return $line->discount_type === null
            && QuotationConversion::zeroDecimal($line->discount_value)
            && QuotationConversion::zeroDecimal($line->getAttribute('manual_discount_amount') ?? '0')
            && QuotationConversion::zeroDecimal($line->getAttribute('allocated_document_discount') ?? '0');
    }
}
