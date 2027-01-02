<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Application\AI\Sales\SaleCandidates;
use App\Models\CommandReceipt;
use App\Models\MobileEventReceipt;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** Call under the company and identity locks. Only the current review is kept. */
final class AssistantOperations
{
    public const CARD = ['protocol_version' => 1, 'card_version' => 1];

    public function load(AssistantIdentity $who, string $ref): stdClass
    {
        $row = DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $ref)
            ->where('action_family', 'sale.cash.partial')->where('channel', $who->channel)->where('workspace', $who->workspace())->lockForUpdate()->first();
        if (! $row) {
            throw AssistantFault::denied();
        }

        return $row;
    }

    /** @return array<string,mixed> */
    public function unpack(stdClass $row): array
    {
        if (! $row->sealed_review) {
            throw AssistantFault::stale();
        }
        $data = json_decode(Crypt::decryptString($row->sealed_review), true, flags: JSON_THROW_ON_ERROR);
        $card = $data['card'];
        if ($card['operation_ref'] !== $row->operation_ref || $card['revision'] !== $row->revision ||
            $card['review_ref'] !== $row->review_ref || $card['state'] !== $row->state ||
            (isset($card['terms']) && ($card['terms'] !== $data['quote']['terms'] ||
                Json::computeDigest($card['terms']) !== $row->review_digest))) {
            throw AssistantFault::unavailable();
        }

        return $data;
    }

    /** Keep only confirmation proofs for the last eight superseded reviews.
     * @param array<string,mixed> $saved
     * @return list<array<string,mixed>> */
    public static function retire(array $saved): array
    {
        $proofs = $saved['retired'] ?? [];
        if (isset($saved['card']['action_ref'])) {
            $proofs[] = Arr::only($saved['card'], ['review_ref', 'revision', 'review_digest', 'action_ref']);
        }

        return array_values(array_slice($proofs, -8));
    }

    /** @param array<string,mixed> $input */
    public function checkParent(stdClass $row, array $input, bool $expiredAllowed = false): void
    {
        if ($input['review_ref'] !== $row->review_ref || $input['revision'] !== $row->revision
            || (! $expiredAllowed && $row->expires_at <= now('UTC')->toDateTimeString())) {
            throw AssistantFault::stale();
        }
    }

    /** @param array<string,mixed> $quote
     * @return array<string,mixed>
     */
    public function save(AssistantIdentity $who, array $quote, string $authority, ?stdClass $previous = null, ?string $mediaRef = null): array
    {
        $now = now('UTC');
        $expires = $now->copy()->addMinutes(5);
        $identity = ['operation_ref' => $previous->operation_ref ?? $mediaRef ?? (string) Str::uuid(),
            'review_ref' => (string) Str::uuid(), 'revision' => ($previous->revision ?? 0) + 1];
        $card = self::CARD + $identity + ['expires_at' => $expires->toIso8601ZuluString()];
        if (isset($quote['choice'])) {
            $card += ['kind' => 'choice', 'state' => 'needs_choice'] + $who->labels() + $quote['choice'];
        } else {
            $card += ['kind' => 'review', 'state' => 'awaiting_confirmation', 'terms' => $quote['terms'],
                'review_digest' => Json::computeDigest($quote['terms']), 'action_ref' => SaleCandidates::token(),
                'changes' => $quote['changes']];
        }
        $retired = $previous ? self::retire($this->unpack($previous)) : [];
        $values = $identity + ['channel' => $who->channel, 'workspace' => $who->workspace(), 'state' => $card['state'], 'authority' => $authority, 'binding' => $who->binding, 'expires_at' => $expires,
            'review_digest' => $card['review_digest'] ?? null, 'updated_at' => $now,
            'sealed_review' => Crypt::encryptString(json_encode(compact('card', 'quote', 'retired'), JSON_THROW_ON_ERROR))];
        if ($previous) {
            DB::table('assistant_operations')->where('operation_ref', $previous->operation_ref)->update($values);
        } else {
            DB::table('assistant_operations')->insert($values + $who->ids() + ['created_at' => $now]);
        }

        return $card;
    }

    /** Deduplicate before any effect. Failed transactions do not consume the key.
     * @param  array<string,mixed>  $input
     */
    public function claim(AssistantIdentity $who, string $action, array $input, bool $allowNew = true): ?stdClass
    {
        $key = $who->ids() + ['request_key' => $input['request_key']];
        $fingerprint = hash('sha256', $who->binding.'|'.$who->channel.'|'.$action.'|'.Json::serialize($input));
        $prior = DB::table('assistant_operation_requests')->where($key)->lockForUpdate()->first();
        if ($prior) {
            if (! hash_equals($prior->fingerprint, $fingerprint)) {
                throw AssistantFault::conflict();
            }

            return $prior;
        }
        if (! $allowNew) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
        DB::table('assistant_operation_requests')->insert($key + ['fingerprint' => $fingerprint, 'created_at' => now()]);

        return null;
    }

    /** @param array<string,mixed> $card */
    public function attach(AssistantIdentity $who, string $key, array $card): void
    {
        DB::table('assistant_operation_requests')->where($who->ids())->where('request_key', $key)
            ->update(Arr::only($card, ['operation_ref', 'revision']));
    }

    /** @param array<string,mixed> $input */
    public function otherEvidence(AssistantIdentity $who, array $input): bool
    {
        return DB::table('assistant_operations')->where('company_id', $who->company->id)
            ->where('client_event_id', $input['client_event_id'])->lockForUpdate()->first() !== null
            || MobileEventReceipt::withoutGlobalScopes()->where('company_id', $who->company->id)
                ->where('client_event_id', $input['client_event_id'])->lockForUpdate()->first() !== null
            || CommandReceipt::where('company_id', $who->company->id)->where('user_id', $who->actor->id)
                ->whereIn('idempotency_key', ['assistant-draft:'.$input['request_key'], 'assistant-sale:'.$input['request_key']])
                ->lockForUpdate()->first() !== null;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function status(AssistantIdentity $who, stdClass $row, array $input): array
    {
        if ($row->request_key !== null) {
            foreach (['request_key', 'payload_digest', 'client_event_id'] as $key) {
                if (! hash_equals($row->$key, $input[$key])) {
                    throw AssistantFault::conflict();
                }
            }
        }
        if ($row->state === 'committed') {
            return app(SaleReceipt::class)->recover($who, $row);
        }
        $identity = self::CARD + ['kind' => 'status', 'company_id' => $who->company->public_id]
            + Arr::only($input, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
        $state = in_array($row->state, ['rejected', 'cancelled'], true) ? $row->state : 'unknown';
        if (in_array($row->state, ['awaiting_confirmation', 'needs_choice'], true) && isset($input['lookup_id']) && $row->request_key === null
            && ! DB::table('assistant_operation_requests')->where($who->ids())->where('request_key', $input['request_key'])->lockForUpdate()->first()
            && ! $this->otherEvidence($who, $input)) {
            $saved = $this->unpack($row);
            $card = $saved['card'];
            $base = ['protocol_version' => 1] + Arr::only($identity, ['operation_ref', 'request_key', 'client_event_id']);
            foreach ($saved['retired'] ?? [] as $old) {
                if (hash_equals(Json::computeDigest($base + $old), $input['payload_digest'])) {
                    return $identity + ['state' => 'cancelled', 'checked_at' => now('UTC')->toIso8601ZuluString()];
                }
            }
            $check = $base + Arr::only($card, ['review_ref', 'review_digest', 'revision', 'action_ref']);
            if (isset($card['action_ref']) && hash_equals(Json::computeDigest($check), $input['payload_digest'])) {
                $state = 'known_absent';
                $identity += Arr::only($card, ['review_ref', 'revision', 'review_digest', 'expires_at']) + ['lookup_id' => $input['lookup_id']];
            }
        }

        return $identity + ['state' => $state, 'checked_at' => now('UTC')->toIso8601ZuluString()];
    }
}
