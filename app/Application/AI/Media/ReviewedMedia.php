<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use stdClass;

final readonly class ReviewedMedia
{
    public function __construct(private AssistantMedia $media, private AssistantProvider $provider) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function review(AssistantIdentity $who, #[\SensitiveParameter] array $input): array
    {
        MediaUnavailable::check(DB::transactionLevel() === 0 && is_string($input['operation_ref'] ?? null)
            && is_string($input['media_ref'] ?? null) && is_string($input['request_key'] ?? null));
        $operation = $input['operation_ref'];
        $fingerprint = hash('sha256', $input['request_key'].'|'.$input['media_ref']);
        $admission = DB::transaction(function () use ($who, $operation, $fingerprint) {
            [$row, $authority] = $this->lock($who, $operation);
            if ($row->sealed_review === null) {
                return $authority;
            }
            $saved = $this->open($row, $authority);
            if (! hash_equals($saved['fingerprint'], $fingerprint)) {
                throw AssistantFault::conflict();
            }

            return $saved['card'];
        });
        if (is_array($admission)) {
            return $admission;
        }

        // Consume commits the one-use reference before dispatch, including on an ambiguous failure.
        $evidence = $this->media->consume($who->company, $who->actor, $who->channel, $who->binding, [
            'kind' => 'media', 'operation_ref' => $operation, 'media_ref' => $input['media_ref'],
        ], editableAudio: true, admission: $admission);

        return DB::transaction(function () use ($who, $operation, $admission, $fingerprint, $evidence) {
            [$row, $authority] = $this->lock($who, $operation);
            if ($admission !== $authority || $row->sealed_review !== null) {
                throw AssistantFault::stale();
            }
            $card = [
                'protocol_version' => 1, 'profile_version' => 1, 'operation_ref' => $operation,
                'review_ref' => (string) Str::uuid(), 'revision' => 1, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $row->expires),
            ];
            $card += $evidence instanceof AudioTranscript
                ? ['kind' => 'transcript', 'source' => 'audio', 'text' => $evidence->text, 'uncertain' => $evidence->uncertain]
                : ['kind' => 'invoice_document', 'source' => 'image', 'supplier' => $evidence->supplier,
                    'number' => $evidence->number, 'page' => $evidence->page, 'confidence' => $evidence->confidence];
            $sealed = Crypt::encryptString(json_encode(compact('authority', 'fingerprint', 'card'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            MediaUnavailable::check($this->media->forReview($who, $operation)->update(['sealed_review' => $sealed]) === 1);

            return $card;
        });
    }

    /** Consume only alongside the caller's idempotency record and resulting proposal.
     * @param  array<string,mixed>  $input
     */
    public function accept(AssistantIdentity $who, #[\SensitiveParameter] array $input): string
    {
        MediaUnavailable::check(DB::transactionLevel() > 0 && is_string($input['operation_ref'] ?? null));
        [$row, $authority] = $this->lock($who, $input['operation_ref']);
        $card = $this->open($row, $authority)['card'];
        if (($input['review_ref'] ?? null) !== $card['review_ref'] || ($input['revision'] ?? null) !== $card['revision']) {
            throw AssistantFault::stale();
        }
        MediaUnavailable::check($card['kind'] === 'transcript' && $card['source'] === 'audio' && MediaDecoder::purpose($row->mime) === 'audio');
        $text = $input['text'] ?? null;
        Extraction::checkText($text, 4096);
        if ($card['uncertain']) {
            // Formatting alone cannot resolve clipped speech.
            MediaUnavailable::check(preg_replace('/[\s\p{Cf}]+/u', '', $text) !== preg_replace('/[\s\p{Cf}]+/u', '', $card['text']));
        }
        MediaUnavailable::check($this->media->forReview($who, $row->operation)->update(['sealed_review' => null]) === 1);

        return $text;
    }

    public function forget(AssistantIdentity $who): void
    {
        $this->media->forget($who->company, $who->actor, $who->channel, $who->binding);
    }

    /** @return array{stdClass,string} */
    private function lock(AssistantIdentity $who, string $operation): array
    {
        $authority = $who->authority($who->lock(true));
        $row = $this->media->forReview($who, $operation)->lockForUpdate()
            ->first(['operation', 'mime', 'consent', 'expires', 'sealed_review']);
        if (! $row || $row->expires <= now()->timestamp) {
            throw AssistantFault::stale();
        }
        $consent = $this->provider->consent($who->company, $who->actor, $who->channel, MediaDecoder::purpose($row->mime));
        MediaUnavailable::check(hash_equals($row->consent, $consent));

        return [$row, hash('sha256', $authority.$consent)];
    }

    /** @return array{fingerprint:string,card:array<string,mixed>} */
    private function open(#[\SensitiveParameter] stdClass $row, string $authority): array
    {
        if ($row->sealed_review === null) {
            throw AssistantFault::stale();
        }
        try {
            $saved = json_decode(Crypt::decryptString($row->sealed_review), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw AssistantFault::unavailable();
        }
        if ($saved['authority'] !== $authority || $saved['card']['operation_ref'] !== $row->operation
            || $saved['card']['expires_at'] !== gmdate('Y-m-d\TH:i:s\Z', $row->expires)) {
            throw AssistantFault::stale();
        }

        return $saved;
    }
}
