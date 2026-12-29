<?php

declare(strict_types=1);

namespace App\Application\AI\Profiles;

use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Messaging\Outbox;
use App\Application\AI\Messaging\SenderAuthority;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Sales\SaleQuote;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class Handoff
{
    public function __construct(private AssistantOperations $operations, private SaleQuote $quotes) {}

    private function pending(AssistantIdentity $who): Builder
    {
        return DB::table('assistant_operations')->where($who->ids())
            ->where('action_family', 'sale.cash.partial')->whereIn('state', ['needs_choice', 'awaiting_confirmation'])->whereNull('request_key')
            ->whereNotNull('sealed_review')->where('expires_at', '>', now('UTC'));
    }

    private function current(AssistantIdentity $who, stdClass $row): void
    {
        if ($row->channel === 'messaging') {
            app(SenderAuthority::class)->requireCurrent($who->company, $who->actor, $row->binding, true);
        }
    }

    /** @return list<array<string,mixed>> */
    public function workspace(AssistantIdentity $who, ?string $only = null): array
    {
        $pending = [];
        $rows = $this->pending($who)->when($only, fn ($q) => $q->where('operation_ref', $only)->where('channel', 'messaging'))->select('operation_ref', 'review_ref', 'revision', 'channel', 'state', 'expires_at', 'binding')
            ->orderByDesc('updated_at')->orderBy('operation_ref')->limit(8)->get();
        foreach ($rows as $row) {
            try {
                $this->current($who, $row);
            } catch (AuthorizationException) {
                continue;
            }
            $pending[] = Arr::except((array) $row, ['binding', 'expires_at']) +
                ['expires_at' => Carbon::parse($row->expires_at, 'UTC')->toIso8601ZuluString()];
        }

        return $pending;
    }

    private function proposal(AssistantIdentity $who, string $ref): stdClass
    {
        $row = $this->pending($who)->where('operation_ref', $ref)->lockForUpdate()->first();
        if (! $row) {
            throw AssistantFault::stale();
        }
        $this->current($who, $row);

        return $row;
    }

    private function destination(AssistantIdentity $who): string
    {
        return hash('sha256', implode('|', [$who->channel, $who->binding, $who->workspace()]));
    }

    /** Mint only for the requesting, freshly authenticated destination.
     * @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function issue(AssistantIdentity $who, array $input, bool $replay): array
    {
        if ($input['destination'] !== $who->channel) {
            throw AssistantFault::denied();
        }
        $row = $this->proposal($who, $input['operation_ref']);
        $this->operations->checkParent($row, $input);
        $key = ['operation_ref' => $row->operation_ref];
        $ticket = DB::table('assistant_handoffs')->where($key);
        $destination = $this->destination($who);
        $identity = [$row->operation_ref, $row->review_ref, $row->revision, $destination, $input['request_key']];
        $token = rtrim(strtr(base64_encode(hash_hmac('sha256', 'assistant-handoff|'.json_encode($identity, JSON_THROW_ON_ERROR), app('encrypter')->getKey(), true)), '+/', '-_'), '=');
        $hash = hash('sha256', $token);
        if ($replay) {
            $existing = $ticket->where('ticket_hash', $hash)->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
            if (! $existing) {
                throw AssistantFault::stale();
            }
            $expires = Carbon::parse($existing->expires_at, 'UTC');
        } else {
            $expires = now('UTC')->addMinute()->min(Carbon::parse($row->expires_at, 'UTC'));
            DB::table('assistant_handoffs')->updateOrInsert($key, [
                'request_key' => $input['request_key'], 'ticket_hash' => $hash, 'review_ref' => $row->review_ref,
                'revision' => $row->revision, 'destination' => $destination, 'expires_at' => $expires,
            ]);
        }

        return $key + ['kind' => 'handoff', 'destination' => $who->channel, 'handoff_ref' => $token, 'expires_at' => $expires->toIso8601ZuluString()];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function resume(AssistantIdentity $who, array $input, string $authority): array
    {
        $row = $this->proposal($who, $input['operation_ref']);
        $query = DB::table('assistant_handoffs')->where('operation_ref', $row->operation_ref)
            ->where('destination', $this->destination($who))->where('expires_at', '>', now('UTC'));
        $ticket = $query->lockForUpdate()->first();
        if (! $ticket || ! hash_equals($ticket->ticket_hash, hash('sha256', $input['handoff_ref']))) {
            throw AssistantFault::stale();
        }
        $this->operations->checkParent($row, (array) $ticket);
        $quote = $this->quotes->revise($who->company, $who->actor, $this->operations->unpack($row)['quote'], ['kind' => 'refresh']);
        if ($query->delete() !== 1) {
            throw AssistantFault::stale();
        }

        return $this->operations->save($who, $quote, $authority, $row);
    }

    public function discard(AssistantIdentity $who): void
    {
        MessagingChannel::discardInstructions($who);
        $rows = DB::table('assistant_operations')->where($who->ids());
        DB::table('assistant_handoffs')->whereIn('operation_ref', (clone $rows)->select('operation_ref'))->delete();
        $rows->whereIn('state', ['needs_choice', 'awaiting_confirmation'])->whereNull('request_key');
        Outbox::discardReviews((clone $rows)->select('operation_ref'));
        $rows->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]);
    }
}
