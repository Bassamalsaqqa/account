<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\CommandReceipt;
use App\Models\InventoryOperation;
use App\Models\LedgerAccount;
use App\Models\PostingBatch;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/** Seal only original posting facts. Later receipts, returns and catalogue changes are separate events. */
final class PostedInvoiceMatch
{
    /**
     * @param  array<string,mixed>  $source
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(AssistantIdentity $who, array $source, array $terms, array $record, string $key, ?string $executionHash): string
    {
        $company = $who->company->id;
        $sale = $source['terms'];
        if ($source['record']['number'] !== null || $terms['source'] !== $source['record'] + ['operation_ref' => $terms['source']['operation_ref']]
            || $terms['invoice'] !== $sale || $terms['settlement'] !== 'deferred' || $terms['paid'] !== '0.00'
            || $terms['amount_due'] !== $sale['total'] || ! BigDecimal::of($sale['total'])->isPositive()
            || count($record) !== 2 || ($record['id'] ?? null) !== $source['record']['id']
            || ! is_string($record['number'] ?? null) || trim($record['number']) === ''
            || StockEvidence::exists($company, $key)) {
            throw AssistantFault::unavailable();
        }
        $invoice = SalesInvoice::where('company_id', $company)->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $invoice || $invoice->public_id !== $record['id'] || $invoice->invoice_number !== $record['number']
            || ! $invoice->isPosted() || $invoice->posted_at === null || $invoice->quotation_id !== null
            || $invoice->posted_by !== $who->actor->id || $invoice->created_by !== $who->actor->id
            || ! $invoice->customer_snapshot || ! $invoice->company_snapshot
            || $invoice->getRawOriginal('issue_date') !== $sale['issue_date'] || $invoice->getRawOriginal('due_date') !== $sale['form']['due_date']
            || $invoice->document_locale !== $sale['form']['document_locale'] || $invoice->currency_code !== 'ILS'
            || ! BigDecimal::of($invoice->exchange_rate)->isEqualTo(1)
            || ! BigDecimal::of($invoice->grand_total_base)->isEqualTo($sale['total'])
            || ! BigDecimal::of($invoice->grand_total_currency)->isEqualTo($sale['total'])) {
            throw AssistantFault::unavailable();
        }
        $commands = CommandReceipt::where('company_id', $company)->where(fn ($query) => $query->where('idempotency_key', $key)
            ->orWhere(fn ($execute) => $execute->where('action', 'sales_invoice.execute')
                ->where(fn ($target) => $target->where('sales_invoice_id', $invoice->id)->orWhere('target_invoice_id', $invoice->id))))
            ->limit(2)->lockForUpdate()->get();
        $command = $commands->first();
        if (! $command || $commands->count() !== 1 || $command->user_id !== $who->actor->id
            || $command->action !== 'sales_invoice.execute' || $command->idempotency_key !== $key
            || $command->target_invoice_id !== $invoice->id || $command->sales_invoice_id !== $invoice->id
            || ($executionHash !== null && ! hash_equals($executionHash, $command->request_hash))) {
            throw AssistantFault::unavailable();
        }

        $invoice->setRelation('lines', $invoice->lines()->lockForUpdate()->get());
        if ($invoice->lines->count() !== count($sale['lines'])) {
            throw AssistantFault::unavailable();
        }
        foreach ($invoice->lines as $i => $line) {
            $expected = $sale['lines'][$i];
            $evidence = $source['evidence'][$i];
            if ($line->line_number !== $i + 1 || $line->product_unit_id !== $evidence['mapping'] || $line->tax_rate_id !== $evidence['tax']
                || ! BigDecimal::of($line->unit_conversion_ratio)->isEqualTo($evidence['ratio'])
                || ! BigDecimal::of($line->quantity)->isEqualTo($expected['quantity'])
                || ! BigDecimal::of($line->quantity_base)->isEqualTo(BigDecimal::of($expected['quantity'])->multipliedBy($evidence['ratio']))
                || ! BigDecimal::of($line->unit_price)->isEqualTo($expected['unit_price'])
                || ! BigDecimal::of($line->line_tax_base)->isEqualTo($expected['tax_amount'])
                || ! BigDecimal::of($line->line_total_base)->isEqualTo($expected['total'])) {
                throw AssistantFault::unavailable();
            }
        }

        $rows = [$command, $invoice, ...$invoice->lines, ...self::stock($invoice), ...self::journal($invoice)];
        $facts = array_map(static fn (Model $row): array => $row->getRawOriginal(), $rows);

        return hash('sha256', json_encode([$source['digest'], $source['evidence'], $terms, $facts], JSON_THROW_ON_ERROR));
    }

    /** @return list<Model> */
    private static function stock(SalesInvoice $invoice): array
    {
        $key = "sales_invoice_{$invoice->id}_stock";
        $allocations = $invoice->lotAllocations()->orderBy('id')->lockForUpdate()->get();
        $operation = StockEvidence::operation($invoice->company_id, $key);
        if ($operation->idempotency_key !== $key || $operation->operation_type !== InventoryOperation::TYPE_MOVEMENT
            || $operation->created_by !== $invoice->posted_by || $operation->line_count !== $allocations->count()
            || $allocations->isEmpty()) {
            throw AssistantFault::unavailable();
        }
        $movements = StockEvidence::movements($operation, $key, $allocations->count());
        $ids = StockMovement::where('company_id', $invoice->company_id)->where('source_type', 'sales_invoice')
            ->where('source_id', $invoice->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        if ($ids !== $movements->modelKeys()) {
            throw AssistantFault::unavailable();
        }
        $lines = $invoice->lines->keyBy('id');
        $quantities = $costs = [];
        $total = BigDecimal::zero();
        foreach ($movements as $i => $movement) {
            $allocation = $allocations[$i];
            $id = $allocation->sales_invoice_line_id;
            $line = $lines->get($id);
            $quantity = BigDecimal::of($movement->quantity_delta_base)->negated();
            $cost = BigDecimal::of($movement->value_delta_base)->negated();
            if (! $line || $allocation->stock_movement_id !== $movement->id || $movement->lot_id !== $allocation->inventory_lot_id
                || (! isset($quantities[$id]) && $line->stock_movement_id !== $movement->id)
                || $movement->movement_type !== StockMovement::TYPE_SALE || $movement->created_by !== $invoice->posted_by
                || $movement->getRawOriginal('movement_date') !== $invoice->getRawOriginal('issue_date')
                || $movement->product_id !== $line->product_id || $movement->warehouse_id !== $invoice->warehouse_id
                || $movement->reversal_of_id !== null || $movement->idempotency_key !== ($operation->line_count === 1 ? $key : $key.':'.$i)
                || ! $quantity->isPositive() || ! $quantity->isEqualTo($allocation->quantity_allocated_base)
                || $cost->isNegative() || ! $cost->isEqualTo($allocation->total_cost_base)
                || $movement->unit_cost_base !== $allocation->unit_cost_base) {
                throw AssistantFault::unavailable();
            }
            $quantities[$id] = ($quantities[$id] ?? BigDecimal::zero())->plus($quantity);
            $costs[$id] = ($costs[$id] ?? BigDecimal::zero())->plus($cost);
            $total = $total->plus($cost);
        }
        foreach ($lines as $line) {
            if (! isset($quantities[$line->id]) || ! $quantities[$line->id]->isEqualTo($line->quantity_base)
                || ! $costs[$line->id]->isEqualTo($line->cogs_total_base)) {
                throw AssistantFault::unavailable();
            }
        }
        if (! $total->isEqualTo($invoice->cogs_total_base)) {
            throw AssistantFault::unavailable();
        }

        return [$operation, ...$movements, ...$allocations];
    }

    /** @return list<Model> */
    private static function journal(SalesInvoice $invoice): array
    {
        $batches = PostingBatch::where('company_id', $invoice->company_id)
            ->where(['source_type' => 'sales_invoice', 'source_id' => $invoice->id])->limit(2)->lockForUpdate()->get();
        $batch = $batches->first();
        if (! $batch || $batches->count() !== 1 || $batch->id !== $invoice->posting_batch_id
            || $batch->idempotency_key !== "sales_invoice_{$invoice->id}_posting" || $batch->status !== PostingBatch::STATUS_POSTED
            || $batch->posted_by !== $invoice->posted_by || $batch->posted_at === null
            || $batch->reversal_of_id !== null || $batch->reversed_by_batch_id !== null
            || PostingBatch::where('company_id', $invoice->company_id)->where('reversal_of_id', $batch->id)->lockForUpdate()->first()
            || $batch->getRawOriginal('posting_date') !== $invoice->getRawOriginal('issue_date')
            || $batch->base_currency_code !== 'ILS' || $batch->transaction_currency_code !== 'ILS'
            || ! BigDecimal::of($batch->exchange_rate)->isEqualTo(1)) {
            throw AssistantFault::unavailable();
        }
        $accounts = LedgerAccount::where('company_id', $invoice->company_id)
            ->whereIn('system_key', ['accounts_receivable', 'sales_revenue', 'cogs', 'inventory'])
            ->lockForUpdate()->pluck('id', 'system_key');
        $total = BigDecimal::of($invoice->grand_total_base);
        $sales = $total->minus($invoice->tax_total_base);
        $cost = BigDecimal::of($invoice->cogs_total_base);
        $expected = [[$accounts->get('accounts_receivable'), $total, '0']];
        if ($sales->isPositive()) {
            $expected[] = [$accounts->get('sales_revenue'), '0', $sales];
        }
        $taxes = [];
        foreach ($invoice->lines as $line) {
            $tax = BigDecimal::of($line->line_tax_base);
            if ($tax->isPositive()) {
                $id = $line->sales_tax_account_id ?? throw AssistantFault::unavailable();
                $taxes[$id] = ($taxes[$id] ?? BigDecimal::zero())->plus($tax);
            }
        }
        foreach ($taxes as $account => $tax) {
            $expected[] = [$account, '0', $tax];
        }
        if ($cost->isPositive()) {
            $expected[] = [$accounts->get('cogs'), $cost, '0'];
            $expected[] = [$accounts->get('inventory'), '0', $cost];
        }
        $lines = $batch->lines()->orderBy('line_number')->lockForUpdate()->get();
        if ($lines->count() !== count($expected)) {
            throw AssistantFault::unavailable();
        }
        foreach ($lines as $i => $entry) {
            [$account, $debit, $credit] = $expected[$i];
            if ($entry->line_number !== $i + 1 || $entry->ledger_account_id !== $account
                || ! BigDecimal::of($entry->debit_base)->isEqualTo($debit) || ! BigDecimal::of($entry->credit_base)->isEqualTo($credit)) {
                throw AssistantFault::unavailable();
            }
        }

        return [$batch, ...$lines];
    }
}
