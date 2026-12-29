<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Operations\AssistantWire;
use App\Application\AI\Platform\AssistantAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Created only after the locked, exact human confirmation has been revalidated. Never serialized. */
final class WorkflowApproval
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
        if ($this->used || DB::transactionLevel() === 0 || $this->who !== $who || $this->quote !== $quote || $key !== $this->key) {
            throw AssistantFault::denied();
        }
        $this->used = true;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function confirm(AssistantIdentity $who, array $input, ?string &$documentStatus = null): array
    {
        $input = AssistantWire::parse('workflows/confirm', json_encode($input, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($who, $input, &$documentStatus) {
            $book = app(CashWorkflows::class);
            $ops = app(AssistantOperations::class);
            $view = $who->lock(false);
            $row = $book->load($who, $input['operation_ref']);
            if ($row->state === 'committed') {
                return $book->receipt($who, $row, $input, $view, $documentStatus);
            }
            $book->requireEnabled($who);
            $permissions = $who->lock(true);
            $card = $book->review($who, $row, $permissions);
            $ops->checkParent($row, $input);
            if (! hash_equals($card['action_ref'], $input['action_ref']) || ! hash_equals($row->review_digest, $input['review_digest'])) {
                throw AssistantFault::stale();
            }
            if ($book->otherEvidence($who, $input) || $ops->claim($who, 'workflows/confirm', $input)) {
                throw AssistantFault::conflict();
            }
            $data = $book->unpack($row);
            $service = $book->service($row->action_family);
            try {
                $quote = $service->prepare($who, $data['text']);
            } catch (InvalidArgumentException) {
                throw AssistantFault::stale();
            }
            if (! $quote || $quote !== $data['quote']) {
                throw AssistantFault::stale();
            }

            $key = 'assistant-work:'.$input['request_key'];
            $approval = new self($who, $quote, $key);
            $document = $service->post($who, $quote, $key, $approval);
            if (! $approval->used || trim($document['number']) === '' || ! preg_match('/\A[^\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]{1,120}\z/u', $document['number'])
                || ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $document['id'])) {
                throw AssistantFault::unavailable();
            }
            $documentStatus = $service->verify($who, $quote['kind'], $quote['terms'], $document, $key);
            if ($documentStatus !== 'posted') {
                throw AssistantFault::unavailable();
            }
            app(AssistantAccess::class)->requireAvailable($who->company, $who->actor, $who->channel, true);
            $proof = Arr::only($input, ['client_event_id', 'request_key', 'payload_digest']);
            $receipt = CashWorkflows::VERSION + $proof + ['kind' => 'work_receipt', 'state' => 'committed',
                'operation_ref' => $row->operation_ref, 'company_id' => $who->company->public_id, 'review_digest' => $row->review_digest,
                'action' => $row->action_family, 'terms' => $quote['terms'], 'document' => Arr::only($document, ['id', 'number']),
                'posted_at' => now('UTC')->toIso8601ZuluString()];
            $changed = DB::table('assistant_operations')->where($who->ids())->where('operation_ref', $row->operation_ref)
                ->where('state', 'awaiting_confirmation')->where('review_ref', $row->review_ref)->whereNull('request_key')
                ->update($proof + ['state' => 'committed', 'sealed_review' => null, 'updated_at' => now(),
                    'sealed_receipt' => Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR))]);
            if ($changed !== 1) {
                throw AssistantFault::conflict();
            }
            $ops->attach($who, $input['request_key'], $input);
            DB::table('assistant_delivery_intents')->insert(['operation_ref' => $row->operation_ref, 'channel' => $who->channel, 'created_at' => now()]);

            return $receipt;
        }, 3);
    }
}
