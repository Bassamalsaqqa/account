<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class SenderAuthority
{
    public function __construct(private AssistantAccess $access, private ReportingGuard $rights) {}

    public function requireCurrent(Company $company, User $actor, string $binding, bool $lock = false): void
    {
        $this->current($company, $actor, $binding, $lock);
    }

    public function current(Company $company, User $actor, string $binding, bool $lock = false): object
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $binding)) {
            throw new AuthorizationException;
        }
        $authority = $this->snapshot($company, $actor, $lock);
        $link = DB::table('assistant_message_links')->where('actor_id', $actor->id)->where('company_id', $company->id)
            ->where('binding', $binding)->whereNull('revoked_at')->where('expires_at', '>', now())
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $link || ! hash_equals($link->authority, $authority) || ! $link->destination
            || DB::table('assistant_message_suppressions')->whereIn('sender', array_filter([$link->sender, $link->phone]))->exists()) {
            throw new AuthorizationException;
        }

        return $link;
    }

    public function snapshot(Company $company, User $actor, bool $lock = false): string
    {
        if (! MessagingChannel::enabled() || app(SupportViewContext::class)->active() || ($lock && ! DB::transactionLevel())
            || ! app(CompanyContext::class)->hasCompany() || ! $company->exists || ! $actor->exists
            || in_array((string) $company->id, config('ai_assistant.disabled_company_ids', []), true)) {
            throw new AuthorizationException;
        }
        $fresh = Company::whereKey($company->id)->where('status', 'active')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $member = DB::table('company_user')->where('company_id', $company->id)->where('user_id', $actor->id)
            ->where('status', 'active')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $user = User::whereKey($actor->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $fresh || ! $member || ! $user) {
            throw new AuthorizationException;
        }
        $permissions = $this->rights->readPermissions($fresh, $user, 'ai.assistant.use');
        $this->access->requireAvailable($fresh, $user, 'messaging', $lock);

        return MessagingChannel::digest('authority', $fresh->public_id, $user->public_id, $user->mobilePasswordEpoch(),
            (string) $member->id, (string) $member->is_owner, json_encode($permissions, JSON_THROW_ON_ERROR));
    }

    /** Only enter from a server-resolved pending enrollment or binding. Never persist a web login. */
    public function within(object $row, Closure $callback): mixed
    {
        if (app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        // Resolve again by the opaque handle. Actor/company fields on a supplied row cannot set the guard.
        $row = isset($row->binding)
            ? DB::table('assistant_message_links')->where('binding', $row->binding)->whereNull('revoked_at')->where('expires_at', '>', now())->first()
            : DB::table('assistant_message_enrollments')->where('challenge', $row->challenge)->whereNotNull('sender')->where('expires_at', '>', now())->first();
        if (! $row) {
            throw new AuthorizationException;
        }
        $company = Company::find($row->company_id);
        $actor = User::find($row->actor_id);
        if (! $company || ! $actor) {
            throw new AuthorizationException;
        }
        $context = app(CompanyContext::class);
        $previous = clone $context;
        $team = getPermissionsTeamId();
        $guard = auth()->guard();
        $prior = $guard->hasUser() ? $guard->user() : null;
        $locale = app()->getLocale();
        try {
            $context->clearSessionless();
            $guard->setUser($actor);
            $context->setCompany($company, $actor);
            app()->setLocale($actor->locale === 'en' && $company->isLanguageEnabled('en') ? 'en' : 'ar');

            return $callback($company, $actor);
        } finally {
            $context->clearSessionless();
            $context->restoreSessionless($previous);
            setPermissionsTeamId($team);
            $prior ? $guard->setUser($prior) : $guard->forgetUser();
            app()->setLocale($locale);
        }
    }
}
