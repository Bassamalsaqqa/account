<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantBudget;
use App\Application\AI\Platform\AssistantStopped;
use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        $inbox = DB::table('assistant_message_inbox')->where(fn ($q) => $q->where('state', 'pending')
            ->orWhere(fn ($q) => $q->where('state', 'checking')->where('created_at', '<', now()->subMinute())))
            ->orderBy('id')->limit($limit)->get();
        foreach ($inbox as $event) {
            $this->process($event);
        }
        foreach (DB::table('assistant_message_outbox')->where('state', 'pending')->orderBy('id')->limit($limit)->get() as $job) {
            $this->send($job);
        }
    }

    private function process(object $event): void
    {
        $query = DB::table('assistant_message_inbox')->where('id', $event->id);
        try {
            $link = DB::table('assistant_message_links')->where('binding', $event->binding)->first();
            if (! $link || ! MessagingChannel::enabled() || $event->expires_at <= now()->toDateTimeString()) {
                throw new AssistantStopped;
            }
            $this->authority->within($link, function (Company $company, User $actor) use ($event, $query) {
                $this->authority->requireCurrent($company, $actor, $event->binding);
                $command = MessagingChannel::open($event->payload);
                $data = $command['data'];
                $action = $command['action'];
                $commands = app(AssistantCommands::class);
                if (isset($data['workflow_version'])) {
                    $commands->fromMessage($company, $actor, $event->binding, 'cash', ['inbox_id' => $event->id]);

                    return;
                }
                // Losing a confirmation reply can only schedule a read of the original identity.
                $claim = $action === 'confirm' ? ['state' => 'checking', 'expires_at' => now()->addMinutes(10),
                    'payload' => MessagingChannel::seal(['action' => 'status', 'data' => Outbox::lookup($data), 'expected' => $command['expected']])]
                    : ['state' => 'claimed', 'payload' => null];
                if ((clone $query)->where('state', $event->state)->where('expires_at', '>', now())->update($claim) !== 1) {
                    return;
                }
                $card = $commands->fromMessage($company, $actor, $event->binding, $action, $data);
                DB::transaction(function () use ($company, $actor, $event, $command, $card, $query, $claim) {
                    $this->authority->requireCurrent($company, $actor, $event->binding, true);
                    if ((clone $query)->where('state', $claim['state'])->update(['state' => 'done', 'payload' => null]) === 1) {
                        Outbox::reply($company, $actor, $event, $command, $card);
                    }
                }, 3);
            });
        } catch (Throwable $e) {
            $denied = $e instanceof AuthorizationException || $e instanceof AssistantStopped;
            // Leave immutable lookup evidence for an uncertain confirmation. Never log request data.
            $query->whereIn('state', ['pending', 'claimed'])->update(['state' => $denied ? 'suppressed' : 'unavailable', 'payload' => null]);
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
            if (! $recipient || ! MessagingChannel::enabled() || $job->expires_at <= now()->toDateTimeString()) {
                throw new AssistantStopped;
            }
            $this->authority->within($recipient, function (Company $company, User $actor) use ($proof, $job, $purpose, $query) {
                $payload = MessagingChannel::open($job->payload);
                if ($purpose === 'alert') {
                    $link = $this->authority->current($company, $actor, $job->binding);
                    if ($payload['day'] !== now($company->timezone)->toDateString() || ! $this->alerts->needed($company, $actor, $link)) {
                        throw new AssistantStopped;
                    }
                }
                $attempt = 'whatsapp:'.$job->delivery;
                [$destination, $message] = DB::transaction(function () use ($proof, $job, $purpose, $payload, $company, $actor, $query, $attempt) {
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
                    if (isset($payload['card']['workflow_version'])) {
                        $who = AssistantIdentity::sender($company, $actor, $job->binding);
                        $payload = app(CashMessages::class)->forDelivery($who, $job, $payload);
                    }
                    [$message, $retained] = $this->cards->render($job, $row, $payload);
                    $destination = MessagingChannel::open($row->destination);
                    $profile = $this->budget->route($purpose);
                    if (! $profile || $profile['provider'] !== 'synthetic' || $profile['delivery'] !== 1
                        || strlen(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > $profile['input']
                        || (clone $query)->where('state', 'pending')->where('expires_at', '>', now())->update([
                            'state' => 'sending', 'payload' => $retained ? MessagingChannel::seal($retained) : null,
                        ]) !== 1
                        || $this->budget->reserve($company, $actor, 'messaging', $purpose, $job->delivery, $attempt,
                            $profile['maximum_units'], providerConsent: true, expectedProfile: $profile['id']) !== 'HELD') {
                        throw new AssistantStopped;
                    }

                    return [$destination, $message];
                }, 3);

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
        } catch (Throwable) {
            $query->where('state', 'pending')->update(['state' => 'suppressed', 'payload' => null]);
        }
    }
}
