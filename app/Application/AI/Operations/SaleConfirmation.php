<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Application\AI\Messaging\SaleMessages;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Sales\SaleQuote;
use App\Models\Company;
use App\Models\MobileEventReceipt;
use App\Models\User;
use App\Support\Mobile\Contract\Revision3\OnlineSaleIntentProfile;
use App\Support\Mobile\Receipt\MobileEventReceiptManager;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;

/** This capability never crosses the transaction that consumes it or reaches a client. */
final class SaleConfirmation
{
    private bool $consumed = false;

    /** @param array<string,mixed> $input
     * @param  array<string,mixed>  $quote
     */
    private function __construct(private readonly AssistantIdentity $who, private readonly array $input, private readonly array $quote) {}

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function execute(AssistantIdentity $who, array $input): array
    {
        if ($who->channel === 'messaging') {
            SaleMessages::consume($who, 'confirm', $input);
        }
        $input = AssistantWire::parse('confirm', json_encode($input, JSON_THROW_ON_ERROR));
        $result = DB::transaction(function () use ($who, $input) {
            $ops = app(AssistantOperations::class);
            $permissions = $who->lock(false);
            $who->requireSale($permissions, true);
            $row = $ops->load($who, $input['operation_ref']);
            if ($row->request_key !== null) {
                return $ops->status($who, $row, $input);
            }
            $approval = self::authorize($who, $input, $row, $permissions);
            if ($who->device) {
                // The ordinary device receipt manager must own the root transaction.
                return $approval;
            }
            $ops->claim($who, 'confirm', $input);
            $posted = app(SaleQuote::class)->post($who->company, $who->actor, $approval->quote, $input['request_key'], $approval);

            return $approval->finish($posted['invoice_id'], $posted['payment_id']);
        }, 3);
        if (! $result instanceof self) {
            return $result;
        }
        app(MobileEventReceiptManager::class)->recordOrReplay($who->company->id, $input['client_event_id'],
            (string) $who->token?->token_hash, 2, 'v2_online_sale_intent', $result->canonicalIntent(), $result);

        return DB::transaction(function () use ($who, $input) {
            $who->requireSale($who->lock(false), true);
            $ops = app(AssistantOperations::class);

            return $ops->status($who, $ops->load($who, $input['operation_ref']), $input);
        });
    }

    /** @param array<string,mixed> $input
     * @param  list<string>  $permissions
     */
    private static function authorize(AssistantIdentity $who, array $input, stdClass $row, array $permissions): self
    {
        $ops = app(AssistantOperations::class);
        $who->requireSale($permissions);
        if (! in_array('ai.assistant.use', $permissions, true)) {
            throw AssistantFault::denied();
        }
        app(AssistantAccess::class)->requireAvailable($who->company, $who->actor, $who->channel, true);
        $ops->checkParent($row, $input);
        if ($row->state !== 'awaiting_confirmation' || $row->authority !== $who->authority($permissions)
            || $row->binding !== $who->binding || $row->review_digest !== $input['review_digest']) {
            throw AssistantFault::stale();
        }
        $sealed = $ops->unpack($row);
        if (! hash_equals($sealed['card']['action_ref'], $input['action_ref'])) {
            throw AssistantFault::stale();
        }
        if ($ops->otherEvidence($who, $input)) {
            throw AssistantFault::conflict();
        }

        return new self($who, $input, $sealed['quote']);
    }

    /** @param array<string,mixed> $quote */
    public function consume(Company $company, User $actor, array $quote, string $requestKey): void
    {
        if (! DB::transactionLevel() || $this->consumed || $company->id !== $this->who->company->id
            || $actor->id !== $this->who->actor->id || $quote !== $this->quote || $requestKey !== $this->input['request_key']) {
            throw AssistantFault::denied();
        }
        $this->consumed = true;
    }

