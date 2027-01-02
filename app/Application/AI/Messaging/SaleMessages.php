<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantWire;
use Illuminate\Support\Facades\DB;

/** A sent button is only a proposal. The signed webhook must have consumed it into the inbox. */
final class SaleMessages
{
    /** @var array{AssistantIdentity,string,array<string,mixed>}|null */
    private static ?array $admission = null;

    public function __construct(private readonly SenderAuthority $authority) {}

    /** @param array<string,mixed> $data */
    public static function consume(AssistantIdentity $who, string $action, array $data): void
    {
        if (! DB::transactionLevel() || self::$admission !== [$who, $action, $data]) {
            throw AssistantFault::denied();
        }
        self::$admission = null;
    }

    public function process(AssistantIdentity $who, int $id): void
    {
        if (DB::transactionLevel() || self::$admission !== null || $who->channel !== 'messaging'
            || config('assistant_platform.source') !== 'synthetic'
            || ! $this->authority->current($who->company, $who->actor, $who->binding)->private_device) {
            throw AssistantFault::denied();
        }
        $query = DB::table('assistant_message_inbox')->where('id', $id)->where('binding', $who->binding);
        $event = (clone $query)->whereIn('state', ['pending', 'checking'])->where('expires_at', '>', now())->first();
        if (! $event || ! $event->payload || ($event->state === 'checking' && $event->created_at >= now()->subMinute()->toDateTimeString())) {
            return;
        }
        $command = MessagingChannel::open($event->payload);
        $action = $command['action'];
        if (! in_array($action, ['confirm', 'status'], true) || ($event->state === 'checking' && $action !== 'status')
            || ! isset($command['expected']['review_digest'])) {
            throw AssistantFault::denied();
        }
        $data = AssistantWire::parse($action, json_encode($command['data'], JSON_THROW_ON_ERROR));
        $status = $command;
        if ($action === 'confirm') {
            if ($command['expected']['review_digest'] !== $data['review_digest']) {
                throw AssistantFault::stale();
            }
            $command['lookup'] = Outbox::lookup($data);
            $status = ['action' => 'status', 'data' => $command['lookup'], 'expected' => $command['expected']];
        }
        $pending = (clone $query)->where('payload', $event->payload)->where('expires_at', $event->expires_at);
        if (MessagingChannel::claim($pending, $event, $action, $status) !== 'checking') {
            return;
        }

        $checking = $query->where('state', 'checking')->where('provider_id', $event->provider_id);
        $card = DB::transaction(function () use ($who, $checking, $event, $command, $status, $action, $data) {
            if (! $this->authority->current($who->company, $who->actor, $who->binding, true)->private_device) {
                throw AssistantFault::denied();
            }
            $row = (clone $checking)->lockForUpdate()->first();
            if (! $row || $event->expires_at <= now()->toDateTimeString() || $row->expires_at <= now()->toDateTimeString()
                || ! $row->payload || MessagingChannel::open($row->payload) !== $status) {
                return null;
            }
            $sender = AssistantIdentity::sender($who->company, $who->actor, $who->binding);
            self::$admission = [$sender, $action, $data];
            try {
                $card = app(AssistantCommands::class)->handle($sender, $action, $data);
            } finally {
                self::$admission = null;
            }
            if ($action === 'status') {
                // Close the claim while locked so a delayed poster cannot follow a known-absent reply.
                $this->reply($who, $event, $command, $card);

                return null;
            }

            return $card;
        }, 3);

        // A lost reply after posting leaves only the original read-only lookup for recovery.
        if ($card !== null) {
            DB::transaction(function () use ($who, $event, $command, $card) {
                $this->authority->requireCurrent($who->company, $who->actor, $who->binding, true);
                $this->reply($who, $event, $command, $card);
            }, 3);
        }
    }

    /** @param array<string,mixed> $command
     * @param  array<string,mixed>  $card */
    private function reply(AssistantIdentity $who, object $event, array $command, array $card): void
    {
        if (DB::table('assistant_message_inbox')->where('id', $event->id)->where('binding', $who->binding)
            ->where('state', 'checking')->where('expires_at', '>', now())->update(['state' => 'done', 'payload' => null]) === 1) {
            Outbox::reply($who->company, $who->actor, $event, $command, $card);
        }
    }
}
