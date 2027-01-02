<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class Outbox
{
    /** @param array<string,mixed> $payload */
    public static function enqueue(string $binding, string $kind, string $event, array $payload, string $expires): void
    {
        // A worker can finish preparing a review before erasure and queue its reply afterwards.
        $card = $payload['card'] ?? [];
        if ($kind === 'reply' && isset($card['operation_ref'], $card['revision'])
            && in_array($card['state'] ?? null, ['needs_choice', 'awaiting_confirmation', 'known_absent'], true)
            && DB::table('assistant_operations')->where('operation_ref', $card['operation_ref'])->lockForUpdate()->value('state') === 'cancelled') {
            return;
        }
        $recoverable = $kind === 'reply' && isset($payload['lookup']);
        if ($recoverable) {
            // Completing a lookup must never start a new recovery window.
            $inbox = DB::table('assistant_message_inbox')->where('provider_id', $event)->where('binding', $binding)
                ->where('state', 'done')->firstOrFail(['id', 'expires_at']);
            $payload['inbox_id'] = $inbox->id;
            $expires = min($expires, $inbox->expires_at);
        }
        $values = [
            'binding' => $binding, 'kind' => $kind, 'delivery' => MessagingChannel::digest('delivery', $binding, $kind, $event),
            'state' => 'pending', 'payload' => MessagingChannel::seal($payload),
            'operation' => $card['operation_ref'] ?? null, 'revision' => $card['revision'] ?? null,
            'expires_at' => $expires,
        ];
        if (DB::table('assistant_message_outbox')->insertOrIgnore($values + ['created_at' => now()]) !== 1 && $recoverable
            && DB::table('assistant_message_outbox')->where('delivery', $values['delivery'])->where('state', 'deferred')
                ->update($values) !== 1) {
            // An ignored insert is not proof that this lookup was durably queued.
            throw new RuntimeException;
        }
    }

    /** Recover only the sealed lookup. A reserved reply requires proof of zero cost before transport. */
    public static function defer(object $job, ?Company $reservedFor = null): void
    {
        $payload = MessagingChannel::open($job->payload);
        DB::transaction(function () use ($job, $payload, $reservedFor) {
            $inbox = DB::table('assistant_message_inbox')->where('id', $payload['inbox_id'])->where('binding', $job->binding)
                ->where('state', 'done')->where('expires_at', '>', now());
            $event = (clone $inbox)->lockForUpdate()->first();
            if ($reservedFor) {
                $last = DB::table('assistant_charge_attempts')->where('company_id', $reservedFor->id)
                    ->where('job', hash('sha256', $job->delivery))->orderByDesc('id')->lockForUpdate()->first();
                if (! $last || $last->kind !== 'reserve' || $last->state !== 'failed' || $last->charged !== 0) {
                    return;
                }
            }
            if (! $event || $job->delivery !== MessagingChannel::digest('delivery', $job->binding, 'reply', $event->provider_id)
                || DB::table('assistant_message_outbox')->where('id', $job->id)->where('delivery', $job->delivery)
                    ->where('state', $reservedFor ? 'sending' : 'pending')
                    ->when(! $reservedFor, fn ($q) => $q->where('payload', $job->payload))
                    ->update(['state' => 'deferred', 'payload' => null]) !== 1) {
                return;
            }
            $status = ['action' => 'status', 'data' => $payload['lookup']];
            if (isset($payload['expected'])) {
                $status['expected'] = $payload['expected'];
            }
            $inbox->update(['state' => 'checking', 'payload' => MessagingChannel::seal($status)]);
        }, 3);
    }

    public static function invalidate(string $binding, ?string $kind = null, ?string $operation = null): void
    {
        self::invalidateMatching(DB::table('assistant_message_outbox')->where('binding', $binding)
            ->when($kind, fn ($q) => $q->where('kind', $kind))->when($operation, fn ($q) => $q->where('operation', $operation)));
    }

    public static function discardReviews(Builder $editableOperations): void
    {
        // Operation IDs survive a handoff to another binding. Unresolved status replies have no revision.
        self::invalidateMatching(DB::table('assistant_message_outbox')->where('kind', 'reply')
            ->whereNotNull('revision')->whereIn('operation', $editableOperations));
    }

    private static function invalidateMatching(Builder $jobs): void
    {
        $jobs->where(fn ($q) => $q->where('state', 'sending')
            ->orWhere(fn ($q) => $q->whereIn('state', ['pending', 'sent'])->whereNotNull('payload')))
            ->update(['state' => 'invalidated', 'payload' => null]);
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
            $payload['lookup'] = $command['action'] === 'status' ? $data : $command['lookup'];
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