    /** Called under the receipt manager's locked, reauthenticated identity, before it issues native authority. */
    public function beginNative(Company $company, User $actor, string $bytes, ?MobileEventReceipt $existing): void
    {
        $who = $this->who;
        $ops = app(AssistantOperations::class);
        $permissions = $who->lock(false);
        $who->requireSale($permissions, true);
        $row = $ops->load($who, $this->input['operation_ref']);
        if (! $who->device || $company->id !== $who->company->id || $actor->id !== $who->actor->id
            || ! hash_equals($this->canonicalIntent(), $bytes)) {
            throw AssistantFault::denied();
        }
        if ($existing) {
            if ($row->request_key === null) {
                throw AssistantFault::conflict();
            }
            $ops->status($who, $row, $this->input);

            return;
        }
        $current = self::authorize($who, $this->input, $row, $permissions);
        $ops->claim($who, 'confirm', $this->input);
        $this->consume($company, $actor, $current->quote, $this->input['request_key']);
        app(SaleQuote::class)->recheck($company, $actor, $current->quote);
    }

    public function finishNative(MobileEventReceipt $event): void
    {
        if ($event->client_event_id !== $this->input['client_event_id'] || $event->device_id !== $this->who->device?->device_id
            || $event->actor_id !== $this->who->actor->id || $event->company_id !== $this->who->company->id) {
            throw AssistantFault::denied();
        }
        if ($event->status === 'rejected') {
            $this->record('rejected', null);

            return;
        }
        $this->finish((string) $event->sales_invoice_public_id, (string) $event->customer_payment_public_id);
    }

    private function canonicalIntent(): string
    {
        $terms = $this->quote['terms'];
        $lines = [];
        foreach ($terms['lines'] as $index => $line) {
            $lines[] = ['product_id' => $line['product']['id'], 'product_unit_id' => $line['unit']['id'],
                'conversion_to_base' => $line['conversion'], 'tax_rate' => (string) BigDecimal::of($line['tax_rate'])->toScale(6),
                'tax_rate_id' => $this->quote['private']['lines'][$index]['tax_rate_id']]
                + Arr::only($line, ['quantity', 'unit_price', 'tax_inclusive']);
        }
        $profile = OnlineSaleIntentProfile::construct(['company_id' => $this->who->company->public_id,
            'actor_id' => $this->who->actor->public_id, 'currency_minor_units' => $terms['minor_units']], [
                'device_id' => $this->who->device?->device_id, 'client_event_id' => $this->input['client_event_id'],
                'customer_id' => $terms['customer']['id'], 'warehouse_id' => $terms['warehouse']['id'],
                'currency' => $terms['currency'], 'lines' => $lines,
                'payment' => ['settlement_mode' => 'partial', 'payment_method' => 'cash', 'cash_account_id' => $terms['cash_account']['id'],
                    'amount' => $terms['cash_received']],
            ]);

        return OnlineSaleIntentProfile::serialize($profile);
    }

    /** @return array<string,mixed> */
    private function finish(string $invoiceId, string $paymentId): array
    {
        $receipt = app(SaleReceipt::class)->issued($this->who, $this->input, $this->quote, $invoiceId, $paymentId);
        $this->record('committed', Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR)));
        DB::table('assistant_delivery_intents')->insert(['operation_ref' => $this->input['operation_ref'],
            'channel' => $this->who->channel, 'created_at' => now()]);

        return $receipt;
    }

    private function record(string $state, ?string $receipt): void
    {
        if (! $this->consumed || ! DB::transactionLevel()) {
            throw AssistantFault::denied();
        }
        app(AssistantAccess::class)->requireAvailable($this->who->company, $this->who->actor, $this->who->channel, true);
        $changed = DB::table('assistant_operations')->where($this->who->ids())
            ->where(Arr::only($this->input, ['operation_ref', 'review_ref', 'revision', 'review_digest']))
            ->where('state', 'awaiting_confirmation')->whereNull('request_key')->update([
                'state' => $state, 'sealed_review' => null, 'sealed_receipt' => $receipt, 'updated_at' => now(),
            ] + Arr::only($this->input, ['request_key', 'client_event_id', 'payload_digest']));
        if ($changed !== 1) {
            throw AssistantFault::conflict();
        }
        app(AssistantOperations::class)->attach($this->who, $this->input['request_key'], $this->input);
        $this->consumed = false;
    }
}
