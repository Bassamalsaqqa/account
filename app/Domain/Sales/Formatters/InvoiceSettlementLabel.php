<?php

declare(strict_types=1);

namespace App\Domain\Sales\Formatters;

use Brick\Math\BigDecimal;

final class InvoiceSettlementLabel
{
    /**
     * The accounting status describes the open balance. A return can close it without a receipt.
     *
     * @param  array{paid: BigDecimal, returned: BigDecimal, outstanding: BigDecimal, payment_status: string}  $summary
     */
    public static function key(array $summary): string
    {
        if (! $summary['returned']->isPositive() || $summary['outstanding']->isNegative()) {
            return $summary['payment_status'];
        }

        if ($summary['outstanding']->isPositive()) {
            return 'partially_returned';
        }

        return $summary['paid']->isZero() ? 'fully_returned' : 'settled_after_return';
    }
}
