<?php

declare(strict_types=1);

namespace App\Application\AI\Profiles;

use App\Application\AI\Media\AssistantProvider;
use App\Application\AI\Media\MediaDecoder;
use App\Application\AI\Media\MediaPlatform;
use App\Application\AI\Messaging\Enrollment;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** A preference is never an authorization. Each dispatch still needs current binding, grants and funding. */
final readonly class Preferences
{
    public function __construct(private MediaPlatform $media) {}

    /** @param array<string,mixed> $route */
    public function permits(Company $company, User $actor, string $channel, string $purpose, array $route): bool
    {
        return config('assistant_platform.profiles_enabled') === true && in_array($purpose, ['audio', 'vision'], true)
            && ($route['purpose'] ?? null) === $purpose
            && DB::table('assistant_preferences')->where(['company_id' => $company->id, 'actor_id' => $actor->id,
                'channel' => $channel, 'purpose' => $purpose, 'allowed' => true,
                'scope' => AssistantProvider::consentKey($company, $actor, $channel, $route)])
                ->where('expires_at', '>', now('UTC'))->exists();
    }

    private function alerts(AssistantIdentity $who): ?stdClass
    {
        return DB::table('assistant_message_links')->where($who->ids())->whereNull('revoked_at')
            ->where('alerts', true)->where('expires_at', '>', now())->lockForUpdate()->first();
    }

    /** @return array<string,mixed>|null */
    private function route(string $purpose): ?array
    {
        return app()->environment('testing') && config('assistant_media.enabled') === true
            && in_array($purpose, ['audio', 'vision'], true) && MediaDecoder::supported($purpose)
            ? $this->media->route($purpose) : null;
    }

    /** @return array<string,int|string> */
    private function key(AssistantIdentity $who, string $purpose): array
    {
        return $who->ids() + ['channel' => in_array($purpose, ['memory', 'alerts'], true) ? 'shared' : $who->channel, 'purpose' => $purpose];
    }

    /**
     * Derive a revision even for a new purpose, without creating a row on a read.
     * A provider or linked sender change invalidates the visible opt-in and any pending mutation.
     *
     * @return array<string,mixed>
     */
    private function current(AssistantIdentity $who, string $purpose): array
    {
        $key = $this->key($who, $purpose);
        $row = DB::table('assistant_preferences')->where($key)->lockForUpdate()->first();
        $link = $purpose === 'alerts' ? $this->alerts($who) : null;
        $route = $this->route($purpose);
        $scope = $route ? AssistantProvider::consentKey($who->company, $who->actor, $who->channel, $route)
            : hash('sha256', json_encode([$key, $link?->binding, $link?->epoch], JSON_THROW_ON_ERROR));
        $valid = $row && hash_equals($row->scope, $scope) && (! $row->expires_at || $row->expires_at > now('UTC')->toDateTimeString());
        $allowed = $purpose === 'alerts' ? $link !== null : $valid && (bool) $row->allowed;
        $hash = hash_hmac('sha256', 'assistant-preference|'.$scope.'|'.($row->revision ?? 'initial').'|'.(int) $allowed, app('encrypter')->getKey());
        $revision = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
        $entry = compact('purpose', 'revision', 'allowed');

        return compact('entry', 'key', 'row', 'scope', 'route', 'link');
    }

    /** @return list<array<string,mixed>> */
    public function list(AssistantIdentity $who, bool $active): array
    {
        $consents = [];
        foreach (['memory', 'audio', 'vision', 'alerts'] as $purpose) {
            $state = $this->current($who, $purpose);
            if ($state['entry']['allowed'] || ($active && ($purpose === 'memory' || $state['route']))) {
                $consents[] = $state['entry'];
            }
        }

        return $consents;
    }

    public function remembers(AssistantIdentity $who): bool
    {
        return $this->current($who, 'memory')['entry']['allowed'];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function change(AssistantIdentity $who, array $input, bool $replay): array
    {
        $purpose = $input['purpose'];
        $state = $this->current($who, $purpose);
        if ($replay) {
            if (($state['row']->last_request ?? null) !== $input['request_key'] || $state['entry']['allowed'] !== $input['allowed']) {
                throw AssistantFault::stale();
            }

            return $state['entry'];
        }
        if ($state['entry']['revision'] !== $input['revision'] || $state['entry']['allowed'] === $input['allowed']) {
            throw AssistantFault::stale();
        }
        if ($purpose === 'alerts') {
            if ($input['allowed'] || ! $state['link']) {
                throw AssistantFault::denied();
            }
            app(Enrollment::class)->withdraw($who->company, $who->actor, $state['link']->epoch, true);
        } elseif ($purpose !== 'memory' && ! $state['route']) {
            throw AssistantFault::denied();
        }
        $values = ['scope' => $state['scope'], 'allowed' => $input['allowed'], 'revision' => (string) Str::uuid(),
            'last_request' => $input['request_key'], 'updated_at' => now(), 'expires_at' => $input['allowed']
                ? now('UTC')->addDays(30) : null];
        DB::table('assistant_preferences')->updateOrInsert($state['key'], $values + ($state['row'] ? [] : ['created_at' => now()]));

        return $this->current($who, $purpose)['entry'];
    }
}
