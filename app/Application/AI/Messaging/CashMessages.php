<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantWire;
use App\Application\AI\Workflows\CashWorkflows;
use App\Application\AI\Workflows\ExpenseTransferText;
use App\Application\AI\Workflows\PartyPaymentInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/** Only a claimed, signed inbox row can enter a messaging workflow. No caller-supplied economic command. */
final class CashMessages
{
    private static ?AssistantIdentity $active = null;

    public function __construct(private readonly CashWorkflows $workflows, private readonly SenderAuthority $authority) {}

    public static function admits(AssistantIdentity $who): bool
    {
        return $who->channel === 'messaging' && self::$active === $who;
    }

    /** @return array<string,mixed>|null */
    public static function prepare(string $text): ?array
    {
        if (config('assistant_platform.workflows_enabled') !== true) {
            return null;
        }
        try {
            $form = ExpenseTransferText::parse($text) ?? PartyPaymentInput::parse($text);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $form ? ['family' => $form->kind, 'action' => 'prepare',
            'data' => CashWorkflows::VERSION + ['request_key' => (string) Str::uuid(), 'text' => $text]] : null;
    }

    private function requirePrivate(AssistantIdentity $who, bool $lock): void
    {
        if ($who->channel !== 'messaging' || config('assistant_platform.source') !== 'synthetic'
            || ! $this->authority->current($who->company, $who->actor, $who->binding, $lock)->private_device) {
            throw AssistantFault::denied();
        }
    }

    public function process(AssistantIdentity $who, int $id): void
    {
        if (DB::transactionLevel() || self::$active !== null) {
            throw AssistantFault::denied();
        }
        $this->requirePrivate($who, false);
        $query = DB::table('assistant_message_inbox')->where('id', $id)->where('binding', $who->binding);
        $event = (clone $query)->where('expires_at', '>', now())->whereIn('state', ['pending', 'checking'])->first();
        if (! $event || ! $event->payload || ($event->state === 'checking' && $event->created_at >= now()->subMinute()->toDateTimeString())) {
            return;
        }
        $command = MessagingChannel::open($event->payload);
        $action = $command['action'];
        if (! in_array($action, ['prepare', 'revise', 'confirm', 'cancel', 'status'], true)
            || ($event->state === 'checking' && $action !== 'status')) {
            throw AssistantFault::denied();
        }
        $data = AssistantWire::parse('workflows/'.$action, json_encode($command['data'], JSON_THROW_ON_ERROR));
        $lookup = match ($action) {
            'confirm' => CashWorkflows::VERSION + Outbox::lookup($data),
            'status' => $data,
            default => null,
        };
        $claim = MessagingChannel::claim($query, $event, $action, ['data' => $lookup]);
        if ($claim === null) {
            return;
        }

        $card = DB::transaction(function () use ($who, $action, $data, $query, $claim, $event) {
            $who->lock(! in_array($action, ['cancel', 'status'], true));
            $this->requirePrivate($who, true);
            if (! (clone $query)->where('state', $claim)->lockForUpdate()->first()
                || $event->expires_at <= now()->toDateTimeString()) {
                throw AssistantFault::stale();
            }

            return $this->execute($who, $action, $data);
        }, 3);

        DB::transaction(function () use ($who, $event, $claim, $query, $card, $lookup) {
            $this->requirePrivate($who, true);
            if ((clone $query)->where('state', $claim)->where('expires_at', '>', now())->update(['state' => 'done', 'payload' => null]) !== 1) {
                return;
            }
            $expires = now()->addMinutes(10);
            // The status proof outlives the approval. An unexpired retry is capped again when rendered.
            if (isset($card['expires_at']) && $card['state'] !== 'known_absent') {
                $expires = $expires->min(CarbonImmutable::parse($card['expires_at']));
            }
            $reference = CashWorkflows::VERSION + Arr::only($card, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'kind', 'state']);
            Outbox::invalidate($who->binding, 'reply', $card['operation_ref']);
            Outbox::enqueue($who->binding, 'reply', $event->provider_id, [
                'card' => $reference, 'lookup' => $lookup,
            ], $expires->toDateTimeString());
        }, 3);
    }

