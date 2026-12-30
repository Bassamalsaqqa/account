<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Resolve current selections inside the record review transaction. */
trait ResolvesRecord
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
