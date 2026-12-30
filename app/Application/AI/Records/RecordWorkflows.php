<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Sales\SaleCandidates;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** An editable proposal and a saved business record have separate lifetimes. */
final readonly class RecordWorkflows
{
    public const VERBS = ['capabilities', 'prepare', 'revise', 'confirm', 'cancel', 'status'];

    private const MASTERS = ['customer.create', 'vendor.create', 'product.create'];

    private const DRAFTS = ['sale.draft', 'quotation.draft'];

    private const PARENT = ['operation_ref', 'review_ref', 'revision'];

    public function __construct(private AssistantOperations $operations, private MasterRecords $masters, private SalesDrafts $drafts, private QuotationConversion $conversion, private PartyEdits $parties) {}

    public function requireEnabled(AssistantIdentity $who, RecordProfile $profile): void
    {
        if (config('assistant_platform.records_enabled') !== true || config('assistant_platform.workflows_enabled') !== true
            || ($profile === RecordProfile::Updates && config('assistant_platform.updates_enabled') !== true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || ! in_array($who->channel, ['web', 'native'], true)) {
            throw new AssistantFault(404, 'NOT_FOUND');
        }
    }

    /** @param list<string> $permissions */
    public function service(AssistantIdentity $who, string $action, array $permissions, bool $view = false): MasterRecords|SalesDrafts|QuotationConversion|PartyEdits
    {
        $service = match (true) {
            $action === 'quotation.convert' => $this->conversion,
            in_array($action, ['customer.edit', 'vendor.edit'], true) => $this->parties,
            in_array($action, self::MASTERS, true) => $this->masters,
            in_array($action, self::DRAFTS, true) => $this->drafts,
            default => throw AssistantFault::denied(),
        };
        if (! in_array($action, $service->available($who, $permissions, $view), true)) {
            throw AssistantFault::denied();
        }

        return $service;
    }

    public function load(AssistantIdentity $who, string $ref, RecordProfile $profile): stdClass
    {
        return DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->where('operation_ref', $ref)
            ->whereIn('action_family', $profile === RecordProfile::Updates ? ['quotation.convert', 'customer.edit', 'vendor.edit'] : [...self::MASTERS, ...self::DRAFTS])
            ->lockForUpdate()->first() ?? throw AssistantFault::denied();
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function handle(AssistantIdentity $who, string $verb, array $input, ?string &$recordStatus = null): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)) {
            throw AssistantFault::denied();
        }
        if ($verb === 'confirm') {
            return RecordApproval::confirm($who, $input, $recordStatus);
        }
        $work = ! in_array($verb, ['cancel', 'status'], true);
        if ($work) {
            $this->requireEnabled($who, RecordProfile::of($input));
        }

        return DB::transaction(function () use ($who, $verb, $input, $work, &$recordStatus) {
            $profile = RecordProfile::of($input);
            $permissions = $who->lock($work);
            if ($verb === 'capabilities') {
                $actions = $profile === RecordProfile::Updates
                    ? [...$this->conversion->available($who, $permissions), ...$this->parties->available($who, $permissions)]
                    : [...$this->masters->available($who, $permissions), ...$this->drafts->available($who, $permissions)];

                return $profile->version() + $who->labels() + ['kind' => 'record_capabilities', 'actions' => $actions];
            }
            $row = isset($input['operation_ref']) ? $this->load($who, $input['operation_ref'], $profile) : null;
            if ($verb === 'status' && $row) {
                return $this->status($who, $row, $input, $permissions, $recordStatus);
            }
            $prior = $this->operations->claim($who, $profile->value.'/'.$verb, $input);
            if ($verb === 'cancel' && $row) {
                $this->operations->checkParent($row, $input, true);
                if ($row->state === 'committed') {
                    return $this->result($who, $row, [], $permissions, $recordStatus);
                }
                $this->service($who, $row->action_family, $permissions, true);
                if ($row->request_key !== null || ! in_array($row->state, ['awaiting_confirmation', 'cancelled'], true)) {
                    throw AssistantFault::conflict();
                }
                DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                    ->whereNull('request_key')->update(['state' => 'cancelled', 'sealed_review' => null, 'updated_at' => now()]);
                $this->operations->attach($who, $input['request_key'], $input);

                return $profile->version() + Arr::only($input, self::PARENT) + ['kind' => 'record_status', 'state' => 'cancelled'];
            }
            if (! in_array($verb, ['prepare', 'revise'], true) || $profile !== RecordProfile::forAction($input['action'])) {
                throw AssistantFault::denied();
            }
            $service = $this->service($who, $input['action'], $permissions);
            $authority = $who->authority($permissions);
            if ($prior) {
                $saved = $this->load($who, $prior->operation_ref, $profile);
                if ($saved->revision !== $prior->revision || $saved->action_family !== $input['action']) {
                    throw AssistantFault::stale();
                }

                // Recover a lost edit with its original expiry. This never renews the approval.
                return $this->current($who, $saved, $authority, $verb === 'revise')['card'];
            }
            $previous = null;
            if ($row) {
                // An exact edit can request a fresh review after expiry. Saving never can.
                $this->operations->checkParent($row, $input, true);
                if ($row->action_family !== $input['action']) {
                    throw AssistantFault::stale();
                }
                $previous = $this->current($who, $row, $authority, true);
            }
            $quote = $service->prepare($who, $input['action'], $input['form']);
            if ($previous) {
                $this->checkSelections($previous['quote'], $quote);
            }
            $card = $this->review($who, $input['form'], $quote, $authority, $row, $previous ? AssistantOperations::retire($previous) : []);
            $this->operations->attach($who, $input['request_key'], $card);

            return $card;
        }, 3);
    }

    /** The same selector must retain its identity even if another line is removed.
     * @param array<string,mixed> $oldQuote
     * @param array<string,mixed> $newQuote */
    private function checkSelections(array $oldQuote, array $newQuote): void
    {
        $before = $oldQuote['terms'];
        $after = $newQuote['terms'];
        if (in_array($newQuote['action'], ['customer.edit', 'vendor.edit'], true)) {
            $same = ['party', 'code', 'before', 'currency'];
            if (Arr::only($before, $same) !== Arr::only($after, $same)
                || $oldQuote['private']['source'] !== $newQuote['private']['source']) {
                throw AssistantFault::stale();
            }

            return;
        }
        if ($newQuote['action'] === 'quotation.convert') {
            // A revision may change the warehouse and refresh the draft dates only.
            $same = ['source', 'customer', 'currency', 'document_locale', 'lines', 'subtotal', 'tax_amount', 'total'];
            if ($before['form']['quotation_number'] !== $after['form']['quotation_number']
                || Arr::only($before, $same) !== Arr::only($after, $same)
                || $oldQuote['private']['lines'] !== $newQuote['private']['lines']
                || $oldQuote['private']['customer_snapshot'] !== $newQuote['private']['customer_snapshot']
                || $oldQuote['private']['company_snapshot'] !== $newQuote['private']['company_snapshot']
                || ($before['form']['warehouse'] === $after['form']['warehouse'] && $before['warehouse']['id'] !== $after['warehouse']['id'])) {
                throw AssistantFault::stale();
            }

            return;
        }
        if (isset($before['unit']) && $before['unit_code'] === $after['unit_code'] && $before['unit']['id'] !== $after['unit']['id']) {
            throw AssistantFault::stale();
        }
        foreach (['customer', 'warehouse'] as $field) {
            if (isset($before[$field]) && $before['form'][$field] === $after['form'][$field] && $before[$field]['id'] !== ($after[$field]['id'] ?? null)) {
                throw AssistantFault::stale();
            }
        }
        foreach ($after['form']['lines'] ?? [] as $i => $line) {
            foreach ($before['form']['lines'] as $j => $old) {
                $sameProduct = $old['product'] === $line['product'];
                $sameUnit = $old['unit_code'] === $line['unit_code'] && ($sameProduct || $line['unit_code'] !== null);
                $sameTax = $old['tax_code'] !== null && $old['tax_code'] === $line['tax_code'];
                if (($sameTax && $oldQuote['private']['data']['lines'][$j]['tax_rate_id'] !== $newQuote['private']['data']['lines'][$i]['tax_rate_id'])
                    || ($sameProduct && $before['lines'][$j]['product']['id'] !== $after['lines'][$i]['product']['id'])
                    || ($sameUnit && $before['lines'][$j]['unit']['id'] !== $after['lines'][$i]['unit']['id'])) {
                    throw AssistantFault::stale();
                }
            }
        }
    }

    /** @param array<string,mixed> $form
     * @param array<string,mixed> $quote
     * @param list<array<string,mixed>> $retired
     * @return array<string,mixed> */
    private function review(AssistantIdentity $who, array $form, array $quote, string $authority, ?stdClass $row, array $retired): array
    {
        $terms = Arr::only($quote, ['action', 'terms']);
        $expires = now('UTC')->addMinutes(5);
        $identity = ['operation_ref' => $row->operation_ref ?? (string) Str::uuid(), 'review_ref' => (string) Str::uuid(),
            'revision' => ($row->revision ?? 0) + 1, 'state' => 'awaiting_confirmation', 'review_digest' => Json::computeDigest($terms)];
        $card = RecordProfile::forAction($quote['action'])->version() + $who->labels() + $terms + $identity + ['kind' => 'record_review', 'action_ref' => SaleCandidates::token(),
            'expires_at' => $expires->toIso8601ZuluString()];
        $values = $identity + ['binding' => $who->binding, 'action_family' => $quote['action'], 'authority' => $authority,
            'updated_at' => now(), 'expires_at' => $expires, 'sealed_review' => Crypt::encryptString(json_encode(
                compact('form', 'quote', 'card', 'retired'), JSON_THROW_ON_ERROR))];
        if ($row) {
            if (DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('review_ref', $row->review_ref)->where('state', 'awaiting_confirmation')->whereNull('request_key')->update($values) !== 1) {
                throw AssistantFault::stale();
            }
        } else {
            DB::table('assistant_operations')->insert($who->ids() + $values + [
                'channel' => $who->channel, 'workspace' => $who->workspace(), 'created_at' => now(),
            ]);
        }

        return $card;
    }

    /** @return array<string,mixed> */
    public function current(AssistantIdentity $who, stdClass $row, string $authority, bool $expiredAllowed = false): array
    {
        if ($who->binding !== $row->binding || ! hash_equals($row->authority, $authority)) {
            throw AssistantFault::stale();
        }

        return $this->unpack($row, $expiredAllowed);
    }

    /** @return array<string,mixed> */
    private function unpack(stdClass $row, bool $expiredAllowed): array
    {
        if ($row->state !== 'awaiting_confirmation' || ! $row->sealed_review || $row->request_key !== null) {
            throw AssistantFault::stale();
        }
        $saved = json_decode(Crypt::decryptString($row->sealed_review), true, flags: JSON_THROW_ON_ERROR);
        $card = $saved['card'];
        $this->operations->checkParent($row, $card, $expiredAllowed);
        if (RecordProfile::of($card) !== RecordProfile::forAction($row->action_family)
            || $card['operation_ref'] !== $row->operation_ref || $card['action'] !== $row->action_family
            || $card['review_digest'] !== $row->review_digest || $card['terms'] !== $saved['quote']['terms']
            || $card['action'] !== $saved['quote']['action'] || $card['kind'] !== 'record_review'
            || Json::computeDigest(Arr::only($card, ['action', 'terms'])) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }

        return $saved;
    }

    /** @param array<string,mixed> $input
     * @param  list<string>  $permissions
     *
     * @param-out string $recordStatus
     *
     * @return array<string,mixed> */
    public function result(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$recordStatus): array
    {
        $service = $this->service($who, $row->action_family, $permissions, true);
        if ($row->state !== 'committed' || ! $row->sealed_receipt) {
            throw AssistantFault::unavailable();
        }
        $saved = json_decode(Crypt::decryptString($row->sealed_receipt), true, flags: JSON_THROW_ON_ERROR);
        $card = $saved['card'];
        foreach (['request_key', 'client_event_id', 'payload_digest', 'review_digest', ...self::PARENT] as $key) {
            if (isset($input[$key]) && $input[$key] !== $row->$key) {
                throw AssistantFault::conflict();
            }
            if ($card[$key] !== $row->$key) {
                throw AssistantFault::unavailable();
            }
        }
        if (RecordProfile::of($card) !== RecordProfile::forAction($row->action_family)
            || $card['company_id'] !== $who->company->public_id || $card['action'] !== $row->action_family
            || $card['state'] !== 'saved' || $card['kind'] !== 'record_result'
            || Json::computeDigest(['action' => $card['action'], 'terms' => $saved['terms']]) !== $row->review_digest) {
            throw AssistantFault::unavailable();
        }
        $recordStatus = $service instanceof SalesDrafts || $service instanceof QuotationConversion
            ? $service->lifecycle($who, $card['action'], $saved['terms'], $card['record'], $saved['line_evidence'] ?? [])
            : $service->lifecycle($who, $card['action'], $saved['terms'], $card['record']);

        return $card;
    }

    /** @param array<string,mixed> $input
     * @param list<string> $permissions
     * @return array<string,mixed> */
    private function status(AssistantIdentity $who, stdClass $row, array $input, array $permissions, ?string &$recordStatus): array
    {
        if ($row->state === 'committed') {
            return $this->result($who, $row, $input, $permissions, $recordStatus);
        }
        $this->service($who, $row->action_family, $permissions, true);
        $identity = Arr::only($input, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
        $version = RecordProfile::of($input)->version();
        $result = $version + $identity + ['kind' => 'record_status', 'company_id' => $who->company->public_id,
            'checked_at' => now('UTC')->toIso8601ZuluString()];
        if ($row->state === 'cancelled' && $row->request_key === null) {
            return $result + ['state' => 'cancelled'];
        }
        if ($row->state === 'awaiting_confirmation' && ! $row->request_key
            && ! DB::table('assistant_operation_requests')->where($who->ids())->where('request_key', $input['request_key'])->lockForUpdate()->first()
            && ! $this->operations->otherEvidence($who, $input)) {
            $saved = $this->unpack($row, true);
            $base = $version + Arr::except($identity, ['payload_digest']);
            foreach ($saved['retired'] as $proof) {
                if (hash_equals(Json::computeDigest($base + $proof), $input['payload_digest'])) {
                    return $result + ['state' => 'cancelled'];
                }
            }
            $card = $saved['card'];
            $proof = Arr::only($card, ['review_ref', 'revision', 'review_digest', 'action_ref']);
            if (hash_equals(Json::computeDigest($base + $proof), $input['payload_digest'])) {
                return $result + ['state' => 'known_absent', 'lookup_id' => $input['lookup_id']]
                    + Arr::only($card, ['review_ref', 'revision', 'review_digest', 'expires_at']);
            }
        }

        return $result + ['state' => 'unknown'];
    }
}
