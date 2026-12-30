<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Resolve current selections inside the stock review transaction. */
trait ResolvesStock
{
    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return T
     */
    private static function exact(Builder $query, string $field, string $value): Model
    {
        $rows = $query->where($field, $value)->limit(2)->lockForUpdate()->get();
        $row = $rows->first();
        if (! $row || $rows->count() !== 1 || $row->getAttribute($field) !== $value) {
            throw new InvalidArgumentException;
        }

        return $row;
    }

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

    private static function requireId(mixed $id): void
    {
        if (! is_string($id) || ! preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $id)) {
            throw new InvalidArgumentException;
        }
    }

    private static function version(?Model $model): ?string
    {
        return $model ? hash('sha256', json_encode($model->getRawOriginal(), JSON_THROW_ON_ERROR)) : null;
    }
}
