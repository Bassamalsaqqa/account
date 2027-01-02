<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JsonException;
use stdClass;

/** Verify the same locked receipt for original result lookup and for reopening an editable draft. */
final class RecordReceipt
{
    private const PROOF = ['operation_ref', 'review_ref', 'revision', 'request_key', 'client_event_id', 'payload_digest', 'review_digest'];

    /**
     * @param  array<string,mixed>  $input
     * @return array{card:array<string,mixed>,terms:array<string,mixed>,line_evidence?:array<mixed>,handoff?:array<string,array{string,string}>}
     */
    public static function verified(AssistantIdentity $who, stdClass $row, array $input = []): array
    {
        if (! DB::transactionLevel() || $row->company_id !== $who->company->id || $row->actor_id !== $who->actor->id
            || $row->workspace !== $who->workspace() || $row->channel !== $who->channel) {
            throw AssistantFault::denied();
        }
        if ($row->state !== 'committed' || ! is_string($row->sealed_receipt)) {
            throw AssistantFault::unavailable();
        }
        try {
            $saved = json_decode(Crypt::decryptString($row->sealed_receipt), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw AssistantFault::unavailable();
        }
        if (! is_array($saved) || ! is_array($saved['card'] ?? null) || ! is_array($saved['terms'] ?? null)
            || (array_key_exists('line_evidence', $saved) && ! is_array($saved['line_evidence']))) {
            throw AssistantFault::unavailable();
        }
        $card = $saved['card'];
        foreach (self::PROOF as $field) {
            if (isset($input[$field]) && $input[$field] !== $row->$field) {
                throw AssistantFault::conflict();
            }
            if ($row->$field === null || ($card[$field] ?? null) !== $row->$field) {
                throw AssistantFault::unavailable();
            }
        }

        $profile = RecordProfile::forAction($row->action_family);
        if (($card['protocol_version'] ?? null) !== 1 || RecordProfile::of($card) !== $profile
            || ($card['company_id'] ?? null) !== $who->company->public_id || ($card['action'] ?? null) !== $row->action_family
            || ($card['state'] ?? null) !== 'saved' || ($card['kind'] ?? null) !== 'record_result'
            || ! is_array($card['record'] ?? null)
            || ($profile->usesDraftSource() && (! $row->draft_source_ref || $row->draft_source_ref !== ($saved['terms']['source']['operation_ref'] ?? null)))
            || Json::computeDigest(['action' => $card['action'], 'terms' => $saved['terms']]) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }

        return $saved;
    }
}
