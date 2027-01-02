<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use RuntimeException;

final class MediaUnavailable extends RuntimeException
{
    public static function check(bool $valid): void
    {
        if (! $valid) {
            throw new self;
        }
    }
}
