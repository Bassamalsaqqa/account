<?php

declare(strict_types=1);

namespace App\Application\AI\Profiles;

use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Insights\StatementPolicy;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Platform\AssistantStopped;
use App\Application\AI\Records\ResolvesRecord;
use App\Application\AI\Sales\SaleCandidates;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Normalizer;
use stdClass;

final readonly class CustomerAliases
{
    use ResolvesRecord;

    private const TABLE = 'assistant_customer_aliases';

    private const LIMIT = 50;

    private const NAMES = ['name_ar', 'name_en', 'business_name_ar', 'business_name_en'];

    public function __construct(
        private StatementPolicy $policy,
        private Preferences $preferences,
        private AssistantOperations $operations,
    ) {}

    public static function hasOwned(Company $company, User $actor): bool
    {
        return DB::table(self::TABLE)->where(['company_id' => $company->id, 'actor_id' => $actor->id])->exists();
    }

    public static function discard(AssistantIdentity $who): void
    {
        DB::table(self::TABLE)->where($who->ids())->delete();
    }

    public function capability(AssistantIdentity $who): ?string
    {
        if ($this->memory($who)) {
            return '1';
        }

        return self::hasOwned($who->company, $who->actor) ? 'erase' : null;
    }

    /** @return array{revision:string,expires_at:string}|null */
    private function memory(AssistantIdentity $who): ?array
    {
        if (config('assistant_platform.aliases_enabled') !== true) {
            return null;
        }
        try {
            StatementPolicy::requireChannel($who);
            if (! in_array('customers.statement', $this->policy->permitted($who), true)) {
                return null;
            }
        } catch (AssistantFault|AssistantStopped|AssistantUnavailable|AuthorizationException) {
            return null;
        }

        return $this->preferences->memoryGrant($who);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function handle(AssistantIdentity $who, string $verb, array $input): array
    {
        if (! in_array($who->channel, ['web', 'native'], true) || ! in_array($verb, ['lookup', 'remember', 'forget'], true)) {
            throw AssistantFault::denied();
        }
        $nickname = $input['nickname'];
        $normalized = self::normalize($nickname);
        if (! Normalizer::isNormalized($nickname) || mb_strlen($nickname) > 48
            || ! self::valid($nickname) || ! self::valid($normalized)) {
            throw new AssistantFault;
        }

        return DB::transaction(function () use ($who, $verb, $input, $nickname, $normalized): array {
            $who->lock(false);
            $scope = StatementPolicy::scope($who);
            unset($scope['statement_version']);
            $scope += ['alias_version' => 1, 'request_key' => $input['request_key']];
            $key = $who->ids() + ['nickname_hash' => hash('sha256', $normalized)];
            $row = DB::table(self::TABLE)->where($key)->lockForUpdate()->first();
            $memory = $verb === 'forget' ? null : $this->memory($who);
            $prior = $this->operations->claim($who, 'aliases/'.$verb, $input, $memory !== null || $row !== null);

            if ($verb === 'forget') {
                if (! $prior) {
                    if ($row?->revision !== $input['revision']) {
                        throw AssistantFault::stale();
                    }
                    DB::table(self::TABLE)->where($key)->where('revision', $input['revision'])->delete();
                }

                return $scope + ['kind' => 'alias_forgotten'];
            }
            if ($verb === 'lookup') {
                $match = $row && $memory && $row->memory_revision === $memory['revision']
                    ? $this->match($who, $row, $normalized) : null;

                return $scope + ['kind' => 'alias_lookup', 'nickname' => $nickname, 'revision' => $row?->revision, 'match' => $match];
            }

            if (! $memory) {
                throw AssistantFault::denied();
            }
            if ($memory['revision'] !== $input['memory_revision']) {
                throw AssistantFault::stale();
            }
            if ($prior) {
                if (! $row || $row->request_key !== $input['request_key'] || ! $this->match($who, $row, $normalized)) {
                    throw AssistantFault::stale();
                }
            } else {
                if ($row || DB::table(self::TABLE)->where($who->ids())->count() >= self::LIMIT) {
                    throw AssistantFault::conflict();
                }
                $party = $this->customer($who, $input['party_id'], $normalized);
                if (! $party || $party->code !== $input['party_code'] || SaleCandidates::named($party, app()->getLocale())['label'] !== $input['party_label']
                    || $this->memory($who) !== $memory) {
                    throw AssistantFault::stale();
                }
                DB::table(self::TABLE)->insert($key + [
                    'revision' => (string) Str::uuid(), 'request_key' => $input['request_key'],
                    'memory_revision' => $memory['revision'], 'party_id' => $party->public_id,
                    'identity_hash' => self::fingerprint($party), 'source' => $who->channel,
                    'confirmed_at' => now('UTC'), 'expires_at' => $memory['expires_at'],
                ]);
            }

            return $scope + ['kind' => 'alias_saved'];
        }, 3);
    }

    /** @return array<string,mixed>|null */
    private function match(AssistantIdentity $who, stdClass $row, string $normalized): ?array
    {
        $party = $this->customer($who, $row->party_id, $normalized);
        if (! $party || self::fingerprint($party) !== $row->identity_hash
            || $row->expires_at <= now('UTC')->toDateTimeString()
            || ($this->memory($who)['revision'] ?? null) !== $row->memory_revision) {
            return null;
        }

        return ['party' => SaleCandidates::named($party, app()->getLocale()), 'party_code' => $party->code,
            'source' => $row->source, 'confirmed_at' => Carbon::parse($row->confirmed_at, 'UTC')->toIso8601ZuluString(),
            'expires_at' => Carbon::parse($row->expires_at, 'UTC')->toIso8601ZuluString()];
    }

    private function customer(AssistantIdentity $who, string $id, string $normalized): ?Customer
    {
        $customers = Customer::where('company_id', $who->company->id);
        try {
            self::requireId($id);
            $party = self::exact(clone $customers, 'public_id', $id);
            if ($party->status !== 'active' || in_array($id, [$who->company->public_id, $who->actor->public_id], true)
                || ! StatementPolicy::reference($party->code, 64)
                || ! StatementPolicy::reference(SaleCandidates::named($party, app()->getLocale())['label'], 200)) {
                return null;
            }
        } catch (InvalidArgumentException) {
            return null;
        }

        // SQL collations do not implement the nickname comparison. Read only identity fields in bounded batches.
        $fields = ['code', ...self::NAMES];
        foreach ($customers->whereKeyNot($party->id)->select(['id', ...$fields])->sharedLock()->lazyById(250) as $other) {
            foreach ($fields as $field) {
                if (self::normalize((string) $other->getAttribute($field)) === $normalized) {
                    return null;
                }
            }
        }

        return $party;
    }

    private static function fingerprint(Customer $party): string
    {
        return hash('sha256', json_encode($party->only(['id', 'public_id', 'code', ...self::NAMES]), JSON_THROW_ON_ERROR));
    }

    private static function normalize(string $value): string
    {
        $lower = mb_strtolower((string) Normalizer::normalize($value));

        return (string) preg_replace('/[\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{180B}-\x{180D}\x{180F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]|\x{0640}|(?=\p{M})\p{scx:Arabic}/u', '', $lower);
    }

    private static function valid(string $value): bool
    {
        return preg_match('/\A(?!.*[\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{180B}-\x{180D}\x{180F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}])\p{L}[\p{L}\p{M}\p{Nd}]*(?:[ -][\p{L}\p{Nd}][\p{L}\p{M}\p{Nd}]*)*\z/u', $value) === 1;
    }
}
