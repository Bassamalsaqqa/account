<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\Customer;
use App\Models\InventoryOperation;
use App\Models\LedgerAccount;
use App\Models\PostingBatch;
use App\Models\PostingLine;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoiceLotAllocation;
use App\Models\SalesReturn;
use App\Models\SalesReturnLine;
use App\Models\SalesReturnLotAllocation;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

final class SaleReturnMatch
{
    use ResolvesRecord;

    public static function id(int $company, string $key): Ulid
    {
        return Ulid::fromBinary(substr(hash('sha256', 'assistant-sale-return-v1|'.$company.'|'.$key, true), 0, 16));
    }

    public static function original(SalesInvoice $invoice, SalesInvoiceLine $line): void
    {
        $company = $invoice->company_id;
        $batch = PostingBatch::where('company_id', $company)->whereKey($invoice->posting_batch_id)->lockForUpdate()->first();
        $sold = StockMovement::where('company_id', $company)->whereKey($line->stock_movement_id)->lockForUpdate()->first();
        $allocations = SalesInvoiceLotAllocation::where('company_id', $company)->where('sales_invoice_line_id', $line->id)
            ->limit(2)->lockForUpdate()->get();
        $allocation = $allocations->first();
        if (! $batch || $batch->source_type !== 'sales_invoice' || $batch->source_id !== $invoice->id
            || ! (($invoice->isPosted() && $batch->isPosted() && $batch->reversed_by_batch_id === null)
                || ($invoice->isVoid() && $batch->isReversed() && $batch->reversed_by_batch_id !== null))
            || $batch->idempotency_key !== "sales_invoice_{$invoice->id}_posting" || $batch->posted_by !== $invoice->posted_by
            || $batch->reversal_of_id !== null || $invoice->posted_at === null || $batch->posted_at === null
            || $batch->getRawOriginal('posting_date') !== $invoice->getRawOriginal('issue_date')
            || ! $allocation || $allocations->count() !== 1 || $allocation->sales_invoice_id !== $invoice->id
            || $allocation->inventory_lot_id !== null || $allocation->getRawOriginal('quantity_allocated_base') !== $line->quantity_base
            || $allocation->getRawOriginal('total_cost_base') !== $line->cogs_total_base || ! $sold || $sold->id !== $allocation->stock_movement_id
            || $sold->source_type !== 'sales_invoice' || $sold->source_id !== $invoice->id || $sold->movement_type !== StockMovement::TYPE_SALE
            || $sold->warehouse_id !== $invoice->warehouse_id || $sold->product_id !== $line->product_id || $sold->lot_id !== null
            || $sold->created_by !== $invoice->posted_by || $sold->reversal_of_id !== null
            || ! BigDecimal::of($sold->quantity_delta_base)->negated()->isEqualTo($line->quantity_base)
            || ! BigDecimal::of($sold->value_delta_base)->negated()->isEqualTo($line->cogs_total_base)) {
            throw new InvalidArgumentException;
        }
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(AssistantIdentity $who, array $terms, array $record, string $key): string
    {
        $company = $who->company->id;
        $id = (string) self::id($company, $key);
        $return = self::exact(SalesReturn::where('company_id', $company), 'public_id', $id);
        if (count($record) !== 2 || ($record['id'] ?? null) !== $id || ($record['number'] ?? null) !== $return->return_number
            || $return->created_by !== $who->actor->id || $return->posted_by !== $who->actor->id || $return->posted_at === null
            || ! is_array($terms['form'] ?? null) || StockEvidence::exists($company, $key)) {
            throw AssistantFault::unavailable();
        }
        TradeOpeningForm::text($return->return_number, 100);
        $form = SaleReturnForm::normalize($terms['form']);
        $invoice = self::exact(SalesInvoice::where('company_id', $company)->whereKey($return->sales_invoice_id), 'invoice_number', $form['invoice_number']);
        $source = self::exact(SalesInvoiceLine::where('company_id', $company)->where('sales_invoice_id', $invoice->id), 'product_sku', $form['sku']);
        self::original($invoice, $source);
        $lines = SalesReturnLine::where('company_id', $company)->where('sales_return_id', $return->id)->limit(2)->lockForUpdate()->get();
        $line = $lines->first();
        if (! $line || $lines->count() !== 1 || $line->sales_invoice_line_id !== $source->id || $line->line_number !== 1
            || $invoice->public_id !== ($terms['invoice']['id'] ?? null) || $invoice->invoice_number !== ($terms['invoice']['number'] ?? null)
            || $invoice->getRawOriginal('issue_date') !== ($terms['invoice']['date'] ?? null) || $source->public_id !== ($terms['line_id'] ?? null)
            || (! $invoice->isPosted() && ! $return->isVoid()) || $invoice->customer_id !== $return->customer_id || $invoice->warehouse_id !== $return->warehouse_id
            || ! in_array($terms['customer']['label'] ?? null, [$invoice->customer_snapshot['name_ar'] ?? null, $invoice->customer_snapshot['name_en'] ?? null], true)
            || ! in_array($terms['product']['label'] ?? null, [$source->product_name_ar, $source->product_name_en], true)
            || ! in_array($terms['unit_label'] ?? null, [$source->unit_name_ar, $source->unit_name_en], true)
            || $return->customer_snapshot !== $invoice->customer_snapshot || $return->company_snapshot !== $invoice->company_snapshot
            || $return->document_locale !== $invoice->document_locale || $return->reason !== $form['reason'] || $return->notes !== null
            || $return->getRawOriginal('issue_date') !== ($terms['return_date'] ?? null)
            || $return->currency_code !== 'ILS' || $return->exchange_rate !== '1.0000000000' || $return->currency_minor_units !== 2
            || $invoice->currency_code !== $return->currency_code || $invoice->exchange_rate !== $return->exchange_rate
            || ($terms['currency'] ?? null) !== 'ILS' || ($terms['disposition'] ?? null) !== 'restock'
            || $line->quantity !== (string) BigDecimal::of($form['quantity'])->toScale(6) || $line->quantity_base !== ($terms['quantity_base'] ?? null)
            || ! BigDecimal::of($line->quantity)->multipliedBy($source->unit_conversion_ratio)->isEqualTo($line->quantity_base)
            || $line->cogs_total_base !== $return->cogs_total_base || $source->quantity !== ($terms['sold'] ?? null)) {
            throw AssistantFault::unavailable();
        }
        foreach (['customer' => [Customer::class, $return->customer_id], 'warehouse' => [Warehouse::class, $return->warehouse_id],
            'product' => [Product::class, $source->product_id]] as $name => [$model, $target]) {
            self::requireId($terms[$name]['id'] ?? null);
            $publicId = $model::withTrashed()->where('company_id', $company)->whereKey($target)->lockForUpdate()->value('public_id');
            if ($publicId !== $terms[$name]['id']) {
                throw AssistantFault::unavailable();
            }
        }
        foreach (['product_id', 'product_unit_id', 'item_description', 'unit_price', 'tax_rate_id', 'tax_rate_snapshot',
            'tax_inclusive', 'unit_conversion_ratio', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'] as $field) {
            if ($line->getAttribute($field) !== $source->getAttribute($field)) {
                throw AssistantFault::unavailable();
            }
        }
        foreach (['subtotal' => 'subtotal', 'discount' => 'discount_total', 'tax' => 'tax_total', 'total' => 'grand_total'] as $field => $header) {
            $amount = $line->getAttribute('line_'.$field);
            if ($amount !== $line->getAttribute('line_'.$field.'_base') || $amount !== $return->getAttribute($header.'_currency')
                || $amount !== $return->getAttribute($header.'_base') || (string) BigDecimal::of($amount)->toScale(2) !== ($terms[$field] ?? null)) {
                throw AssistantFault::unavailable();
            }
        }
        self::stock($return, $line, $source);

        return self::journal($return, $source);
    }

    private static function stock(SalesReturn $return, SalesReturnLine $line, SalesInvoiceLine $source): void
    {
        $company = $return->company_id;
        $allocations = SalesReturnLotAllocation::where('company_id', $company)->where('sales_return_id', $return->id)
            ->limit(2)->lockForUpdate()->get();
        $allocation = $allocations->first();
        if (! $allocation || $allocations->count() !== 1 || $allocation->sales_return_line_id !== $line->id
            || $allocation->stock_movement_id !== $line->stock_movement_id || $allocation->inventory_lot_id !== null
            || $allocation->getRawOriginal('quantity_allocated_base') !== $line->quantity_base || $allocation->getRawOriginal('total_cost_base') !== $line->cogs_total_base) {
            throw AssistantFault::unavailable();
        }
        foreach (['sales_return', 'sales_return_void'] as $type) {
            $void = $type === 'sales_return_void';
            $key = "sales_return_{$return->id}_".($void ? 'void_stock' : 'stock');
            $rows = StockMovement::where('company_id', $company)->where('source_type', $type)->where('source_id', $return->id)
                ->limit(2)->lockForUpdate()->get();
            if ($void && ! $return->isVoid()) {
                if ($rows->isNotEmpty() || StockEvidence::exists($company, $key)) {
                    throw AssistantFault::unavailable();
                }

                continue;
            }
            $operation = StockEvidence::operation($company, $key);
            $movement = StockEvidence::movements($operation, $key, 1)->firstOrFail();
            $actor = $void ? $return->voided_by : $return->posted_by;
            $sign = $void ? -1 : 1;
            if ($operation->idempotency_key !== $key || $operation->operation_type !== InventoryOperation::TYPE_MOVEMENT
                || $operation->created_by !== $actor || $operation->line_count !== 1 || $rows->modelKeys() !== [$movement->id]
                || $movement->idempotency_key !== $key || $movement->created_by !== $actor || $movement->lot_id !== null
                || $movement->movement_type !== ($void ? StockMovement::TYPE_SALE : StockMovement::TYPE_SALE_RETURN)
                || $movement->product_id !== $source->product_id || $movement->warehouse_id !== $return->warehouse_id
                || $movement->reversal_of_id !== ($void ? null : $source->stock_movement_id)
                || (! $void && ($line->stock_movement_id !== $movement->id || $movement->getRawOriginal('movement_date') !== $return->getRawOriginal('issue_date')))
                || ! BigDecimal::of($line->quantity_base)->multipliedBy($sign)->isEqualTo($movement->quantity_delta_base)
                || ! BigDecimal::of($line->cogs_total_base)->multipliedBy($sign)->isEqualTo($movement->value_delta_base)) {
                throw AssistantFault::unavailable();
            }
        }
    }

    private static function journal(SalesReturn $return, SalesInvoiceLine $source): string
    {
        $company = $return->company_id;
        $key = "sales_return_{$return->id}_posting";
        $batches = PostingBatch::where('company_id', $company)->where(fn ($query) => $query->where('idempotency_key', $key)
            ->orWhere(fn ($origin) => $origin->where('source_type', 'sales_return')->where('source_id', $return->id)))
            ->limit(2)->lockForUpdate()->get();
        $batch = $batches->first();
        if (! $batch || $batches->count() !== 1 || $batch->id !== $return->posting_batch_id || $batch->source_type !== 'sales_return'
            || $batch->source_id !== $return->id || $batch->idempotency_key !== $key || $batch->posted_by !== $return->posted_by
            || $batch->reversal_of_id !== null || $batch->getRawOriginal('posting_date') !== $return->getRawOriginal('issue_date')
            || $batch->description !== 'Sales Return '.$return->return_number) {
            throw AssistantFault::unavailable();
        }
        self::lines($batch, $return, $source, false);
        $reversalKey = 'reversal-batch-'.$batch->public_id;
        $reversals = PostingBatch::where('company_id', $company)->where(fn ($query) => $query->where('reversal_of_id', $batch->id)
            ->orWhere('idempotency_key', $reversalKey)->orWhere(fn ($origin) => $origin->where('source_type', 'reversal')->where('source_id', $batch->id)))
            ->limit(2)->lockForUpdate()->get();
        if ($return->isPosted() && $batch->isPosted() && $batch->reversed_by_batch_id === null && $reversals->isEmpty()
            && $return->void_posting_batch_id === null && $return->voided_by === null && $return->voided_at === null && $return->void_reason === null) {
            return 'posted';
        }
        $reverse = $reversals->first();
        if (! $return->isVoid() || ! $batch->isReversed() || ! $reverse || $reversals->count() !== 1 || ! $reverse->isPosted()
            || $return->voided_by === null || $return->voided_at === null || $reverse->posted_by !== $return->voided_by
            || $reverse->id !== $return->void_posting_batch_id || $reverse->id !== $batch->reversed_by_batch_id
            || $reverse->reversal_of_id !== $batch->id || $reverse->source_type !== 'reversal' || $reverse->source_id !== $batch->id
            || $reverse->reversed_by_batch_id !== null || $reverse->idempotency_key !== $reversalKey) {
            throw AssistantFault::unavailable();
        }
        self::lines($reverse, $return, $source, true);

        return 'void';
    }

    private static function lines(PostingBatch $batch, SalesReturn $return, SalesInvoiceLine $source, bool $reverse): void
    {
        $accounts = LedgerAccount::where('company_id', $batch->company_id)
            ->whereIn('system_key', ['sales_returns', 'accounts_receivable', 'inventory', 'cogs'])->lockForUpdate()->pluck('id', 'system_key');
        $total = BigDecimal::of($return->grand_total_base);
        $tax = BigDecimal::of($return->tax_total_base);
        $net = $total->minus($tax);
        $cost = BigDecimal::of($return->cogs_total_base);
        $expected = [];
        if ($net->isPositive()) {
            $expected[] = [$accounts->get('sales_returns'), true, $net, true];
        }
        if ($tax->isPositive()) {
            $expected[] = [$source->getAttribute('sales_tax_account_id'), true, $tax, true];
        }
        $expected[] = [$accounts->get('accounts_receivable'), false, $total, true];
        if ($cost->isPositive()) {
            $expected[] = [$accounts->get('inventory'), true, $cost, false];
            $expected[] = [$accounts->get('cogs'), false, $cost, false];
        }
        $rows = PostingLine::where('company_id', $batch->company_id)->where('posting_batch_id', $batch->id)
            ->orderBy('line_number')->limit(count($expected) + 1)->lockForUpdate()->get();
        if ($rows->count() !== count($expected) || $batch->posted_at === null || $batch->base_currency_code !== 'ILS'
            || $batch->transaction_currency_code !== 'ILS' || $batch->exchange_rate !== '1.0000000000') {
            throw AssistantFault::unavailable();
        }
        foreach ($rows as $index => $row) {
            [$account, $debit, $amount, $currency] = $expected[$index];
            $debit = $debit !== $reverse;
            if ($row->ledger_account_id !== $account || $row->line_number !== $index + 1
                || $row->debit_base !== ($debit ? (string) $amount : '0.000000') || $row->credit_base !== ($debit ? '0.000000' : (string) $amount)
                || $row->transaction_currency_code !== ($currency ? 'ILS' : null) || $row->transaction_amount !== ($currency ? (string) $amount : null)
                || $row->exchange_rate !== ($currency ? '1.0000000000' : null)) {
                throw AssistantFault::unavailable();
            }
        }
    }
}
