<?php

declare(strict_types=1);

namespace App\Application\AI\Platform;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Additional service policy after caller authorizes current membership, binding and action. */
final class AssistantAccess
{
    public function available(Company $company, User $actor, string $channel): bool
    {
        try {
            $this->requireAvailable($company, $actor, $channel);

            return true;
        } catch (AssistantStopped) {
            return false;
        }
    }

    public function alertsAvailable(Company $company, User $actor, string $channel, bool $lock = false): bool
    {
        try {
            $this->requireCapacity($company, $actor, $channel, 1, $lock, true);

            return true;
        } catch (AssistantStopped) {
            return false;
        }
    }

    public function requireAvailable(Company $company, User $actor, string $channel, bool $lock = false): void
    {
        $this->requireCapacity($company, $actor, $channel, 1, $lock);
    }

    public function requireCapacity(Company $company, User $actor, string $channel, int $units, bool $lock, bool $alert = false): void
    {
        $this->requireFunding($company, $actor, $channel, $units, $lock, $alert);
        $policy = DB::table('ai_company_policies')->where('company_id', $company->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first(['enabled']);
        if ($policy?->enabled !== 1) {
            throw new AssistantStopped;
        }
    }

    /** Presentation only. Owners can still see their own disabled policy on a funded shop. */
    public function fundedForSettings(Company $company, User $actor): bool
    {
        try {
            $this->requireFunding($company, $actor, 'web', 1, false, false);

            return true;
        } catch (AssistantStopped) {
            return false;
        }
    }

    private function requireFunding(Company $company, User $actor, string $channel, int $units, bool $lock, bool $alert): void
    {
        if (config('assistant_platform.enabled') !== true
            || in_array((string) $company->id, config('ai_assistant.disabled_company_ids', []), true)
            || ! $actor->exists || ! $company->exists
            || ! in_array($channel, ['web', 'native', 'messaging'], true) || $units < 1 || ($lock && ! DB::transactionLevel())) {
            throw new AssistantStopped;
        }
        $pool = DB::table('assistant_platform')->where('id', 1)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $shop = DB::table('assistant_entitlements')->where('company_id', $company->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $now = now();
        if (! $pool || ! $shop || $pool->legacy_cutover_at === null || $pool->enabled !== 1 || ($alert && $pool->alerts !== 1)
            || ! $pool->source || $pool->source !== config('assistant_platform.source')
            || ! $pool->verified_at || $pool->verified_at > $now->toDateTimeString() || $pool->verified_at <= $now->copy()->subHour()->toDateTimeString()
            || $shop->paid !== 1 || $shop->starts_on > $now->toDateString() || $shop->ends_on < $now->toDateString()
            || $pool->buffer < 0 || ! $this->fits($pool, $units, $pool->buffer) || ! $this->fits($shop, $units, 0)) {
            throw new AssistantStopped;
        }
    }

    private function fits(object $row, int $units, int $buffer): bool
    {
        return $row->settled >= 0 && $row->held >= 0 && $row->ceiling >= $row->settled
            && ($free = $row->ceiling - $row->settled) >= $row->held
            && $free - $row->held - $buffer >= $units;
    }
}