    /** Keep the admitted identity private even from the caller that requested the inbox drain.
     * @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function execute(AssistantIdentity $who, string $action, array $data, ?string &$documentStatus = null): array
    {
        if (self::$active !== null) {
            throw AssistantFault::denied();
        }
        $sender = AssistantIdentity::sender($who->company, $who->actor, $who->binding);
        self::$active = $sender;
        try {
            return $this->workflows->handle($sender, $action, $data, $documentStatus);
        } finally {
            self::$active = null;
        }
    }

    /** Resolve the canonical result again under delivery locks. Never render a queued financial snapshot.
     * @param array<string,mixed> $payload
     * @return array<string,mixed> */
    public function forDelivery(AssistantIdentity $who, object $job, array $payload): array
    {
        $this->requirePrivate($who, true);
        $ref = $payload['card'];
        $lookup = $payload['lookup'];
        if ($job->operation !== $ref['operation_ref'] || $job->revision !== ($ref['revision'] ?? null)
            || ($lookup && $lookup['operation_ref'] !== $job->operation)) {
            throw AssistantFault::denied();
        }
        $review = in_array($ref['state'], ['awaiting_confirmation', 'known_absent'], true);
        $permissions = $who->lock($review);
        $row = $this->workflows->load($who, $job->operation);
        if ($row->binding !== $who->binding) {
            throw AssistantFault::denied();
        }
        if ($lookup !== null) {
            $status = $this->execute($who, 'status', AssistantWire::parse('workflows/status', json_encode($lookup, JSON_THROW_ON_ERROR)), $documentStatus);
            if ($status['kind'] === 'work_receipt') {
                return ['card' => $status + $who->labels(), 'document_status' => $documentStatus];
            }
            if ($status['state'] === 'cancelled') {
                return ['card' => $status];
            }
            if ($status['state'] === 'unknown') {
                return ['card' => $status, 'lookup' => $lookup];
            }
            if ($status['state'] !== 'known_absent' || $ref['state'] !== 'known_absent'
                || $status['lookup_id'] !== $lookup['lookup_id'] || $status['revision'] !== $ref['revision']
                || $status['review_ref'] !== $ref['review_ref'] || $status['review_digest'] !== $ref['review_digest']) {
                throw AssistantFault::stale();
            }
            if (CarbonImmutable::parse($status['expires_at'])->lte(now())) {
                return ['card' => $status];
            }
        } elseif ($row->state === 'committed' && $ref['kind'] === 'work_receipt') {
            $receipt = $this->workflows->receipt($who, $row, [], $permissions, $documentStatus);

            return ['card' => $receipt + $who->labels(), 'document_status' => $documentStatus];
        } elseif ($row->state === 'cancelled' && $ref['state'] === 'cancelled') {
            return ['card' => $ref];
        } elseif ($ref['state'] !== 'awaiting_confirmation'
            || DB::table('assistant_message_outbox')->where('binding', $who->binding)->where('operation', $job->operation)
                ->where('revision', $job->revision)->where('id', '<', $job->id)->exists()) {
            // Only exact absence evidence can authorize a second delivery of the same revision.
            throw AssistantFault::stale();
        }
        if (config('assistant_platform.workflows_enabled') !== true) {
            throw AssistantFault::stale();
        }
        $card = $this->currentReview($who, $row, $permissions);
        foreach (['review_ref', 'revision', 'review_digest'] as $field) {
            if ($ref[$field] !== $card[$field]) {
                throw AssistantFault::stale();
            }
        }

        return ['card' => $card, 'retry' => $lookup];
    }

    /** @param list<string> $permissions
     * @return array<string,mixed> */
    public function currentReview(AssistantIdentity $who, stdClass $row, array $permissions): array
    {
        $card = $this->workflows->review($who, $row, $permissions);
        $saved = $this->workflows->unpack($row);
        $labels = $who->labels();
        if ($card['company'] !== $labels['company'] || $card['actor'] !== $labels['actor']
            || $this->workflows->service($card['action'])->prepare($who, $saved['text']) !== $saved['quote']) {
            throw AssistantFault::stale();
        }

        return $card;
    }
}
