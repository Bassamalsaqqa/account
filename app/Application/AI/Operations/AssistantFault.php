<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use RuntimeException;

final class AssistantFault extends RuntimeException
{
    public function __construct(public readonly int $status = 400, public readonly string $reason = 'INVALID_REQUEST')
    {
        parent::__construct($reason);
    }

    public static function conflict(): self
    {
        return new self(409, 'CONFLICT');
    }

    public static function stale(): self
    {
        return new self(409, 'STALE_REVIEW');
    }

    public static function denied(): self
    {
        return new self(403, 'DENIED_WITHOUT_DATA');
    }

    public static function unavailable(): self
    {
        return new self(503, 'UNAVAILABLE');
    }
}
