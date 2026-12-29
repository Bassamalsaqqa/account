<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Outbox
{
    /** @param array<string,mixed> $payload */
    public static function enqueue(string $binding, string $kind, string $event, array $payload, string $expires): void
    {
        DB::table('assistant_message_outbox')->insertOrIgnore([
            'binding' => $binding, 'kind' => $kind, 'delivery' => MessagingChannel::digest('delivery', $binding, $kind, $event),
            'state' => 'pending', 'payload' => MessagingChannel::seal($payload),
            'operation' => $payload['card']['operation_ref'] ?? null, 'revision' => $payload['card']['revision'] ?? null,
            'created_at' => now(), 'expires_at' => $expires,
        ]);
    }

    public static function invalidate(string $binding, ?string $kind = null, ?string $operation = null): void
    {
        DB::table('assistant_message_outbox')->where('binding', $binding)->whereIn('state', ['pending', 'sent'])
            ->when($kind, fn ($q) => $q->where('kind', $kind))->when($operation, fn ($q) => $q->where('operation', $operation))
            ->whereNotNull('payload')->update(['state' => 'invalidated', 'payload' => null]);
    }

    /** Only the local server command response supplies a proposal or an action, never the inbound message.
     * @param array<string,mixed> $command
     * @param array<string,mixed> $card */
    public static function reply(Company $company, User $actor, object $inbox, array $command, array $card): void
    {
        $data = $command['data'];
        $expires = now()->addMinutes(10);
        $op = $card['operation_ref'] ?? null;
        $kind = $card['kind'] ?? null;
        if (($card['protocol_version'] ?? null) !== 1 || ! in_array($kind, ['review', 'choice', 'answer', 'status', 'receipt', 'exception'], true)
            || ($kind !== 'exception' && ($card['card_version'] ?? null) !== 1)
            || ($op !== null && ! Str::isUuid($op))
            || (isset($data['operation_ref']) && $kind !== 'exception' && $op !== $data['operation_ref'])
            || (isset($card['company_id']) && $card['company_id'] !== $company->public_id)) {
            throw new InvalidArgumentException;
        }
        $allowed = match ($command['action']) {
            'turn' => ['review', 'choice', 'answer'],
            'revise' => ['review', 'choice'],
            'confirm', 'status', 'cancel' => ['receipt', 'status'],
            default => [],
        };
        if ($kind !== 'exception' && ! in_array($kind, $allowed, true)) {
            throw new InvalidArgumentException;
        }
        if (in_array($kind, ['review', 'choice', 'answer'], true)) {
            $terms = $card['terms'] ?? $card;
            if (($terms['company']['id'] ?? null) !== $company->public_id || ($terms['actor']['id'] ?? null) !== $actor->public_id) {
                throw new InvalidArgumentException;
            }
        }
        if (in_array($kind, ['review', 'choice'], true)) {
            if (! $op || ! is_int($card['revision'] ?? null) || $card['revision'] < 1 || ! Str::isUuid($card['review_ref'] ?? '')
                || ! is_string($card['expires_at'] ?? null) || $card['expires_at'] === '') {
                throw new InvalidArgumentException;
            }
            $expires = $expires->min(CarbonImmutable::parse($card['expires_at']));
            if ($expires->isPast() || DB::table('assistant_message_outbox')->where('binding', $inbox->binding)
                ->where('operation', $op)->where('revision', '>=', $card['revision'])->exists()) {
                return;
            }
        }
        if ($op) {
            self::invalidate($inbox->binding, 'reply', $op);
        }
        $payload = ['card' => $card];
        if (in_array($command['action'], ['confirm', 'status'], true)) {
            $payload['lookup'] = self::lookup($data);
            $payload['expected'] = $command['expected'];
            if ($kind !== 'exception') {
                if (($card['company_id'] ?? null) !== $company->public_id) {
                    throw new InvalidArgumentException;
                }
                if ($kind === 'receipt') {
                    foreach ($command['expected'] as $field => $value) {
                        if (($card[$field] ?? null) !== $value) {
                            throw new InvalidArgumentException;
                        }
                    }
                }
                foreach (['operation_ref', 'request_key', 'client_event_id', 'payload_digest'] as $field) {
                    if (($card[$field] ?? null) !== $data[$field]) {
                        throw new InvalidArgumentException;
                    }
                }
                if ($command['action'] === 'status' && (isset($card['lookup_id']) || ($card['state'] ?? null) === 'known_absent')
                    && ($card['lookup_id'] ?? null) !== $data['lookup_id']) {
                    throw new InvalidArgumentException;
                }
            }
        }
        self::enqueue($inbox->binding, 'reply', $inbox->provider_id, $payload, $expires->toDateTimeString());
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public static function lookup(array $data): array
    {
        return array_intersect_key($data, array_flip(['protocol_version', 'operation_ref', 'request_key', 'client_event_id', 'payload_digest']))
            + ['lookup_id' => (string) Str::uuid()];
    }
}
