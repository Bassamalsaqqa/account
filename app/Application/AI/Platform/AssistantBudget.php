<?php

declare(strict_types=1);

namespace App\Application\AI\Platform;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AssistantBudget
{
    public function __construct(private AssistantAccess $access, private ProviderProfiles $profiles) {}

    /** @return array<string,mixed>|null */
    public function route(string $purpose, bool $fallback = false): ?array
    {
        return $this->profiles->selected($purpose, $fallback);
    }

    /** Only HELD permits dispatch, after commit. Job and attempt are opaque server identities.
     * Callers must enforce the selected profile's bounds and current actor and recipient grants. */
    public function reserve(Company $company, User $actor, string $channel, string $purpose, string $job, string $attempt, mixed $units, string $kind = 'reserve', bool $providerConsent = false, ?string $expectedProfile = null): string
    {
        if (! is_int($units) || $units < 1 || ! $providerConsent || ! trim($job) || ! trim($attempt) || ! in_array($kind, ['reserve', 'retry', 'fallback'], true)
            || ! $company->exists || ! $actor->exists || config('assistant_platform.enabled') !== true) {
            return 'STOPPED';
        }
        $job = hash('sha256', $job);
        $attempt = hash('sha256', $attempt);
        $fingerprint = hash('sha256', json_encode([$company->id, $actor->id, $channel, $purpose, $job, $units, $kind, $expectedProfile], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($company, $actor, $channel, $purpose, $job, $attempt, $units, $kind, $fingerprint, $expectedProfile) {
            $this->lockCounters($company);
            $attempts = DB::table('assistant_charge_attempts');
            $existing = (clone $attempts)->where('attempt', $attempt)->lockForUpdate()->first();
            if ($existing) {
                return $existing->fingerprint === $fingerprint ? 'DUPLICATE' : 'CONFLICT';
            }
            try {
                $this->access->requireCapacity($company, $actor, $channel, $units, true, $purpose === 'alert');
            } catch (AssistantStopped) {
                return 'STOPPED';
            }
            $primary = $this->profiles->selected($purpose, false, true);
            $profile = $kind === 'fallback' ? $this->profiles->selected($purpose, true, true) : $primary;
            $limit = config('assistant_platform.attempt_limit');
            if (! $primary || ! $profile || $profile['maximum_units'] > $units || ($expectedProfile !== null && $expectedProfile !== $profile['id'])
                || ! is_int($limit) || $limit < 1 || $limit > 10) {
                return 'STOPPED';
            }
            $digest = hash('sha256', json_encode($primary, JSON_THROW_ON_ERROR));
            $previous = (clone $attempts)->where('company_id', $company->id)->where('job', $job)->orderBy('id')->lockForUpdate()->get();
            $last = $previous->last();
            if ($last) {
                $limit = min($limit, $last->attempt_limit);
                if ($kind === 'reserve' || $last->state !== 'failed' || $last->actor_id !== $actor->id
                    || $last->channel !== $channel || $last->route_digest !== $digest || $previous->count() >= $limit) {
                    return 'STOPPED';
                }
            } elseif ($kind !== 'reserve') {
                return 'STOPPED';
            }
            $attempts->insert(compact('attempt', 'job', 'kind', 'channel', 'purpose', 'fingerprint') + [
                'company_id' => $company->id, 'actor_id' => $actor->id, 'profile' => $profile['id'], 'route_digest' => $digest,
                'attempt_limit' => $limit, 'reserved' => $units, 'state' => 'held', 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($this->counters($company) as $counter) {
                $counter->increment('held', $units);
            }

            return 'HELD';
        }, 3);
    }

    /** Only a definitive provider usage record, including proved zero, can settle a hold. */
    public function settle(Company $company, string $attempt, mixed $units, bool $failed = false): string
    {
        return $this->resolve($company, $attempt, $units, $failed ? 'failed' : 'succeeded');
    }

    public function uncertain(Company $company, string $attempt): string
    {
        return $this->resolve($company, $attempt, null, 'uncertain');
    }

    public function release(Company $company, string $attempt): string
    {
        // A timeout, local expiry or cancellation cannot prove absence of a provider charge.
        $result = $this->uncertain($company, $attempt);

        return $result === 'UNCERTAIN' ? 'NO_PROOF' : $result;
    }

    private function resolve(Company $company, string $attempt, mixed $units, string $state): string
    {
        return DB::transaction(function () use ($company, $attempt, $units, $state) {
            $this->lockCounters($company);
            $query = DB::table('assistant_charge_attempts')->where('company_id', $company->id)->where('attempt', hash('sha256', $attempt));
            $record = $query->lockForUpdate()->first();
            if (! $record) {
                return 'NOT_FOUND';
            }
            if ($record->charged !== null) {
                return $record->charged === $units && $state === $record->state ? 'DUPLICATE' : 'CONFLICT';
            }
            if ($state === 'uncertain' || ! is_int($units) || $units < 0 || $units > $record->reserved) {
                if ($record->state !== 'uncertain') {
                    $query->update(['state' => 'uncertain', 'updated_at' => now()]);
                }

                return $state === 'uncertain' ? 'UNCERTAIN' : 'RECONCILE';
            }
            foreach ($this->counters($company) as $counter) {
                if ($counter->where('held', '>=', $record->reserved)->decrementEach(['held' => $record->reserved, 'settled' => -$units]) !== 1) {
                    throw new LogicException('Assistant counter mismatch');
                }
            }
            $query->update(['charged' => $units, 'state' => $state, 'updated_at' => now()]);

            return 'SETTLED';
        }, 3);
    }

    /** @return list<Builder> */
    private function counters(Company $company): array
    {
        return [DB::table('assistant_platform')->where('id', 1), DB::table('assistant_entitlements')->where('company_id', $company->id)];
    }

    private function lockCounters(Company $company): void
    {
        foreach ($this->counters($company) as $counter) {
            $counter->lockForUpdate()->first();
        }
    }
}
