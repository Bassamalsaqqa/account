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
        $link = $this->link($company, $actor, $binding, $lock);
        $this->access->requireAvailable($company, $actor, 'messaging', $lock);

        return $link;
    }

    /** For a reserved delivery only. The worker separately verifies the exact hold and policy. */
    public function lockDeliveryLink(Company $company, User $actor, string $binding, bool $requirePrivate): void
    {
        $link = $this->link($company, $actor, $binding, true);
        if ($requirePrivate && ! $link->private_device) {
            throw new AuthorizationException;
        }
    }

    private function link(Company $company, User $actor, string $binding, bool $lock): object
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $binding)) {
            throw new AuthorizationException;
        }
        $authority = $this->identity($company, $actor, $lock);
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
        $authority = $this->identity($company, $actor, $lock);
        $this->access->requireAvailable($company, $actor, 'messaging', $lock);

        return $authority;
    }

    /** Recheck the reserved recipient without requiring a second unit of unreserved capacity. */
    public function verifyRecipient(Company $company, User $actor, object $reserved, bool $alert, bool $template): void
    {
        if (isset($reserved->challenge)) {
            if (! hash_equals($reserved->authority, $this->identity($company, $actor, false))
                || ! DB::table('assistant_message_enrollments')->where('actor_id', $actor->id)->where('company_id', $company->id)
                    ->where('challenge', $reserved->challenge)->where('authority', $reserved->authority)
                    ->where('sender', $reserved->sender)->where('phone', $reserved->phone)->where('destination', $reserved->destination)
                    ->where('proof', $reserved->proof)->whereNotNull('proved_at')->where('expires_at', '>', now())->exists()) {
                throw new AuthorizationException;
            }

            return;
        }
        $link = $this->link($company, $actor, $reserved->binding, false);
        if ($link->epoch !== $reserved->epoch || $link->authority !== $reserved->authority || $link->destination !== $reserved->destination
            || $link->sender !== $reserved->sender || $link->phone !== $reserved->phone
            || $link->private_device !== $reserved->private_device || ($alert && ! $link->alerts)
            || (! $template && $link->last_inbound_at <= now()->subDay()->toDateTimeString())) {
            throw new AuthorizationException;
        }
    }

    private function identity(Company $company, User $actor, bool $lock): string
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
