<?php

declare(strict_types=1);

namespace App\Application\AI\Profiles;

use App\Application\AI\Media\AssistantMedia;
use App\Application\AI\Media\AssistantProvider;
use App\Application\AI\Media\MediaDecoder;
use App\Application\AI\Media\MediaPlatform;
use App\Application\AI\Messaging\Enrollment;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A preference is never an authorization. Each dispatch still needs current binding, grants and funding. */
final readonly class Preferences
{
    public function __construct(private MediaPlatform $media) {}

    /** @param array<string,mixed> $route */
    public function permits(Company $company, User $actor, string $channel, string $purpose, array $route, bool $configured = false): bool
    {
        if (! in_array($purpose, ['audio', 'vision'], true) || ($route['purpose'] ?? null) !== $purpose) {
            return false;
        }
        $row = DB::table('assistant_preferences')->where(['company_id' => $company->id, 'actor_id' => $actor->id,
            'channel' => $channel, 'purpose' => $purpose])->when(DB::transactionLevel(), fn ($q) => $q->lockForUpdate())->first();

        // Synthetic fixture consent must never override a persisted denial, expiry or change of scope.
        return $row === null ? $configured : config('assistant_platform.profiles_enabled') === true
            && $row->allowed && $row->expires_at > now('UTC')->toDateTimeString()
            && hash_equals($row->scope, AssistantProvider::consentKey($company, $actor, $channel, $route));
    }

    /** Presentation hint for the authenticated full workspace. No history, route or capacity lookup. */
    public function hasRecovery(Company $company, User $actor, string $channel): bool
    {
        $context = app(CompanyContext::class);
        if (! $context->hasCompany() || $context->companyId() !== $company->id || auth()->id() !== $actor->id
            || app(SupportViewContext::class)->active() || ! in_array($channel, ['web', 'native'], true)) {
            return false;
        }
        $ids = ['company_id' => $company->id, 'actor_id' => $actor->id];

        return DB::table('assistant_preferences')->where($ids)->where('allowed', true)->where('expires_at', '>', now('UTC'))
            ->where(fn ($q) => $q->where(['channel' => 'shared', 'purpose' => 'memory'])
                ->orWhere(fn ($q) => $q->where('channel', $channel)->whereIn('purpose', ['audio', 'vision'])))->exists()
            || $this->alerts($ids)->exists()
            || $this->hasContext($company, $actor);
    }

    public function hasContext(Company $company, User $actor): bool
    {
        return AssistantMedia::hasOwned($company, $actor)
            || DB::table('assistant_operations')->where(['company_id' => $company->id, 'actor_id' => $actor->id])
                ->whereNull('request_key')->whereIn('state', ['needs_choice', 'awaiting_confirmation'])->exists()
            || CustomerAliases::hasOwned($company, $actor)
            || MessagingChannel::hasInstructions($company->id, $actor->id);
    }

    /** @param array{company_id:int,actor_id:int} $ids */
    private function alerts(array $ids): Builder
    {
        return DB::table('assistant_message_links')->where($ids)->whereNull('revoked_at')
            ->where('alerts', true)->where('expires_at', '>', now());
    }

    /** @return array<string,mixed>|null */
    private function route(string $purpose): ?array
    {
        return config('assistant_platform.profiles_enabled') === true && app()->environment('testing') && config('assistant_media.enabled') === true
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
     * Keep the original revision for withdrawal of a saved media opt-in. A different
     * provider cannot use it or replace it with a new grant without withdrawal.
     *
     * @return array<string,mixed>
     */
    private function current(AssistantIdentity $who, string $purpose): array
    {
        $key = $this->key($who, $purpose);
        $row = DB::table('assistant_preferences')->where($key)->lockForUpdate()->first();
        $link = $purpose === 'alerts' ? $this->alerts($who->ids())->lockForUpdate()->first() : null;
        $route = $this->route($purpose);
        $scope = $route ? AssistantProvider::consentKey($who->company, $who->actor, $who->channel, $route)
            : hash('sha256', json_encode([$key, $link?->binding, $link?->epoch], JSON_THROW_ON_ERROR));
        $saved = $row && $row->allowed && $row->expires_at > now('UTC')->toDateTimeString();
        $effective = $saved && hash_equals($row->scope, $scope);
        $allowed = match ($purpose) {
            'alerts' => $link !== null,
            'audio', 'vision' => $saved,
            default => $effective,
        };
        if ($allowed && in_array($purpose, ['audio', 'vision'], true)) {
            $scope = $row->scope;
        }
        $hash = hash_hmac('sha256', 'assistant-preference|'.$scope.'|'.($row->revision ?? 'initial').'|'.(int) $allowed, app('encrypter')->getKey());
        $revision = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
        $entry = compact('purpose', 'revision', 'allowed');

        return compact('entry', 'key', 'row', 'scope', 'route', 'link', 'effective');
    }

    /** @return array{consent:list<array<string,mixed>>,media:list<string>} */
    public function capabilities(AssistantIdentity $who, bool $active): array
    {
        $active = $active && config('assistant_platform.profiles_enabled') === true;
        $consent = $media = [];
        foreach (['memory', 'audio', 'vision', 'alerts'] as $purpose) {
            $state = $this->current($who, $purpose);
            if ($state['entry']['allowed'] || ($active && ($purpose === 'memory' || $state['route']))) {
                $consent[] = $state['entry'];
            }
            if ($active && $state['route'] && $state['effective']) {
                $media[] = $purpose;
            }
        }

        return compact('consent', 'media');
    }

    /** @return list<array<string,mixed>> */
    public function list(AssistantIdentity $who, bool $active): array
    {
        return $this->capabilities($who, $active)['consent'];
    }

    /** @return array{revision:string,expires_at:string}|null */
    public function memoryGrant(AssistantIdentity $who): ?array
    {
        $state = $this->current($who, 'memory');

        return $state['effective'] ? ['revision' => $state['entry']['revision'], 'expires_at' => $state['row']->expires_at] : null;
    }

    public function remembers(AssistantIdentity $who): bool
    {
        return config('assistant_platform.profiles_enabled') === true && $this->current($who, 'memory')['entry']['allowed'];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function change(AssistantIdentity $who, array $input, bool $replay): array
    {
        $purpose = $input['purpose'];
        $state = $this->current($who, $purpose);
        if ($input['allowed'] && config('assistant_platform.profiles_enabled') !== true) {
            throw AssistantFault::denied();
        }
        if ($replay) {
            if (($state['row']->last_request ?? null) !== $input['request_key'] || $state['entry']['allowed'] !== $input['allowed']
                || ($input['allowed'] && ! $state['effective'])) {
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
        } elseif ($input['allowed'] && $purpose !== 'memory' && ! $state['route']) {
            throw AssistantFault::denied();
        }
        $values = ['scope' => $state['scope'], 'allowed' => $input['allowed'], 'revision' => (string) Str::uuid(),
            'last_request' => $input['request_key'], 'updated_at' => now(), 'expires_at' => $input['allowed']
                ? now('UTC')->addDays(30) : null];
        DB::table('assistant_preferences')->updateOrInsert($state['key'], $values + ($state['row'] ? [] : ['created_at' => now()]));

        return $this->current($who, $purpose)['entry'];
    }
}
