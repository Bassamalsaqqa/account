<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Application\AI\Messaging\CashMessages;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Sales\SaleCandidates;
use App\Services\Money\MoneyActorGuard;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

final readonly class CashWorkflows
{
    public const VERSION = ['protocol_version' => 1, 'workflow_version' => 1];

    public const VERBS = ['capabilities', 'prepare', 'revise', 'confirm', 'cancel', 'status'];

    public function __construct(private AssistantOperations $operations, private PartyPayment $payments, private ExpenseTransfer $expenses) {}

    public function requireEnabled(AssistantIdentity $who): void
    {
        if (config('assistant_platform.workflows_enabled') !== true ||
            ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || (! in_array($who->channel, ['web', 'native'], true) && ! CashMessages::admits($who))) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
    }

    public function service(string $action): ExpenseTransfer|PartyPayment
    {
        return match ($action) {
            'customer.receipt','vendor.payment' => $this->payments,
            'expense.cash','account.transfer' => $this->expenses,
            default => throw AssistantFault::denied(),
        };
    }

    /** @param list<string> $permissions */
    private function authorize(AssistantIdentity $who, string $action, array $permissions, bool $view = false): void
    {
        if (! in_array($action, $this->service($action)->available($who, $permissions, $view), true)) {
            throw AssistantFault::denied();
        }
    }

    public function load(AssistantIdentity $who, string $ref): stdClass
    {
        return DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->where('operation_ref', $ref)
            ->whereIn('action_family', ['customer.receipt', 'vendor.payment', 'expense.cash', 'account.transfer'])
            ->lockForUpdate()->first() ?? throw AssistantFault::denied();
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(AssistantIdentity $who, string $verb, array $input, ?string &$documentStatus = null): array
    {
        if ($who->channel === 'messaging' && ! CashMessages::admits($who)) {
            throw AssistantFault::denied();
        }
        if ($verb === 'confirm') {
            return WorkflowApproval::confirm($who, $input, $documentStatus);
        }
        $work = ! in_array($verb, ['status', 'cancel'], true);
        if ($work) {
            $this->requireEnabled($who);
        }

        return DB::transaction(function () use ($who, $verb, $input, $work, &$documentStatus) {
            $permissions = $who->lock($work);
            if ($verb === 'capabilities') {
                return self::VERSION + $who->labels() + ['kind' => 'workflows', 'actions' => [
                    ...$this->payments->available($who, $permissions), ...$this->expenses->available($who, $permissions),
                ]];
            }
            $row = isset($input['operation_ref']) ? $this->load($who, $input['operation_ref']) : null;
            if ($verb === 'status' && $row) {
                return $this->status($who, $row, $input, $permissions, $documentStatus);
            }
            $prior = $this->operations->claim($who, 'workflows/'.$verb, $input);
            if ($verb === 'cancel' && $row) {
                $this->authorize($who, $row->action_family, $permissions, true);
                $this->operations->checkParent($row, $input, true);
                if ($row->state === 'committed') {
                    return $this->receipt($who, $row, [], $permissions, $documentStatus);
                }
                if (! in_array($row->state, ['awaiting_confirmation', 'cancelled'], true)) {
                    throw AssistantFault::conflict();
                }
                DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                    ->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]);

                return self::VERSION + ['kind' => 'status', 'state' => 'cancelled'] + Arr::only($input, ['operation_ref', 'review_ref', 'revision']);
            }
            if (! in_array($verb, ['prepare', 'revise'], true)) {
                throw AssistantFault::denied();
            }
            if ($prior) {
                $existing = $this->load($who, $prior->operation_ref);
                if ($existing->revision !== $prior->revision) {
                    throw AssistantFault::stale();
                }

                return $this->review($who, $existing, $permissions);
            }
            if ($row) {
                $this->operations->checkParent($row, $input, true);
                if ($row->state !== 'awaiting_confirmation') {
                    throw AssistantFault::stale();
                }
            }
            // The more specific "دفعت مصروف" must precede the general "دفعت" form.
            $quote = $this->expenses->prepare($who, $input['text']) ?? $this->payments->prepare($who, $input['text']);
            if (! $quote || ($row && $row->action_family !== $quote['kind'])) {
                throw new InvalidArgumentException;
            }
            $this->authorize($who, $quote['kind'], $permissions);
            $card = $this->save($who, $input['text'], $quote, $who->authority($permissions), $row);
            $this->operations->attach($who, $input['request_key'], $card);

            return $card;
        }, 3);
    }

    /** @param array<string,mixed> $quote
     * @return array<string,mixed> */
    private function save(AssistantIdentity $who, string $text, array $quote, string $authority, ?stdClass $row): array
    {
        $expires = now('UTC')->addMinutes(5);
        $terms = ['action' => $quote['kind'], 'terms' => $quote['terms']];
        $identity = ['operation_ref' => $row->operation_ref ?? (string) Str::uuid(), 'review_ref' => (string) Str::uuid(),
            'revision' => ($row->revision ?? 0) + 1, 'state' => 'awaiting_confirmation', 'review_digest' => Json::computeDigest($terms)];
        $card = self::VERSION + $who->labels() + $terms + $identity + ['kind' => 'work_review', 'action_ref' => SaleCandidates::token(),
            'expires_at' => $expires->toIso8601ZuluString()];
        // Preserve only the evidence needed to distinguish a lost revision from an
        // unknown command. No old economic payload or approval is returned to a client.
        $retired = $row ? AssistantOperations::retire($this->unpack($row, true)) : [];
        $values = $identity + ['binding' => $who->binding, 'action_family' => $quote['kind'], 'authority' => $authority, 'updated_at' => now(), 'expires_at' => $expires,
            'sealed_review' => Crypt::encryptString(json_encode(compact('text', 'quote', 'card', 'retired'), JSON_THROW_ON_ERROR))];
        if ($row) {
            $updated = DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('review_ref', $row->review_ref)->whereNull('request_key')->update($values);
            if ($updated !== 1) {
                throw AssistantFault::stale();
            }
        } else {
            DB::table('assistant_operations')->insert($values + $who->ids() + ['channel' => $who->channel, 'workspace' => $who->workspace(),
                'binding' => $who->binding, 'created_at' => now()]);
        }

        return $card;
    }

    /** @return array<string,mixed> */
    public function unpack(stdClass $row, bool $expiredAllowed = false): array
    {
        if (! $row->sealed_review || $row->state !== 'awaiting_confirmation') {
            throw AssistantFault::stale();
        }
        $data = json_decode(Crypt::decryptString($row->sealed_review), true, flags: JSON_THROW_ON_ERROR);
        $card = $data['card'];
        $this->operations->checkParent($row, $card, $expiredAllowed);
        if ($row->operation_ref !== $card['operation_ref'] || $row->review_digest !== $card['review_digest']
            || $row->action_family !== $card['action'] || $data['quote']['terms'] !== $card['terms']
            || $data['quote']['kind'] !== $card['action'] || Json::computeDigest(Arr::only($card, ['action', 'terms'])) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }

        return $data;
    }

    /** @param list<string> $permissions
     * @return array<string,mixed> */
    public function review(AssistantIdentity $who, stdClass $row, array $permissions): array
    {
        $this->authorize($who, $row->action_family, $permissions);
        if ($row->binding !== $who->binding || $row->authority !== $who->authority($permissions)) {
            throw AssistantFault::stale();
        }

        return $this->unpack($row)['card'];
    }

    /** @param array<string,mixed> $input */
    public function otherEvidence(AssistantIdentity $who, array $input): bool
    {
        if ($this->operations->otherEvidence($who, $input)) {
            return true;
        }
        foreach (['customer_payments', 'vendor_payments', 'expenses', 'money_transfers'] as $table) {
            if (DB::table($table)->where('company_id', $who->company->id)
                ->where('idempotency_key', 'assistant-work:'.$input['request_key'])->lockForUpdate()->first()) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $input
     * @param  list<string>  $permissions
     *
     * @param-out string $documentStatus
     *
     * @return array<string,mixed> */
    public function receipt(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$documentStatus = null): array
    {
        $this->authorize($who, $row->action_family, $permissions, true);
        if (! $row->sealed_receipt || $row->state !== 'committed') {
            throw AssistantFault::unavailable();
        }
        $card = json_decode(Crypt::decryptString($row->sealed_receipt), true, flags: JSON_THROW_ON_ERROR);
        foreach (['request_key', 'payload_digest', 'client_event_id', 'review_digest', 'operation_ref'] as $field) {
            if ($input && isset($input[$field]) && ! hash_equals($row->$field, $input[$field])) {
                throw AssistantFault::conflict();
            }
            if ($card[$field] !== $row->$field) {
                throw AssistantFault::unavailable();
            }
        }
        if ($card['company_id'] !== $who->company->public_id || $card['action'] !== $row->action_family
            || Json::computeDigest(Arr::only($card, ['action', 'terms'])) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }
        $documentStatus = $this->documentStatus($who, $card);

        return $card;
    }

    /** @param array<string,mixed> $card */
    public function documentStatus(AssistantIdentity $who, array $card): string
    {
        if ($card['company_id'] !== $who->company->public_id || $card['kind'] !== 'work_receipt' || $card['state'] !== 'committed') {
            throw AssistantFault::unavailable();
        }

        return $this->service($card['action'])->verify($who, $card['action'], $card['terms'], $card['document'], 'assistant-work:'.$card['request_key']);
    }

    /** @param array<string,mixed> $input
     * @param list<string> $permissions
     * @return array<string,mixed> */
    private function status(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$documentStatus = null): array
    {
        if ($row->state === 'committed') {
            return $this->receipt($who, $row, $input, $permissions, $documentStatus);
        }
        $this->authorize($who, $row->action_family, $permissions, true);
        $identity = Arr::only($input, ['operation_ref', 'request_key', 'payload_digest', 'client_event_id']);
        $result = self::VERSION + $identity + ['kind' => 'status', 'company_id' => $who->company->public_id, 'checked_at' => now('UTC')->toIso8601ZuluString()];
        $state = $row->state === 'cancelled' ? 'cancelled' : 'unknown';
        if ($row->state === 'awaiting_confirmation' && ! $row->request_key
            && ! DB::table('assistant_operation_requests')->where($who->ids())->where('request_key', $input['request_key'])->lockForUpdate()->first()
            && ! $this->otherEvidence($who, $input)) {
            $saved = $this->unpack($row, true);
            $card = $saved['card'];
            $base = self::VERSION + Arr::except($identity, ['payload_digest']);
            foreach ($saved['retired'] ?? [] as $parent) {
                if (hash_equals(Json::computeDigest($base + $parent), $input['payload_digest'])) {
                    return $result + ['state' => 'cancelled'];
                }
            }
            $proof = $base + Arr::only($card, ['review_ref', 'revision', 'review_digest', 'action_ref']);
            if (hash_equals(Json::computeDigest($proof), $input['payload_digest'])) {
                // A proof of absence can restore a retained card. Check its actual
                // accounts and allocation, even if another action of this kind is allowed.
                if ($card['action'] === 'account.transfer') {
                    $terms = $saved['quote']['private'];
                    app(MoneyActorGuard::class)->authorizeAccountTypes($who->company->id,
                        [$terms['account']['account_type'], $terms['counterparty']['account_type']]);
                } elseif ($card['terms']['allocations'] !== []
                    && ! in_array($card['action'] === 'customer.receipt' ? 'sales.invoice.view' : 'purchasing.purchase.view', $permissions, true)) {
                    throw AssistantFault::denied();
                }
                $state = 'known_absent';
                $result += Arr::only($card, ['review_ref', 'revision', 'review_digest', 'expires_at']) + ['lookup_id' => $input['lookup_id']];
            }
        }

        return $result + ['state' => $state];
    }
}
