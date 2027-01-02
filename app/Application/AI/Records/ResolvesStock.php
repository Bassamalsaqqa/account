<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

trait ResolvesStock
{
    use ResolvesRecord;

    private static function balanceAfter(?string $current, BigDecimal $delta): string
    {
        $before = BigDecimal::of($current ?? '0');
        if ($before->isNegative()) {
            throw new InvalidArgumentException;
        }

        return self::decimal($before->plus($delta));
    }

    private static function decimal(BigDecimal $number): string
    {
        if ($number->isNegative() || $number->isGreaterThan('99999999999999.999999')) {
            throw new InvalidArgumentException;
        }

        return (string) $number->toScale(6);
    }
}
