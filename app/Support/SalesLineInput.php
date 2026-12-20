<?php

declare(strict_types=1);

namespace App\Support;

final class SalesLineInput
{
    /** A field in progress cannot contribute to a preview or be submitted. */
    public static function incomplete(mixed $value): bool
    {
        return $value === null || $value === ''
            || (is_string($value) && preg_match('/^\d{0,14}\.$/D', $value) === 1);
    }
}
