<?php

declare(strict_types=1);

namespace App\Support\Mobile;

use App\Models\Customer;
use App\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use LogicException;

/** Same snapshot, cash evidence and business-day position on all mobile invoice reads. */
final class InvoiceRead
{
    /**
     * @param  array{paid: BigDecimal, returned: BigDecimal, outstanding: BigDecimal, has_cash: bool}|null  $position
     * @return array{paid: BigDecimal, returned: BigDecimal, grand_total: BigDecimal, remaining: BigDecimal, payment_status: string}
     */
    public static function amounts(SalesInvoice $invoice, ?array $position): array
    {
        if (! $invoice->isPosted()) {
            $grandTotal = BigDecimal::of((string) $invoice->grand_total_currency);

            return [
                'paid' => BigDecimal::zero(),
                'returned' => BigDecimal::zero(),
                'grand_total' => $grandTotal,
                'remaining' => $invoice->isVoid() ? BigDecimal::zero() : $grandTotal,
                'payment_status' => 'ON_CREDIT',
            ];
        }

        $summary = $position ?? throw new LogicException('A posted invoice requires its business-date position.');
        $paid = $summary['paid'];
        $returned = $summary['returned'];
        $grandTotal = BigDecimal::of((string) $invoice->grand_total_currency);
        $remaining = $summary['outstanding'];

        $isPaidInFull = $remaining->isZero() || $remaining->isNegative();
        $isPartiallyPaid = $paid->isPositive() && $remaining->isPositive();

        if ($isPaidInFull) {
            $paymentStatus = $summary['has_cash'] ? 'PAID_CASH' : 'PAID';
        } elseif ($isPartiallyPaid) {
            $paymentStatus = 'PARTIAL';
        } else {
            $paymentStatus = 'ON_CREDIT';
        }

        return [
            'paid' => $paid,
            'returned' => $returned,
            'grand_total' => $grandTotal,
            'remaining' => $remaining,
            'payment_status' => $paymentStatus,
        ];
    }

    public static function customerName(SalesInvoice $invoice, ?Customer $customer = null): ?string
    {
        if ($invoice->isPosted() || $invoice->isVoid()) {
            $cs = $invoice->customer_snapshot;
            if (is_array($cs)) {
                $isEn = ($invoice->document_locale ?? 'ar') === 'en';
                $name = $isEn
                    ? ($cs['name_en'] ?? $cs['name_ar'] ?? $cs['business_name_en'] ?? $cs['business_name_ar'] ?? $cs['business_name'] ?? null)
                    : ($cs['name_ar'] ?? $cs['name_en'] ?? $cs['business_name_ar'] ?? $cs['business_name_en'] ?? $cs['business_name'] ?? null);

                if ($name !== null && trim((string) $name) !== '') {
                    return trim((string) $name);
                }
            }

            return null;
        }

        if ($customer !== null) {
            return (string) $customer->displayName();
        }

        return (string) $invoice->customer->displayName();
    }
}
