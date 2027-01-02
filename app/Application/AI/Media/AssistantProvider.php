<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Application\AI\Profiles\Preferences;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class AssistantProvider
{
    private ExtractionAdapter $adapter;

    public function __construct(private MediaPlatform $platform, SyntheticAdapter $adapter)
    {
        $this->adapter = $adapter;
    }

    /** @param array<string,mixed> $route */
    public static function consentKey(Company $company, User $actor, string $channel, array $route): string
    {
        ksort($route);

        return hash('sha256', json_encode([$company->id, $actor->id, $channel, $route], JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function profile(Company $company, User $actor, string $channel, string $purpose): array
    {
        MediaUnavailable::check(app()->environment('testing') && config('assistant_media.enabled') === true
            && in_array($purpose, ['text', 'vision', 'audio'], true)
            && in_array($channel, ['web', 'native', 'messaging'], true));
        $this->platform->authorize($company, $actor, $channel);
        $route = $this->platform->route($purpose);
        MediaUnavailable::check($route !== null && ($route['purpose'] ?? null) === $purpose
            && ($route['tested'] ?? false) === true && is_int($route['expires_at'] ?? null)
            && $route['expires_at'] > now()->timestamp);
        foreach (['id', 'provider', 'model', 'version', 'region', 'credential', 'source', 'terms', 'price'] as $key) {
            MediaUnavailable::check(is_string($route[$key] ?? null) && trim($route[$key]) !== '');
        }
        foreach (['input', 'output', 'maximum_units'] as $key) {
            MediaUnavailable::check(is_int($route[$key] ?? null) && $route[$key] > 0);
        }
        $until = config('assistant_media.consents.'.self::consentKey($company, $actor, $channel, $route));
        $configured = is_int($until) && $until > now()->timestamp;
        MediaUnavailable::check($purpose === 'text' ? $configured
            : app(Preferences::class)->permits($company, $actor, $channel, $purpose, $route, $configured));

        return $route;
    }

    public function consent(Company $company, User $actor, string $channel, string $purpose): string
    {
        return self::consentKey($company, $actor, $channel, $this->profile($company, $actor, $channel, $purpose));
    }

    public function extract(Company $company, User $actor, string $channel, string $job, string $consent,
        string $format, #[\SensitiveParameter] string $content, bool $editableAudio = false,
        ?string $binding = null, ?string $admission = null): string|InvoiceDocument|AudioTranscript
    {
        $purpose = match ($format) {
            'image/jpeg' => 'vision',
            'audio/pcm' => 'audio',
            'text/plain' => 'text',
            default => throw new MediaUnavailable,
        };
        MediaUnavailable::check(DB::transactionLevel() === 0 && Str::isUuid($job, 4));
        $route = $this->profile($company, $actor, $channel, $purpose);
        MediaUnavailable::check($content !== ''
            && hash_equals($consent, self::consentKey($company, $actor, $channel, $route))
            && strlen($content) <= min($purpose === 'text' ? 16384 : 2097152, $route['input']));
        $attempt = (string) Str::uuid();
        DB::transaction(function () use ($company, $actor, $channel, $job, $attempt, $route, $purpose, $binding, $admission, $consent, $content) {
            if ($purpose !== 'text') {
                if ($binding === null) {
                    throw new MediaUnavailable;
                }
                $authority = $this->platform->lockActor($company, $actor, $channel, $binding);
                MediaUnavailable::check($admission === null || hash_equals($admission, hash('sha256', $authority.$consent)));
                AssistantMedia::lockConsumed($company, $actor, $channel, $binding, $job, $purpose, $consent, $content);
            }
            // Re-read the entire selected profile and the actor's preference with current, locking reads.
            MediaUnavailable::check($route === $this->profile($company, $actor, $channel, $purpose));
            $this->platform->reserve($company, $actor, $channel, $job, $attempt, $route);
        }, 3);
        $limit = min(16384, $route['output']);
        try {
            $result = $this->adapter->extract($route['model'], $format, $content, Extraction::schema($purpose), $limit);
            MediaUnavailable::check(is_int($result['units']) && $result['units'] >= 0);
        } catch (Throwable) {
            // An ambiguous failure never proves zero usage or permits another attempt.
            $this->platform->uncertain($company, $attempt);
            throw new MediaUnavailable;
        }
        try {
            MediaUnavailable::check($result['units'] <= $route['maximum_units'] && strlen($result['json']) <= $limit);
            $value = Extraction::parse($purpose, $result['json'], $editableAudio);
        } catch (Throwable) {
            $this->platform->settle($company, $attempt, $result['units'], true);
            throw new MediaUnavailable;
        }
        $this->platform->settle($company, $attempt, $result['units'], false);
        MediaUnavailable::check(hash_equals($consent, $this->consent($company, $actor, $channel, $purpose)));

        return $value;
    }
}
