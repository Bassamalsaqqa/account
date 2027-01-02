<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Sales\SaleCandidates;
use App\Models\Customer;
use App\Models\PublicShare;
use App\Services\Sales\FinancialSharePolicy;
use App\Services\Sales\IssuedFinancialShares;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

final readonly class StatementSharing
{
    private const SUBJECT = PublicShare::SUBJECT_CUSTOMER_STATEMENT;

    public function __construct(private StatementPolicy $policy, private AssistantOperations $operations, private FinancialSharePolicy $shares) {}

    public static function enabled(): bool
    {
        return config('assistant_messaging.statement_sharing') === true && MessagingChannel::enabled();
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(AssistantIdentity $who, string $verb, array $input): array
    {
        StatementPolicy::requireChannel($who);
        if (! self::enabled()) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }

        return DB::transaction(function () use ($who, $verb, $input): array {
            $allowed = in_array('customers.statement', $this->policy->permitted($who), true)
                && ! array_diff($this->shares->permissions(self::SUBJECT), $who->lock(true));
            $labels = Arr::only(StatementPolicy::scope($who), ['actor', 'company']);
            if ($verb === 'capabilities') {
                return $labels + $input + ['kind' => 'sharing_capabilities', 'available' => $allowed];
            }
            if (! $allowed) {
                throw AssistantFault::denied();
            }
            $this->shares->authorize($who->company->id, $who->actor, self::SUBJECT);
            $review = $verb === 'review';
            $proof = Arr::except($input, 'approved');
            $prior = $review ? $this->operations->claim($who, 'sharing/review', $proof) : null;
            $key = $who->ids() + ['binding' => MessagingChannel::digest($who->channel, $who->workspace()),
                'review_ref' => $review ? $input['request_key'] : $input['review_ref']];
            $row = DB::table('assistant_statement_reviews')->where($key)->lockForUpdate()->first();
            if ($review) {
                if ($input['to'] > now($who->company->timezone)->toDateString()) {
                    throw new AssistantFault;
                }
                if ($prior && ! $row) {
                    throw AssistantFault::stale();
                }
                $party = Customer::where('company_id', $who->company->id)->where('public_id', $input['party_id'])->lockForUpdate()->first();
                if (! $party || $party->public_id !== $input['party_id'] || $party->code !== $input['party_code']) {
                    throw AssistantFault::denied();
                }
                $choices = DB::table('assistant_statement_consents as c')->join('public_shares as s', 's.id', '=', 'c.share_id')
                    ->where('c.company_id', $who->company->id)->where('c.customer_id', $party->id)->where('s.created_by', $who->actor->id)
                    ->where('c.from_date', $input['from'])->where('c.to_date', $input['to'])->whereNull('c.withdrawn_at')
                    ->where('s.is_active', true)->whereNull('s.revoked_at')->where('c.expires_at', '>', now('UTC'))
                    ->where('s.expires_at', '>', now())->limit(2)->lockForUpdate()->pluck('c.id');
                if ($choices->count() !== 1) {
                    throw AssistantFault::denied();
                }
                [$card,$share,$grant] = $this->resolve($who, $choices->sole(), $key, $row);
                foreach ($input as $field => $value) {
                    if ($card[$field] !== $value) {
                        throw AssistantFault::stale();
                    }
                }
                if (! $row) {
                    DB::table('assistant_statement_reviews')->insert($key + ['consent_id' => $grant->id, 'share_ref' => $share->public_id,
                        'review_digest' => $card['review_digest'], 'expires_at' => CarbonImmutable::parse($card['review_expires_at']), 'state' => 'pending']);
                }

                return $labels + $card;
            }
            if (! $row) {
                throw new AssistantFault(404, 'NOT_FOUND');
            }
            if ($row->share_ref !== $input['share_id'] || ! hash_equals($row->review_digest, $input['review_digest'])
                || ($row->approval_key !== null && $row->approval_key !== $input['request_key'])) {
                throw AssistantFault::conflict();
            }
            if ($row->state === 'pending') {
                // Recovery survives a fresh login. Only the issuing session can approve.
                $this->operations->claim($who, 'sharing/decision', $proof);
                $at = null;
                if ($verb === 'approve') {
                    [, $share,$grant] = $this->resolve($who, $row->consent_id, $key, $row);
                    $at = now('UTC')->toDateTimeString();
                    if ($at >= $row->expires_at) {
                        throw AssistantFault::stale();
                    }
                    // The synthetic sink has no network adapter. The unique share key also covers parallel reviews.
                    DB::table('assistant_statement_simulations')->insert(['share_id' => $share->id, 'review_id' => $row->id,
                        'recipient_digest' => $grant->phone, 'content_hash' => $grant->content_hash, 'simulated_at' => $at]);
                }
                $row->state = $at === null ? 'not_simulated' : 'simulated';
                $row->simulated_at = $at;
                DB::table('assistant_statement_reviews')->where('id', $row->id)->update(['approval_key' => $input['request_key'], 'state' => $row->state, 'simulated_at' => $at]);
            }

            return $labels + $proof + ['kind' => 'sharing_receipt', 'state' => $row->state,
                'simulated_at' => $row->simulated_at === null ? null : CarbonImmutable::parse($row->simulated_at, 'UTC')->toIso8601ZuluString()];
        }, 3);
    }

    /** @param array<string,mixed> $key
     * @return array{array<string,mixed>,PublicShare,stdClass} */
    private function resolve(AssistantIdentity $who, int $id, array $key, ?stdClass $row): array
    {
        $grant = DB::table('assistant_statement_consents')->where('company_id', $who->company->id)->where('id', $id)->lockForUpdate()->first();
        if (! $grant || $grant->withdrawn_at !== null || ($row && ($row->state !== 'pending' || $row->consent_id !== $id))) {
            throw AssistantFault::stale();
        }
        $party = Customer::where('company_id', $who->company->id)->lockForUpdate()->find($grant->customer_id);
        $share = PublicShare::where('company_id', $who->company->id)->lockForUpdate()->find($grant->share_id);
        if (! $party || ! $party->active || $party->status !== 'active' || ! $party->whatsapp
            || ! preg_match('/^[1-9][0-9]{6,14}$/D', $party->whatsapp)
            || in_array($party->public_id, [$who->company->public_id, $who->actor->public_id], true)
            || ! hash_equals($grant->phone, MessagingChannel::digest('phone', $party->whatsapp))
            || DB::table('assistant_message_suppressions')->whereIn('sender', [$grant->sender, $grant->phone])->lockForUpdate()->first()
            || ! $share || $share->created_by !== $who->actor->id || $share->subject_id !== $party->id || $share->subject_type !== self::SUBJECT
            || ! $share->isValid() || ! $share->password_hash || ! $share->expires_at || ! ($issued = $share->getAttribute('issued_at')) instanceof CarbonInterface
            || $share->expires_at->timestamp > CarbonImmutable::parse($grant->expires_at, 'UTC')->timestamp
            || $share->access_profile !== IssuedFinancialShares::PROFILE || $share->content_hash !== $grant->content_hash
            || DB::table('assistant_statement_simulations')->where('share_id', $share->id)->lockForUpdate()->first()) {
            throw AssistantFault::denied();
        }
        try {
            if (! hash_equals($share->token_lookup_hash, hash('sha256', Crypt::decryptString($share->encrypted_token)))) {
                throw AssistantFault::denied();
            }
            $doc = app(IssuedFinancialShares::class)->content($share);
        } catch (InvalidArgumentException|DecryptException) {
            throw AssistantFault::denied();
        }
        $named = SaleCandidates::named($party, $doc->locale);
        if ($doc->type !== 'customer_statement' || $doc->document['number'] !== $party->code || $doc->customer['name'] !== $named['label']
            || $doc->statement['from_date'] !== $grant->from_date || $doc->statement['to_date'] !== $grant->to_date) {
            throw AssistantFault::denied();
        }
        $currencies = FrozenStatement::currencies($doc->statement['currencies'], $grant->from_date, $grant->to_date);
        $now = CarbonImmutable::now('UTC');
        $until = min($now->addMinutes(5), CarbonImmutable::parse($grant->expires_at, 'UTC'), $share->expires_at->toImmutable()->utc());
        if ($row) {
            $until = min($until, CarbonImmutable::parse($row->expires_at, 'UTC'));
        }
        if ($until->startOfSecond() <= $now || $issued > $now || CarbonImmutable::parse($grant->verified_at, 'UTC') > $now) {
            throw AssistantFault::stale();
        }
        $card = ['protocol_version' => 1, 'sharing_version' => 1, 'kind' => 'sharing_review', 'request_key' => $key['review_ref'],
            'party' => $named, 'party_id' => $party->public_id, 'party_code' => $party->code, 'share_id' => $share->public_id,
            'channel' => 'synthetic_whatsapp', 'scope' => 'all_currencies', 'recipient' => '•••• '.substr($party->whatsapp, -4),
            'from' => $grant->from_date, 'to' => $grant->to_date, 'locale' => $doc->locale, 'currencies' => $currencies,
            'issued_at' => $issued->toIso8601ZuluString(), 'expires_at' => $share->expires_at->toIso8601ZuluString(),
            'review_expires_at' => $until->toIso8601ZuluString()];
        $digest = 'sha256:'.MessagingChannel::digest('sharing/v1', json_encode([$key, $who->binding, $card, $grant, $share->password_hash, $share->token_lookup_hash], JSON_THROW_ON_ERROR));
        if ($row && ! hash_equals($row->review_digest, $digest)) {
            throw AssistantFault::stale();
        }

        return [$card + ['review_digest' => $digest], $share, $grant];
    }
}
