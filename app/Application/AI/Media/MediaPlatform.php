<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Platform\AssistantBudget;
use App\Application\AI\Platform\ProviderProfiles;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MediaPlatform
{
    public function authorize(Company $company, User $actor, string $channel, bool $lock = false): void
    {
        app(AssistantAccess::class)->requireAvailable($company, $actor, $channel, $lock);
    }

    /** @return array<string,mixed>|null */
    public function route(string $purpose): ?array
    {
        return app(ProviderProfiles::class)->selected($purpose, lock: DB::transactionLevel() > 0);
    }

    public function lockActor(Company $company, User $actor, string $channel, string $binding): string
    {
        $who = $channel === 'messaging'
            ? AssistantIdentity::sender($company, $actor, $binding)
            : AssistantIdentity::http(request());
        MediaUnavailable::check($who->company->id === $company->id && $who->actor->id === $actor->id
            && $who->channel === $channel && hash_equals($who->binding, $binding));

        return $who->authority($who->lock(true));
    }

    /** @param array<string,mixed> $route */
    public function reserve(Company $company, User $actor, string $channel, string $job, string $attempt, array $route): void
    {
        $state = app(AssistantBudget::class)->reserve($company, $actor, $channel, $route['purpose'], $job, $attempt,
            $route['maximum_units'], 'reserve', true, $route['id']);
        MediaUnavailable::check($state === 'HELD');
    }

    public function settle(Company $company, string $attempt, int $units, bool $failed): void
    {
        app(AssistantBudget::class)->settle($company, $attempt, $units, $failed);
    }

    public function uncertain(Company $company, string $attempt): void
    {
        app(AssistantBudget::class)->uncertain($company, $attempt);
    }
}
