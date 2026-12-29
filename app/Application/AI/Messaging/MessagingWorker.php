<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantBudget;
use App\Application\AI\Platform\AssistantStopped;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Bounded after-response / cron work. Never hold a posting transaction across a command or a transport. */
final readonly class MessagingWorker
{
    private static function validDelivery(mixed $id): bool
    {
        return is_string($id) && trim($id) !== '' && strlen($id) <= 255 && ! preg_match('/[\x00-\x1F\x7F]/', $id);
    }

    public function __construct(
        private SenderAuthority $authority,
        private AssistantBudget $budget,
        private MessageCards $cards,
        private MessagingAlerts $alerts,
        private Enrollment $enrollment,
        private SyntheticWhatsApp $transport,
    ) {}

    /** A single scheduled slice. The cursor is only a scan hint. DB keys and row claims enforce uniqueness. */
    public function __invoke(): void
    {
        if (! MessagingChannel::enabled()) {
            return;
        }
        $this->drain();
        $key = 'assistant-messaging:alert-cursor';
        $next = $this->alerts->collect((int) Cache::get($key, 0));
        Cache::put($key, $next, now()->addHour());
    }

    public function drain(int $limit = 10): void
    {
        $limit = max(1, min($limit, 25));
        DB::table('assistant_message_enrollments')->where('expires_at', '<=', now())->limit($limit)->delete();
        foreach (['assistant_message_inbox', 'assistant_message_outbox'] as $table) {
            DB::table($table)->whereNotNull('payload')->where('expires_at', '<=', now())->limit($limit)
                ->update(['state' => 'expired', 'payload' => null]);
        }
        $inbox = DB::table('assistant_message_inbox')->where('expires_at', '>', now())->where(fn ($q) => $q->where('state', 'pending')
            ->orWhere(fn ($q) => $q->where('state', 'checking')->where('created_at', '<', now()->subMinute())));
        foreach ($this->slice($inbox, 'inbox', $limit) as $event) {
            $this->process($event);
        }
        $outbox = DB::table('assistant_message_outbox')->where('state', 'pending')->where('expires_at', '>', now());
        foreach ($this->slice($outbox, 'outbox', $limit) as $job) {
            $this->send($job);
        }
    }

    /** Each pass has a fixed upper ID so neither deferred work nor a stream
     * of new arrivals can monopolize small slices. The cursor grants no claim.
     * @return Collection<int,object> */
    private function slice(Builder $eligible, string $queue, int $limit): Collection
    {
        $key = 'assistant-messaging:'.$queue.'-window';
        [$cursor, $through] = Cache::get($key, [0, 0]);
        $eligible->orderBy('id');
        // Include arrivals since the first slice, then close the window.
        if ($cursor && ! $through) {
            $through = (int) DB::table('assistant_message_'.$queue)->max('id');
        }
        $batch = (clone $eligible)->where('id', '>', $cursor)
            ->when($through, fn ($q) => $q->where('id', '<=', $through))->limit($limit)->get();
        if ($cursor && $batch->count() < $limit) {
            $next = $eligible->whereNotIn('id', $batch->pluck('id'))->limit($limit - $batch->count())->get();
            $batch = $batch->concat($next);
            $through = 0;
        }
        $window = $batch->count() === $limit ? [$batch->last()->id, $through] : [0, 0];
        Cache::put($key, $window, now()->addHour());

        return $batch;
    }

    private function process(object $event): void
    {
        $query = DB::table('assistant_message_inbox')->where('id', $event->id);
        try {
            $link = DB::table('assistant_message_links')->where('binding', $event->binding)->first();
            if (! $link) {
                throw new AuthorizationException;
            }
            if (! MessagingChannel::enabled() || $event->expires_at <= now()->toDateTimeString()) {
                throw new AssistantStopped;
            }
            $this->authority->within($link, function (Company $company, User $actor) use ($event, $query) {
                $this->authority->requireCurrent($company, $actor, $event->binding);
                $command = MessagingChannel::open($event->payload);
                $data = $command['data'];
                $action = $command['action'];
                $commands = app(AssistantCommands::class);
                if (isset($data['workflow_version']) || in_array($action, ['confirm', 'status'], true)) {
                    $family = isset($data['workflow_version']) ? 'cash' : 'sale';
                    $commands->fromMessage($company, $actor, $event->binding, $family, ['inbox_id' => $event->id]);

                    return;
                }
                $claim = MessagingChannel::claim($query, $event, $action, []);
                if ($claim === null) {
                    return;
                }
                $card = $commands->fromMessage($company, $actor, $event->binding, $action, $data);
                DB::transaction(function () use ($company, $actor, $event, $command, $card, $query, $claim) {
                    $this->authority->requireCurrent($company, $actor, $event->binding, true);
                    if ((clone $query)->where('state', $claim)->where('expires_at', '>', now())->update(['state' => 'done', 'payload' => null]) === 1) {
                        Outbox::reply($company, $actor, $event, $command, $card);
                    }
                }, 3);
            });
        } catch (Throwable $e) {
            $denied = $e instanceof AuthorizationException || ($e instanceof AssistantFault && $e->status === 403);
            // A spend stop pauses only a previously claimed decision, never a pending approval.
            $states = ['pending', 'claimed'];
            if ($event->state === 'checking' && ($denied || $e instanceof InvalidArgumentException)) {
                $states[] = 'checking';
            }
            $query->whereIn('state', $states)->update(['state' => $denied || $e instanceof AssistantStopped ? 'suppressed' : 'unavailable', 'payload' => null]);
        }
    }

    private function send(object $job): void
    {
        $query = DB::table('assistant_message_outbox')->where('id', $job->id);
        $proof = $job->kind === 'proof';
        $purpose = $job->kind === 'alert' ? 'alert' : 'delivery';
        $recipient = $proof
            ? DB::table('assistant_message_enrollments')->where('challenge', $job->binding)->first()
            : DB::table('assistant_message_links')->where('binding', $job->binding)->first();
        try {
            if (! $recipient || $job->expires_at <= now()->toDateTimeString()) {
                throw new AuthorizationException;
            }
            $payload = MessagingChannel::open($job->payload);
            if (! MessagingChannel::enabled()) {
                throw new AssistantStopped;
            }
            $this->authority->within($recipient, function (Company $company, User $actor) use ($proof, $job, $purpose, $query, $payload) {
                if ($purpose === 'alert') {
                    $link = $this->authority->current($company, $actor, $job->binding);
                    if ($payload['day'] !== now($company->timezone)->toDateString() || ! $this->alerts->needed($company, $actor, $link)) {
                        throw new AssistantStopped;
                    }
                }
                $recoverable = isset($payload['inbox_id'], $payload['lookup']);
                [$row, $message, $profile, $policy, $attempt, $retry, $review, $receipt] = DB::transaction(function () use ($proof, $job, $purpose, $payload, $company, $actor, $query, $recoverable) {
                    if ($proof) {
                        $scope = $this->authority->snapshot($company, $actor, true);
                        $row = DB::table('assistant_message_enrollments')->where('challenge', $job->binding)
                            ->where('actor_id', $actor->id)->where('company_id', $company->id)->where('expires_at', '>', now())->lockForUpdate()->first();
                        if (! $row || ! hash_equals($row->authority, $scope) || ! $row->proved_at
                            || ! $this->enrollment->mayResume($row->sender, $row->phone, $row->created_at)) {
                            throw new AssistantStopped;
                        }
                    } else {
                        $row = $this->authority->current($company, $actor, $job->binding, true);
                        if ($purpose === 'alert' && ! $row->alerts) {
                            throw new AssistantStopped;
                        }
                    }
                    $receipt = null;
                    if ($job->kind === 'reply' && $job->operation !== null) {
                        $who = AssistantIdentity::sender($company, $actor, $job->binding);
                        $payload = app(MessageReviews::class)->resolve($who, $job, $payload);
                        if (in_array($payload['card']['kind'], ['receipt', 'work_receipt'], true)) {
                            $receipt = [$who, $payload['card'], $payload['document_status'] ?? null];
                        }
                    }
                    [$message, $retained] = $this->cards->render($job, $row, $payload);
                    $expires = $job->expires_at;
                    if (($payload['card']['kind'] ?? null) === 'work_review') {
                        $expires = min($expires, CarbonImmutable::parse($payload['card']['expires_at'])->timezone(config('app.timezone'))->toDateTimeString());
                    }
                    $profile = $this->budget->route($purpose);
                    if (! $profile || $profile['provider'] !== 'synthetic' || $profile['delivery'] !== 1
                        || strlen(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > $profile['input']
                        || $expires <= now()->toDateTimeString()
                        || (clone $query)->where('state', 'pending')->where('payload', $job->payload)->where('expires_at', '>', now())->update([
                            'state' => 'sending', 'expires_at' => $expires, 'payload' => $retained ? MessagingChannel::seal($retained) : null,
                        ]) !== 1) {
                        throw new AssistantStopped;
                    }
                    // Only a committed, zero-cost failure consumes the first delivery attempt.
                    $attempt = 'whatsapp:'.$job->delivery;
                    $retry = $recoverable && DB::table('assistant_charge_attempts')->where('company_id', $company->id)
                        ->where('attempt', hash('sha256', $attempt))->where('state', 'failed')->where('charged', 0)->exists();
                    if ($retry) {
                        $attempt .= ':retry';
                    }
                    $reservation = $this->budget->reserve($company, $actor, 'messaging', $purpose, $job->delivery, $attempt,
                        $profile['maximum_units'], $retry ? 'retry' : 'reserve', providerConsent: true, expectedProfile: $profile['id']);
                    if ($reservation !== 'HELD') {
                        throw $reservation === 'STOPPED' ? new AssistantStopped : new InvalidArgumentException;
                    }

                    $review = in_array($payload['card']['kind'] ?? null, ['review', 'choice', 'work_review'], true)
                        ? $payload['card'] : null;

                    return [$row, $message, $profile, $this->heldPolicy($company, $actor, $attempt, $purpose), $attempt, $retry, $review, isset($retained['handoff']) ? null : $receipt];
                }, 3);

                // A STOP or a grant change can commit as soon as the reservation releases its locks.
                $checkingFunding = false;
                try {
                    $destination = MessagingChannel::open($row->destination);
                    $checkingFunding = true;
                    if ($this->budget->route($purpose) !== $profile) {
                        throw new AssistantStopped;
                    }
                    $checkingFunding = false;
                    if ($proof && ! $this->enrollment->mayResume($row->sender, $row->phone, $row->created_at)) {
                        throw new AssistantStopped;
                    }
                    if ($review) {
                        app(MessageReviews::class)->requireCurrent($company, $actor, $job, $review);
                    } elseif ($receipt) {
                        [$who, $card, $previous] = $receipt;
                        $status = DB::transaction(fn () => app(MessageReviews::class)->receiptStatus($who, $card), 3);
                        if ($status !== $previous) {
                            [$message, $actions] = $this->cards->render($job, $row, ['card' => $card, 'document_status' => $status]);
                            if ($actions || strlen(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > $profile['input']) {
                                throw new AssistantStopped;
                            }
                        }
                    }
                    $this->authority->verifyRecipient($company, $actor, $row, $purpose === 'alert', isset($message['template']));
                    $checkingFunding = true;
                    if ($this->heldPolicy($company, $actor, $attempt, $purpose) !== $policy) {
                        throw new AssistantStopped;
                    }
                    $checkingFunding = false;
                    if (! (clone $query)->where('state', 'sending')->where('expires_at', '>', now())->exists()) {
                        throw new AssistantStopped;
                    }
                } catch (Throwable $e) {
                    // The adapter was never entered. Settle and reopen only the original status lookup atomically.
                    $defer = $recoverable && ! $retry && $policy['attempt_limit'] > 1 && isset($destination)
                        && $e instanceof RuntimeException && ! $e instanceof AssistantFault
                        && (! $e instanceof AssistantStopped || $checkingFunding);
                    DB::transaction(function () use ($company, $attempt, $query, $defer, $job) {
                        if ($this->budget->settle($company, $attempt, 0, failed: true) === 'SETTLED' && $defer) {
                            Outbox::defer($job, $company);
                        }
                        (clone $query)->where('state', 'sending')->update(['state' => 'suppressed', 'payload' => null]);
                    }, 3);

                    return;
                }

                try {
                    $delivery = $this->transport->deliver($destination, $message);
                    DB::transaction(function () use ($company, $delivery, $attempt, $query) {
                        if (! self::validDelivery($delivery['id'])
                            || $this->budget->settle($company, $attempt, $delivery['units']) !== 'SETTLED') {
                            throw new AssistantStopped;
                        }
                        $query->where('state', 'sending')->update(['state' => 'sent',
                            'context' => MessagingChannel::digest('context', $delivery['id'])]);
                    }, 3);
                } catch (Throwable) {
                    $this->budget->uncertain($company, $attempt);
                    DB::table('assistant_message_outbox')->where('id', $job->id)->where('state', 'sending')
                        ->update(['state' => 'uncertain', 'payload' => null]);
                }
            });
        } catch (Throwable $e) {
            if (isset($payload['inbox_id'], $payload['lookup']) && ! $e instanceof AuthorizationException
                && ! $e instanceof InvalidArgumentException && ! $e instanceof AssistantFault) {
                Outbox::defer($job);

                return;
            }
            $query->where('state', 'pending')->where('payload', $job->payload)->update(['state' => 'suppressed', 'payload' => null]);
        }
    }

    /** Compare the funded policy on both sides of commit. The exact hold already consumes its capacity.
     * @return array<string,mixed> */
    private function heldPolicy(Company $company, User $actor, string $attempt, string $purpose): array
    {
        $policy = DB::table('assistant_charge_attempts as charge')
            ->join('assistant_entitlements as shop', 'shop.company_id', '=', 'charge.company_id')
            ->join('ai_company_policies as ai', 'ai.company_id', '=', 'charge.company_id')
            ->crossJoin('assistant_platform as pool')->where('pool.id', 1)
            ->where('ai.enabled', true)->whereNotNull('pool.legacy_cutover_at')
            ->where('charge.attempt', hash('sha256', $attempt))->where('charge.state', 'held')->whereNull('charge.charged')
            ->where('charge.company_id', $company->id)->where('charge.actor_id', $actor->id)
            ->where('charge.channel', 'messaging')->where('charge.purpose', $purpose)
            ->whereColumn('shop.held', '>=', 'charge.reserved')->whereColumn('pool.held', '>=', 'charge.reserved')
            ->where('pool.verified_at', '>', now()->subHour())->where('pool.verified_at', '<=', now())
            ->where('shop.starts_on', '<=', now()->toDateString())->where('shop.ends_on', '>=', now()->toDateString())
            ->first(['pool.enabled', 'pool.alerts', 'pool.source', 'pool.ceiling', 'pool.buffer', 'pool.authority_revision',
                'shop.paid', 'shop.ceiling as shop_ceiling', 'shop.authority_revision as shop_revision',
                'ai.revision as policy_revision', 'charge.reserved', 'charge.route_digest', 'charge.attempt_limit']);
        if (! $policy || config('assistant_platform.enabled') !== true
            || $policy->source !== 'synthetic' || $policy->source !== config('assistant_platform.source')
            || ! $policy->enabled || ! $policy->paid || ($purpose === 'alert' && ! $policy->alerts)) {
            throw new AssistantStopped;
        }

        return (array) $policy;
    }
}
