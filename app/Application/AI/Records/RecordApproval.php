<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Operations\AssistantWire;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\TenantWriteAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** A single human decision. Posting requires an approval for the same command profile. */
final class RecordApproval
{
    private bool $used = false;

    /** @param array<string,mixed> $quote */
    private function __construct(private readonly AssistantIdentity $who, private readonly array $quote, private readonly string $key) {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw AssistantFault::denied();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw AssistantFault::denied();
    }

    /** @param array<string,mixed> $quote */
    public function consume(AssistantIdentity $who, array $quote, string $key): void
    {
        $this->consumeFor($who, $quote, $key, null);
    }

    /** @param array<string,mixed> $quote */
    public function consumePost(AssistantIdentity $who, array $quote, string $key, RecordProfile $profile): void
    {
        if (! $profile->posts()) {
            throw AssistantFault::denied();
        }
        $this->consumeFor($who, $quote, $key, $profile);
    }

    /** @param array<string,mixed> $quote */
    private function consumeFor(AssistantIdentity $who, array $quote, string $key, ?RecordProfile $post): void
    {
        $profile = RecordProfile::forAction($this->quote['action']);
        if (($profile->posts() ? $profile : null) !== $post
            || $this->used || ! DB::transactionLevel() || $who !== $this->who || $quote !== $this->quote || $key !== $this->key) {
            throw AssistantFault::denied();
        }
        $this->used = true;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function confirm(AssistantIdentity $who, array $input, ?string &$recordStatus = null): array
    {
        $profile = RecordProfile::of($input);
        $input = AssistantWire::parse($profile->value.'/confirm', json_encode($input, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($who, $input, $profile, &$recordStatus) {
            $book = app(RecordWorkflows::class);
            $ops = app(AssistantOperations::class);
            $view = $who->lock(false);
            $row = $book->load($who, $input['operation_ref'], $profile, $input);
            if ($row->state === 'committed') {
                return $book->result($who, $row, $input, $view, $recordStatus);
            }
            $book->requireEnabled($who, $profile);
            $permissions = $who->lock(true);
            app(TenantWriteAccess::class)->assertWritable($who->company->id);
            $service = $book->service($who, $row->action_family, $permissions);
            $ops->checkParent($row, $input);
            $saved = $book->current($who, $row, $permissions);
            if (! hash_equals($saved['card']['action_ref'], $input['action_ref']) || ! hash_equals($row->review_digest, $input['review_digest'])) {
                throw AssistantFault::stale();
            }
            if ($book->otherEvidence($who, $input) || $ops->claim($who, $profile->value.'/confirm', $input)) {
                throw AssistantFault::conflict();
            }
            try {
                $quote = match (true) {
                    $service instanceof MasterRecords => $service->prepare($who, $row->action_family, $saved['form'], $saved['quote']['private']['unit_locale'] ?? null),
                    $service instanceof SalesDrafts => $service->prepare($who, $row->action_family, $saved['form'], $saved['quote']['private']['handoff'] ?? []),
                    $service instanceof ExistingDrafts => $service->prepare($who, $row->action_family, $saved['form'], $saved['quote']['private']['reselect_lines'] ?? []),
                    default => $service->prepare($who, $row->action_family, $saved['form']),
                };
            } catch (InvalidArgumentException) {
                throw AssistantFault::stale();
            }
            if ($quote !== $saved['quote']) {
                throw AssistantFault::stale();
            }
            // Resolving current catalogue data can wait for another writer.
            $ops->checkParent($row, $input);
            $key = RecordWorkflows::key($input['request_key']);
            $approval = new self($who, $quote, $key);
            $record = $service instanceof PostedRecord
                ? $service->post($who, $quote, $key, $approval)
                : $service->save($who, $quote, $key, $approval);
            if (! $approval->used || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $record['id'])
                || ($record['number'] !== null && ! preg_match('/^(?=.*\S)[^\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]{1,120}$/uD', $record['number']))) {
                throw AssistantFault::unavailable();
            }
            $isDocument = $service instanceof DocumentRecord;
            $evidence = $isDocument ? $service::receiptEvidence($quote) : [];
            $recordStatus = RecordWorkflows::lifecycle($service, $who, $row->action_family, $quote['terms'], $record, $input['request_key'], $evidence);
            $expected = match (true) {
                $service instanceof QuotationStatus => QuotationStatus::target($row->action_family),
                $service instanceof PostedRecord => 'posted',
                $isDocument => 'draft',
                default => 'active',
            };
            if ($recordStatus !== $expected) {
                throw AssistantFault::unavailable();
            }
            app(AssistantAccess::class)->requireAvailable($who->company, $who->actor, $who->channel, true);
            $proof = Arr::only($input, ['request_key', 'client_event_id', 'payload_digest']);
            $card = $profile->version() + $proof + Arr::only($input, ['operation_ref', 'review_ref', 'revision', 'review_digest']) + [
                'kind' => 'record_result', 'state' => 'saved', 'company_id' => $who->company->public_id,
                'action' => $row->action_family, 'record' => $record, 'saved_at' => now('UTC')->toIso8601ZuluString(),
            ];
            $receipt = ['card' => $card, 'terms' => $quote['terms']];
            if ($isDocument || $service instanceof DocumentPosting) {
                $receipt['line_evidence'] = $service instanceof DocumentPosting ? $service->receiptEvidence() : $evidence;
            }
            $handoff = $quote['private']['handoff'] ?? $quote['private']['proposed']['private']['handoff'] ?? [];
            if ($handoff && in_array($row->action_family, ['sale.draft', 'sale.edit'], true)) {
                $receipt['handoff'] = $handoff;
            }
            $sealed = Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $link = $profile->usesDraftSource() ? ['draft_source_ref' => $quote['terms']['source']['operation_ref'], 'draft_source_digest' => null] : [];
            $changed = DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('state', 'awaiting_confirmation')->where('review_ref', $row->review_ref)->whereNull('request_key')
                ->update($proof + $link + ['state' => 'committed', 'sealed_review' => null, 'updated_at' => now(), 'sealed_receipt' => $sealed]);
            if ($changed !== 1) {
                throw AssistantFault::conflict();
            }
            $ops->attach($who, $input['request_key'], $input);
            DB::table('assistant_delivery_intents')->insert(['operation_ref' => $row->operation_ref, 'channel' => $who->channel, 'created_at' => now()]);

            return $card;
        }, 3);
    }
}
