<?php

declare(strict_types=1);

namespace App\Services\Money;

use App\Services\Sales\SalesDocumentRules;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

enum PaymentAllocationPreview: string
{
    case Receipt = 'invoice_exchange_rate';
    case VendorPayment = 'purchase_exchange_rate';

    /**
     * @param  list<array<string, mixed>>  $allocations
     * @return array{allocations: list<array<string, mixed>>, allocated: string, unallocated: string}
     */
    public function calculate(string $amount, string $exchangeRate, array $allocations, string $currency): array
    {
        $rate = trim($exchangeRate) === '' ? null : BigDecimal::of($exchangeRate);
        $total = BigDecimal::zero();

        foreach ($allocations as $index => $row) {
            $applied = self::nonnegative((string) ($row['allocated_amount'] ?? ''));
            $paid = $applied;
            if ($applied->isPositive() && ($row['document_currency_code'] ?? $currency) !== $currency) {
                $paid = self::nonnegative((string) ($row['payment_currency_amount'] ?? ''));
            }
            $total = $total->plus($paid);
            $allocations[$index]['preview_fx'] = null;
            if ($rate !== null) {
                $originalRate = $this === self::Receipt ? $row[$this->value] : ($row[$this->value] ?? '1');
                $book = $applied->multipliedBy((string) $originalRate)->toScale(6, RoundingMode::HALF_UP);
                $allocations[$index]['preview_fx'] = (string) $paid->multipliedBy($rate)->toScale(6, RoundingMode::HALF_UP)->minus($book);
            }
        }

        $remaining = BigDecimal::of(trim($amount) === '' ? '0' : $amount)->minus($total);
        $scale = SalesDocumentRules::legacyCurrencyMinorUnits($currency);

        return [
            'allocations' => $allocations,
            'allocated' => self::exact($total, $scale),
            'unallocated' => self::exact($remaining, $scale),
        ];
    }

    /**
     * Posting rounds the cumulative amount in typed target order, then takes
     * the difference for each leg. The final advance follows all bills.
     *
     * @param  list<array<string, mixed>>  $allocations
     */
    public function canSettle(array $allocations, BigDecimal $remaining, BigDecimal $rate): bool
    {
        $field = $this === self::Receipt ? 'sales_invoice_id' : 'purchase_id';
        $used = $settled = BigDecimal::zero();
        try {
            $ordered = PaymentAllocationIntent::normalize($allocations, $field);
            foreach ($ordered as $row) {
                $used = $used->plus($row['payment_currency_amount'] ?? $row['allocated_amount']);
                $target = MoneyValues::base($used, $rate);
                if ($target->isEqualTo($settled)) {
                    return false;
                }
                $settled = $target;
            }

            if ($remaining->isZero()) {
                return true;
            }
            if ($this === self::VendorPayment) {
                // The payable advance also has its own currency posting line.
                MoneyValues::base($remaining, $rate);
            }

            return MoneyValues::base($used->plus($remaining), $rate)->isGreaterThan($settled);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function nonnegative(string $input): BigDecimal
    {
        return trim($input) === '' ? BigDecimal::zero() : BigDecimal::max('0', $input);
    }

    /** Pay remaining copies this value into the draft. Pad it without discarding any precision. */
    private static function exact(BigDecimal $amount, int $scale): string
    {
        $exact = $amount->strippedOfTrailingZeros();

        return (string) $exact->toScale(max($scale, $exact->getScale()));
    }
}
