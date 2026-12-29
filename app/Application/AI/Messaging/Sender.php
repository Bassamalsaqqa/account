<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use InvalidArgumentException;

/** A BSUID is scoped to the configured business. A phone is an optional alias, never a fallback for an invalid BSUID. */
final readonly class Sender
{
    public string $key;

    public ?string $phone;

    public string $mask;

    public string $destination;

    public function __construct(mixed $userId, mixed $phone)
    {
        if (($userId === null && $phone === null)
            || ($userId !== null && (! is_string($userId) || ! preg_match('/^[A-Za-z0-9._:-]{6,128}$/D', $userId)))
            || ($phone !== null && (! is_string($phone) || ! preg_match('/^[1-9][0-9]{6,14}$/D', $phone)))) {
            throw new InvalidArgumentException;
        }
        $this->phone = $phone ? MessagingChannel::digest('phone', $phone) : null;
        $this->key = $userId !== null ? MessagingChannel::digest('bsuid', $userId) : ($this->phone ?? throw new InvalidArgumentException);
        $this->mask = '•••• '.substr($phone ?? $userId, -4);
        $this->destination = MessagingChannel::seal($userId !== null ? ['user_id' => $userId] : ['wa_id' => $phone]);
    }
}
