<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Models\CommandReceipt;
use App\Models\CustomerPayment;
use App\Models\CustomerPaymentAllocation;
use App\Models\MobileEventReceipt;
use App\Models\SalesInvoice;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use stdClass;

/** Only the original immutable accounting documents can substantiate success. */
final class SaleReceipt
{
    /** @param array<string,mixed> $input
     * @param  array<string,mixed>  $quote
     * @return array<string,mixed>
     */
    public function issued(AssistantIdentity $who, array $input, array $quote, string $invoiceId, string $paymentId): array
    {
        $terms = $quote['terms'];
        $receipt = AssistantOperations::CARD + ['kind' => 'receipt', 'state' => 'committed', 'company_id' => $who->company->public_id,
            'invoice_id' => $invoiceId, 'payment_id' => $paymentId]
            + Arr::only($input, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest', 'review_digest'])
            + Arr::only($terms, ['currency', 'minor_units', 'total', 'cash_received', 'due']);
        [$invoice,$payment] = $this->documents($who, $receipt);
        if ($invoice->customer_id !== $quote['private']['customer_id'] || $invoice->warehouse_id !== $quote['private']['warehouse_id']
            || $payment->money_account_id !== $quote['private']['money_account_id']
            || $invoice->posted_at === null || ! $invoice->invoice_number || ! $payment->payment_number
            || $invoice->invoice_number === $payment->payment_number || $invoice->posted_at->isFuture()) {
            throw AssistantFault::stale();
        }

        return $receipt + ['invoice_number' => $invoice->invoice_number, 'payment_receipt_number' => $payment->payment_number,
            'posted_at' => $invoice->posted_at->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string,mixed> */
    public function recover(AssistantIdentity $who, stdClass $row): array
    {
        if (! $row->sealed_receipt) {
            throw AssistantFault::unavailable();
        }
        $receipt = json_decode(Crypt::decryptString($row->sealed_receipt), true, flags: JSON_THROW_ON_ERROR);
        foreach (['operation_ref', 'request_key', 'payload_digest', 'review_digest', 'client_event_id'] as $field) {
            if ($receipt[$field] !== $row->$field) {
                throw AssistantFault::unavailable();
            }
        }
        [$invoice,$payment] = $this->documents($who, $receipt);
        if ($invoice->invoice_number !== $receipt['invoice_number'] || $payment->payment_number !== $receipt['payment_receipt_number']
            || $invoice->posted_at?->utc()->format('Y-m-d\TH:i:s\Z') !== $receipt['posted_at']) {
            throw AssistantFault::unavailable();
        }

        return $receipt;
    }

    /**
     * Read the current payment only for an original receipt already issued or recovered for this identity.
     *
     * @param  array<string,mixed>  $receipt
     * @return 'posted'|'reversed'
     */
    public function paymentStatus(AssistantIdentity $who, array $receipt): string
    {
        if (($receipt['kind'] ?? null) !== 'receipt' || ($receipt['state'] ?? null) !== 'committed'
            || ($receipt['company_id'] ?? null) !== $who->company->public_id) {
            throw AssistantFault::unavailable();
        }
        $payment = CustomerPayment::where('company_id', $who->company->id)->where('public_id', $receipt['payment_id'] ?? null)
            ->where('payment_method', CustomerPayment::METHOD_CASH)->whereNotNull('posting_batch_id')
            ->sharedLock()->first(['payment_number', 'is_reversed', 'reversal_posting_batch_id']);
        if (! $payment || $payment->payment_number !== ($receipt['payment_receipt_number'] ?? null)
            || $payment->is_reversed !== ($payment->reversal_posting_batch_id !== null)) {
            throw AssistantFault::unavailable();
        }

        return $payment->is_reversed ? 'reversed' : 'posted';
    }

    /** @param array<string,mixed> $receipt
     * @return array{SalesInvoice,CustomerPayment}
     */
    private function documents(AssistantIdentity $who, array $receipt): array
    {
        $company = $who->company->id;
        $invoice = SalesInvoice::where('company_id', $company)->where('public_id', $receipt['invoice_id'])->lockForUpdate()->first();
        $payment = CustomerPayment::where('company_id', $company)->where('public_id', $receipt['payment_id'])->lockForUpdate()->first();
        if (! $invoice || ! $payment || ! $invoice->posting_batch_id || ! $payment->posting_batch_id
            || $invoice->customer_id !== $payment->customer_id || $payment->payment_method !== 'cash'
            || $who->company->public_id !== $receipt['company_id'] || $receipt['invoice_id'] === $receipt['payment_id']
            || $invoice->currency_code !== $receipt['currency'] || $payment->currency_code !== $receipt['currency']
            || ! BigDecimal::of($invoice->grand_total_currency)->isEqualTo($receipt['total'])
            || ! BigDecimal::of($payment->amount)->isEqualTo($receipt['cash_received'])
            || ! BigDecimal::of($receipt['total'])->minus($payment->amount)->isEqualTo($receipt['due'])) {
            throw AssistantFault::unavailable();
        }
        $allocation = CustomerPaymentAllocation::where('company_id', $company)->where('customer_payment_id', $payment->id)
            ->where('sales_invoice_id', $invoice->id)->lockForUpdate()->first();
        if (! $allocation || ! BigDecimal::of($allocation->allocated_amount)->isEqualTo($payment->amount)
            || ! BigDecimal::of($allocation->payment_currency_amount)->isEqualTo($payment->amount)) {
            throw AssistantFault::unavailable();
        }
        $proof = $who->device
            ? MobileEventReceipt::where('company_id', $company)->where('actor_id', $who->actor->id)
                ->where('device_id', $who->device->device_id)->where('client_event_id', $receipt['client_event_id'])
                ->where('representation', 'v2_online_sale_intent')->where('status', 'completed')
                ->where('sales_invoice_id', $invoice->id)->where('customer_payment_id', $payment->id)->lockForUpdate()->first()
            : CommandReceipt::where('company_id', $company)->where('user_id', $who->actor->id)
                ->where('action', 'sales_invoice.immediate_settlement')->where('sales_invoice_id', $invoice->id)
                ->where('idempotency_key', 'assistant-sale:'.$receipt['request_key'])->lockForUpdate()->first();
        if (! $proof) {
            throw AssistantFault::unavailable();
        }

        return [$invoice, $payment];
    }
}
