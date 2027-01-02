<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class AssistantMedia
{
    private const UUID = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D';

    public function __construct(private MediaPlatform $platform, private AssistantProvider $provider) {}

    public function available(Company $company, User $actor, string $channel): bool
    {
        foreach (['vision', 'audio'] as $purpose) {
            try {
                $this->provider->consent($company, $actor, $channel, $purpose);
                if (MediaDecoder::supported($purpose)) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    private static function scope(Company $company, User $actor, string $channel, string $binding): string
    {
        MediaUnavailable::check(preg_match('/^[a-f0-9]{64}$/D', $binding) === 1
            && $company->id > 0 && $actor->id > 0 && in_array($channel, ['web', 'native', 'messaging'], true));

        return hash('sha256', implode('|', [$company->id, $actor->id, $channel, $binding]));
    }

    private function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function prepare(Company $company, User $actor, string $channel, string $binding, array $input): array
    {
        $scope = self::scope($company, $actor, $channel, $binding);
        MediaUnavailable::check(count($input) === 4 && ($input['protocol_version'] ?? null) === 1
            && is_string($input['request_key'] ?? null) && preg_match(self::UUID, $input['request_key']) === 1
            && is_string($input['content_type'] ?? null) && is_int($input['byte_count'] ?? null)
            && $input['byte_count'] > 0 && $input['byte_count'] <= 2097152);
        $purpose = MediaDecoder::purpose($input['content_type']);
        $consent = $this->provider->consent($company, $actor, $channel, $purpose);
        MediaUnavailable::check(MediaDecoder::supported($purpose));
        $key = hash('sha256', $scope.$input['request_key']);

        return DB::transaction(function () use ($company, $actor, $channel, $scope, $key, $input, $consent): array {
            $this->platform->authorize($company, $actor, $channel, true);
            $row = DB::table('assistant_media')->where('request_hash', $key)->lockForUpdate()->first();
            if ($row === null) {
                MediaUnavailable::check(DB::table('assistant_media')->where('scope', $scope)
                    ->where('expires', '>', now()->timestamp)->count() < 10);
                $row = (object) [
                    'owner_scope' => self::ownerScope($company, $actor), 'channel' => $channel,
                    'operation' => (string) Str::uuid(), 'request_hash' => $key, 'scope' => $scope,
                    'mime' => $input['content_type'], 'bytes' => $input['byte_count'], 'consent' => $consent,
                    'permit' => Crypt::encryptString($this->token()), 'expires' => now()->timestamp + 300,
                ];
                DB::table('assistant_media')->insert((array) $row);
            }
            MediaUnavailable::check($row->permit !== null && $row->expires > now()->timestamp && $row->consent === $consent
                && $row->mime === $input['content_type'] && $row->bytes === $input['byte_count']);

            return ['protocol_version' => 1, 'operation_ref' => $row->operation, 'upload_ref' => Crypt::decryptString($row->permit),
                'content_type' => $row->mime, 'byte_limit' => $row->bytes, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $row->expires)];
        });
    }

    private function active(string $scope, string $operation): Builder
    {
        MediaUnavailable::check(preg_match(self::UUID, $operation) === 1);

        return DB::table('assistant_media')->where('scope', $scope)->where('operation', $operation)->where('expires', '>', now()->timestamp);
    }

    /** @return array<string,mixed> */
    public function transfer(Company $company, User $actor, string $channel, string $binding, #[\SensitiveParameter] Request $request): array
    {
        $scope = self::scope($company, $actor, $channel, $binding);
        MediaUnavailable::check(DB::transactionLevel() === 0 && $request->isMethod('POST') && ! $request->query->count()
            && ! $request->headers->has('Content-Encoding') && ! $request->headers->has('Transfer-Encoding'));
        foreach (['X-Assistant-Operation', 'X-Assistant-Upload', 'Content-Type', 'Content-Length'] as $header) {
            MediaUnavailable::check(count($request->headers->all($header)) === 1);
        }
        $operation = (string) $request->header('X-Assistant-Operation');
        $mime = (string) $request->header('Content-Type');
        $purpose = MediaDecoder::purpose($mime);
        $consent = $this->provider->consent($company, $actor, $channel, $purpose);
        // Burn the permit before reading any body. A concurrent transfer cannot reuse it.
        $row = DB::transaction(function () use ($scope, $operation, $request, $consent, $mime) {
            $query = $this->active($scope, $operation)->whereNotNull('permit');
            $row = $query->lockForUpdate()->first();
            MediaUnavailable::check($row && $row->consent === $consent && $row->mime === $mime
                && $request->header('Content-Length') === (string) $row->bytes
                && hash_equals(Crypt::decryptString($row->permit), (string) $request->header('X-Assistant-Upload')));
            $query->update(['permit' => null]);

            return $row;
        });
        $stream = $request->getContent(true);
        $raw = stream_get_contents($stream, $row->bytes + 1);
        MediaUnavailable::check(is_string($raw) && strlen($raw) === $row->bytes);
        $clean = MediaDecoder::decode($mime, $raw);
        $reference = $this->token();
        MediaUnavailable::check(hash_equals($consent, $this->provider->consent($company, $actor, $channel, $purpose)));
        try {
            $changed = $this->active($scope, $operation)->update([
                'reference_hash' => hash('sha256', $reference), 'ciphertext' => Crypt::encryptString($operation.$clean),
                'content_hash' => hash_hmac('sha256', $purpose.$clean, $scope),
            ]);
            MediaUnavailable::check($changed === 1);
        } catch (UniqueConstraintViolationException) {
            throw new MediaUnavailable;
        }

        return ['protocol_version' => 1, 'operation_ref' => $operation, 'media_ref' => $reference,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $row->expires)];
    }

    public function forReview(AssistantIdentity $who, string $operation): Builder
    {
        return $this->active(self::scope($who->company, $who->actor, $who->channel, $who->binding), $operation);
    }

    /** @param array<string,mixed> $input
     * @return ($editableAudio is true ? AudioTranscript|InvoiceDocument : string|InvoiceDocument)
     */
    public function consume(Company $company, User $actor, string $channel, string $binding,
        #[\SensitiveParameter] array $input, bool $editableAudio = false, ?string $admission = null): string|InvoiceDocument|AudioTranscript
    {
        $scope = self::scope($company, $actor, $channel, $binding);
        $input = $input['input'] ?? $input;
        MediaUnavailable::check(DB::transactionLevel() === 0 && is_array($input) && count($input) === 3
            && ($input['kind'] ?? null) === 'media' && is_string($input['operation_ref'] ?? null)
            && is_string($input['media_ref'] ?? null) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $input['media_ref']) === 1);
        $operation = $input['operation_ref'];
        $row = DB::transaction(function () use ($company, $actor, $channel, $scope, $operation, $input) {
            $this->platform->authorize($company, $actor, $channel, true);
            $query = $this->active($scope, $operation)->where('reference_hash', hash('sha256', $input['media_ref']));
            $row = $query->lockForUpdate()->first();
            MediaUnavailable::check($row && $row->ciphertext !== null);
            $query->update(['reference_hash' => null, 'ciphertext' => null]);

            return $row;
        });
        MediaUnavailable::check($row->expires > now()->timestamp);
        $content = Crypt::decryptString($row->ciphertext);
        MediaUnavailable::check(str_starts_with($content, $operation));
        $format = MediaDecoder::purpose($row->mime) === 'vision' ? 'image/jpeg' : 'audio/pcm';
        $result = $this->provider->extract($company, $actor, $channel, $operation, $row->consent, $format,
            substr($content, 36), $editableAudio, $binding, $admission);
        MediaUnavailable::check(($result instanceof InvoiceDocument) === ($format === 'image/jpeg'));
        $active = $this->active($scope, $operation);
        if ($result instanceof InvoiceDocument) {
            try {
                MediaUnavailable::check($active->update(['invoice_hash' => $result->fingerprint($scope)]) === 1);
            } catch (UniqueConstraintViolationException) {
                throw new MediaUnavailable;
            }
        } else {
            MediaUnavailable::check($active->exists());
        }

        return $result;
    }

    /** Recheck the burned upload under the same locks as the charge. */
    public static function lockConsumed(Company $company, User $actor, string $channel, string $binding,
        string $operation, string $purpose, string $consent, #[\SensitiveParameter] string $content): void
    {
        $scope = self::scope($company, $actor, $channel, $binding);
        $row = DB::table('assistant_media')->where('operation', $operation)->where('scope', $scope)
            ->where('owner_scope', self::ownerScope($company, $actor))->where('channel', $channel)
            ->whereNull('permit')->whereNull('reference_hash')->whereNull('ciphertext')
            ->whereNull('sealed_review')->whereNull('sealed_read')->whereNull('invoice_hash')
            ->lockForUpdate()->first(['mime', 'consent', 'content_hash', 'expires']);
        MediaUnavailable::check($row && $row->expires > now()->timestamp && MediaDecoder::purpose($row->mime) === $purpose
            && hash_equals($consent, $row->consent) && hash_equals(hash_hmac('sha256', $purpose.$content, $scope), (string) $row->content_hash));
    }

    private static function ownerScope(Company $company, User $actor): string
    {
        return hash_hmac('sha256', 'assistant-media-owner|'.$company->id.'|'.$actor->id, app('encrypter')->getKey());
    }

    public static function hasOwned(Company $company, User $actor): bool
    {
        return DB::table('assistant_media')->where('owner_scope', self::ownerScope($company, $actor))
            ->where('expires', '>', now()->timestamp)->exists();
    }

    /** Erase unexpired media across sessions. Withdrawing one channel purpose leaves the others intact. */
    public function forgetOwned(AssistantIdentity $who, ?string $purpose = null): void
    {
        $query = DB::table('assistant_media')->where('owner_scope', self::ownerScope($who->company, $who->actor));
        if ($purpose !== null) {
            $query->where('channel', $who->channel)->whereIn('mime', match ($purpose) {
                'audio' => ['audio/mp4', 'audio/ogg'],
                'vision' => ['image/png', 'image/jpeg'],
                default => throw AssistantFault::denied(),
            });
        }
        $query->delete();
    }

    /** Store the accepted question only until the upload expires. Never cache financial answers. */
    public function rememberRead(AssistantIdentity $who, string $operation, string $key, #[\SensitiveParameter] string $text): void
    {
        $sealed = Crypt::encryptString(json_encode(compact('key', 'operation', 'text'), JSON_THROW_ON_ERROR));
        $changed = $this->forReview($who, $operation)->whereNull('sealed_read')->whereNull('ciphertext')
            ->whereNull('reference_hash')->whereNull('permit')->whereNull('sealed_review')->update(['sealed_read' => $sealed]);
        MediaUnavailable::check($changed === 1);
    }

    public function repeatRead(AssistantIdentity $who, string $operation, string $key): string
    {
        $row = $this->forReview($who, $operation)->lockForUpdate()->first(['consent', 'mime', 'sealed_read']);
        if (! $row?->sealed_read) {
            throw AssistantFault::conflict();
        }
        $consent = $this->provider->consent($who->company, $who->actor, $who->channel, MediaDecoder::purpose($row->mime));
        MediaUnavailable::check(hash_equals($row->consent, $consent));
        $verified = json_decode(Crypt::decryptString($row->sealed_read), true, flags: JSON_THROW_ON_ERROR);
        MediaUnavailable::check($verified['key'] === $key && $verified['operation'] === $operation);

        return $verified['text'];
    }

    public function forget(Company $company, User $actor, string $channel, string $binding): void
    {
        DB::table('assistant_media')->where('scope', self::scope($company, $actor, $channel, $binding))->delete();
    }

    public function prune(): int
    {
        return DB::table('assistant_media')->where('expires', '<=', now()->timestamp)->limit(500)->delete();
    }
}
