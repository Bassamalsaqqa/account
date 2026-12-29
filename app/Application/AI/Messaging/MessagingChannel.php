<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;

/** One synthetic business number. Signatures and STOP are independent of spend and service state. */
final class MessagingChannel
{
    public static function configured(): bool
    {
        if (! app()->environment('testing', 'local')) {
            return false;
        }
        foreach (['business_id', 'phone_number_id', 'app_secret', 'verify_token'] as $key) {
            $value = config('assistant_messaging.'.$key);
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    public static function enabled(): bool
    {
        return self::configured() && config('assistant_messaging.enabled') === true
            && is_string(config('assistant_messaging.display_number')) && trim(config('assistant_messaging.display_number')) !== ''
            && is_string(config('assistant_messaging.support')) && trim(config('assistant_messaging.support')) !== '';
    }

    public static function digest(string ...$parts): string
    {
        return hash_hmac('sha256', json_encode([config('assistant_messaging.business_id'),
            config('assistant_messaging.phone_number_id'), ...$parts], JSON_THROW_ON_ERROR), config('app.key'));
    }

    /**
     * Replace a confirmation with its read-only lookup before executing it. Only
     * consume that lookup in the transaction that durably queues the reply.
     * Concurrent readers are harmless. Only one can change checking to done.
     *
     * @param  array<string,mixed>  $lookup
     */
    public static function claim(Builder $query, object $event, string $action, array $lookup): ?string
    {
        if ($event->state === 'checking') {
            return $action === 'status' ? 'checking' : null;
        }
        $claim = match ($action) {
            'confirm' => ['state' => 'checking', 'expires_at' => now()->addMinutes(10), 'payload' => self::seal(['action' => 'status'] + $lookup)],
            'status' => ['state' => 'checking'],
            default => ['state' => 'claimed', 'payload' => null],
        };

        return (clone $query)->where('state', 'pending')->where('expires_at', '>', now())->update($claim) === 1 ? $claim['state'] : null;
    }

    /** @param array<string,mixed> $payload */
    public static function seal(array $payload): string
    {
        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string,mixed> */
    public static function open(string $cipher): array
    {
        return json_decode(Crypt::decryptString($cipher), true, 32, JSON_THROW_ON_ERROR);
    }
}
