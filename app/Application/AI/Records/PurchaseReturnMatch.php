<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Expense;
use App\Models\InventoryOperation;
use App\Models\LandedCostAllocation;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\StockMovement;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Purchasing\PurchaseReturnPostingCommandBuilder;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;

final class PurchaseReturnMatch
{
    use ResolvesRecord;

    public static function id(int $company, string $key): Ulid
    {
        return Ulid::fromBinary(substr(hash('sha256', 'assistant-purchase-return-v1|'.$company.'|'.$key, true), 0, 16));
    }

    public static function original(Purchase $purchase, PurchaseLine $line): StockMovement
    {
        $company = $purchase->company_id;
        if (! $purchase->posted_by || $purchase->isStaged() || $purchase->getRawOriginal('response_snapshot') !== null
            || $purchase->goodsReceiptNotes()->lockForUpdate()->first()
            || $purchase->base_currency_code !== 'ILS' || $purchase->resolvedCurrencyMinorUnits() !== 2
            || ! $line->stock_movement_id || $line->lots()->lockForUpdate()->first()
            || ! BigDecimal::of($line->landed_cost_allocated_base ?? '0')->isZero()) {
            throw new InvalidArgumentException;
        }
        self::requireNoLandedCost($purchase);
        $batch = PostingBatch::where('company_id', $company)->whereKey($purchase->posting_batch_id)->lockForUpdate()->first();
        if (! $batch || $batch->posted_at === null || $batch->reversal_of_id !== null
            || ($purchase->isPosted() && ($batch->reversed_by_batch_id !== null
                || PostingBatch::where('company_id', $company)->where('reversal_of_id', $batch->id)->lockForUpdate()->first()))) {
            throw new InvalidArgumentException;
        }
        $purchase->setRelation('postingBatch', $batch);
        $key = "purchase_{$purchase->id}_line_{$line->id}_stock";
        $receipt = self::movement($company, $key, $line->stock_movement_id, $purchase->posted_by);
        $mapping = ProductUnit::where('company_id', $company)->where('product_id', $line->product_id)
            ->whereKey($line->product_unit_id)->lockForUpdate()->first();
        if ($line->company_id !== $company || $line->purchase_id !== $purchase->id
            || ! $mapping || $mapping->unit_id !== $receipt->unit_id || $receipt->product_id !== $line->product_id
            || $receipt->warehouse_id !== $purchase->warehouse_id || $receipt->getRawOriginal('source_quantity') !== $line->quantity
            || $receipt->getRawOriginal('quantity_delta_base') !== $line->quantity_base
            || ! BigDecimal::of($receipt->getRawOriginal('conversion_to_base'))->isEqualTo($line->unit_conversion_ratio)
            || ! BigDecimal::of($line->quantity)->multipliedBy($line->unit_conversion_ratio)->isEqualTo($line->quantity_base)
            || $receipt->source_type !== 'purchase' || $receipt->source_id !== $purchase->id || $receipt->source_line_id !== $line->id
            || $receipt->movement_type !== StockMovement::TYPE_PURCHASE || $receipt->reversal_of_id !== null) {
            throw new InvalidArgumentException;
        }

        return $receipt;
    }

    private static function requireNoLandedCost(Purchase $purchase): void
    {
        $rows = $purchase->landedCostAllocations()->withoutGlobalScopes()->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return;
        }
        $expenses = Expense::where('company_id', $purchase->company_id)->whereIn('id', $rows->pluck('expense_id'))
            ->lockForUpdate()->get()->keyBy('id');
        $lines = $purchase->lines()->where('company_id', $purchase->company_id)->lockForUpdate()->pluck('id')->flip();
        foreach ($rows as $row) {
            $expense = $expenses->get($row->expense_id);
            if ($row->company_id !== $purchase->company_id || ! $lines->has($row->purchase_line_id)
                || $row->status !== LandedCostAllocation::STATUS_CANCELLED || $row->cancelled_at === null || $row->locked_at !== null
                || ! in_array($row->allocation_method, ['value', 'quantity', 'manual'], true) || BigDecimal::of($row->allocated_base)->isNegative()
                || ! $expense || ! $expense->isLandedCost() || ! $expense->isReversed() || $expense->reversed_at === null
                || ! $expense->reversal_posting_batch_id || ! $expense->reversed_by) {
                throw new InvalidArgumentException;
            }
        }
    }

    // A valid receipt may have several prior issues, and an issue may have one canonical void.
    private static function movement(int $company, string $key, int $id, int $actor): StockMovement
    {
        $operation = StockEvidence::operation($company, $key);
        $rows = StockMovement::where('company_id', $company)->where(fn ($query) => $query
            ->where('inventory_operation_id', $operation->id)->orWhere('idempotency_key', $key)
            ->orWhereRaw("idempotency_key LIKE ? ESCAPE '!'", [str_replace('_', '!_', $key).':%']))
            ->limit(2)->lockForUpdate()->get();
        $row = $rows->first();
        if (! $row || ! $row->source_id || ! $row->source_line_id || ! $row->unit_id || $rows->count() !== 1 || $row->id !== $id || $row->inventory_operation_id !== $operation->id
            || $operation->operation_type !== InventoryOperation::TYPE_MOVEMENT || $operation->line_count !== 1
            || $operation->idempotency_key !== $key || $row->idempotency_key !== $key || $row->lot_id !== null
            || $operation->created_by !== $actor || $row->created_by !== $actor) {
            throw new InvalidArgumentException;
        }
        $inbound = $row->movement_type === StockMovement::TYPE_PURCHASE;
        $part = new StockMovementLineCommand($row->product_id, $row->warehouse_id, Quantity::of($row->getRawOriginal('source_quantity')),
            $row->unit_id, $inbound ? $row->getRawOriginal('unit_cost_base') : null, originalMovementId: $row->reversal_of_id,
            valueDeltaBase: $inbound ? $row->getRawOriginal('value_delta_base') : null);
        $command = new StockMovementCommand($company, $row->movement_type, $row->getRawOriginal('movement_date'),
            [$part], $row->source_type, $row->source_id, $key, $actor, $row->source_line_id, $row->reason);
        if ($operation->request_hash !== app(InventoryMovementService::class)->computeMovementRequestHash($command)) {
            throw new InvalidArgumentException;
        }

        return $row;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(AssistantIdentity $who, array $terms, array $record, string $key): string
    {
        $company = $who->company->id;
        $id = (string) self::id($company, $key);
        $return = self::exact(PurchaseReturn::where('company_id', $company), 'public_id', $id);
        if (count($record) !== 2 || ($record['id'] ?? null) !== $id || ($record['number'] ?? null) !== $return->return_number
            || $return->created_by !== $who->actor->id || $return->posted_by !== $who->actor->id || $return->posted_at === null
            || ! is_array($terms['form'] ?? null) || StockEvidence::exists($company, $key)) {
            throw AssistantFault::unavailable();
        }
        TradeOpeningForm::text($return->return_number, 100);
        $form = PurchaseReturnForm::normalize($terms['form']);
        $purchase = self::exact(Purchase::where('company_id', $company)->whereKey($return->purchase_id), 'purchase_number', $form['purchase_number']);
        $source = self::exact(PurchaseLine::where('company_id', $company)->where('purchase_id', $purchase->id), 'product_sku', $form['sku']);
        self::original($purchase, $source);
        app(PurchaseReturnPostingCommandBuilder::class)->validatePosted($return);
        $lines = PurchaseReturnLine::where('company_id', $company)->where('purchase_return_id', $return->id)->limit(2)->lockForUpdate()->get();
        $line = $lines->first();
        if (! $line || $lines->count() !== 1 || $line->purchase_line_id !== $source->id || $line->line_number !== 1
            || $purchase->public_id !== ($terms['purchase']['id'] ?? null) || $purchase->purchase_number !== ($terms['purchase']['number'] ?? null)
            || $purchase->getRawOriginal('purchase_date') !== ($terms['purchase']['date'] ?? null) || $source->public_id !== ($terms['line_id'] ?? null)
            || (! $purchase->isPosted() && ! $return->isVoid()) || $purchase->vendor_id !== $return->vendor_id || $purchase->warehouse_id !== $return->warehouse_id
            || ! in_array($terms['vendor']['label'] ?? null, [$return->vendor_snapshot['name_ar'] ?? null, $return->vendor_snapshot['name_en'] ?? null], true)
            || ! in_array($terms['product']['label'] ?? null, [$source->product_name_ar, $source->product_name_en], true)
            || ! in_array($terms['unit_label'] ?? null, [$source->unit_name_ar, $source->unit_name_en], true)
            || ! is_array($return->vendor_snapshot) || ! is_array($return->company_snapshot)
            || $return->document_locale !== $purchase->document_locale || $return->reason !== $form['reason'] || $return->notes !== null
            || $return->getRawOriginal('return_date') !== ($terms['return_date'] ?? null)
            || $return->currency_code !== 'ILS' || $return->exchange_rate !== '1.0000000000' || $return->currency_minor_units !== 2
            || $purchase->currency_code !== $return->currency_code || $purchase->exchange_rate !== $return->exchange_rate
            || ($terms['currency'] ?? null) !== 'ILS' || ($terms['disposition'] ?? null) !== 'supplier_return'
            || $line->quantity !== (string) BigDecimal::of($form['quantity'])->toScale(6) || $line->quantity_base !== ($terms['quantity_base'] ?? null)
            || ! BigDecimal::of($line->quantity)->multipliedBy($source->unit_conversion_ratio)->isEqualTo($line->quantity_base)
            || $source->quantity !== ($terms['purchased'] ?? null)) {
            throw AssistantFault::unavailable();
        }
        foreach (['vendor' => [Vendor::class, $return->vendor_id], 'warehouse' => [Warehouse::class, $return->warehouse_id],
            'product' => [Product::class, $source->product_id]] as $name => [$model, $target]) {
            self::requireId($terms[$name]['id'] ?? null);
            $publicId = $model::withTrashed()->where('company_id', $company)->whereKey($target)->lockForUpdate()->value('public_id');
            if ($publicId !== $terms[$name]['id']) {
                throw AssistantFault::unavailable();
            }
        }
        foreach (['product_id', 'product_unit_id', 'item_description', 'unit_cost', 'purchase_tax_account_id', 'tax_rate_snapshot',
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

        return self::journal($return);
    }

    private static function stock(PurchaseReturn $return, PurchaseReturnLine $line, PurchaseLine $source): void
    {
        $company = $return->company_id;
        $key = "purchase_return_{$return->id}_line_{$line->id}_";
        if (! $line->stock_movement_id || ! $return->posted_by || $line->inventory_value_removed_base === null) {
            throw AssistantFault::unavailable();
        }
        $issue = self::movement($company, $key.'stock', $line->stock_movement_id, $return->posted_by);
        if ($issue->movement_type !== StockMovement::TYPE_PURCHASE_RETURN || $issue->source_type !== 'purchase_return'
            || $issue->source_id !== $return->id || $issue->source_line_id !== $line->id
            || $issue->warehouse_id !== $return->warehouse_id || $issue->product_id !== $source->product_id
            || $issue->getRawOriginal('movement_date') !== $return->getRawOriginal('return_date')
            || $issue->reversal_of_id !== $source->stock_movement_id || $issue->getRawOriginal('source_quantity') !== $line->quantity_base
            || ! BigDecimal::of($issue->getRawOriginal('conversion_to_base'))->isEqualTo(1)
            || ! BigDecimal::of($issue->getRawOriginal('quantity_delta_base'))->negated()->isEqualTo($line->quantity_base)
            || ! BigDecimal::of($issue->getRawOriginal('value_delta_base'))->negated()->isEqualTo($line->inventory_value_removed_base)) {
            throw AssistantFault::unavailable();
        }
        $rows = StockMovement::where('company_id', $company)->where(fn ($query) => $query
            ->where('reversal_of_id', $issue->id)->orWhere(fn ($origin) => $origin
            ->where('source_type', 'purchase_return_void')->where('source_id', $return->id)))
            ->limit(2)->lockForUpdate()->get();
        if (! $return->isVoid()) {
            if ($rows->isNotEmpty() || StockEvidence::exists($company, $key.'void_stock')) {
                throw AssistantFault::unavailable();
            }

            return;
        }
        $void = $rows->first();
        if (! $void || $rows->count() !== 1 || ! $return->voided_by || $void->reversal_of_id !== $issue->id
            || $void->source_type !== 'purchase_return_void' || $void->source_id !== $return->id || $void->source_line_id !== $line->id
            || $void->movement_type !== StockMovement::TYPE_PURCHASE || $void->product_id !== $issue->product_id
            || $void->warehouse_id !== $issue->warehouse_id || $void->unit_id !== $issue->unit_id
            || $void->getRawOriginal('unit_cost_base') !== $issue->getRawOriginal('unit_cost_base') || $void->getRawOriginal('source_quantity') !== $issue->getRawOriginal('source_quantity') || $void->getRawOriginal('conversion_to_base') !== $issue->getRawOriginal('conversion_to_base')
            || $void->getRawOriginal('movement_date') !== $return->getRawOriginal('void_business_date')
            || $void->getRawOriginal('quantity_delta_base') !== $line->quantity_base || $void->getRawOriginal('value_delta_base') !== $line->inventory_value_removed_base
            || StockMovement::where('company_id', $company)->where('reversal_of_id', $void->id)->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }
        self::movement($company, $key.'void_stock', $void->id, $return->voided_by);
    }

    private static function journal(PurchaseReturn $return): string
    {
        $company = $return->company_id;
        $key = "purchase_return_{$return->id}_posting";
        $batches = PostingBatch::where('company_id', $company)->where(fn ($query) => $query->where('idempotency_key', $key)
            ->orWhere(fn ($origin) => $origin->where('source_type', 'purchase_return')->where('source_id', $return->id)))
            ->limit(2)->lockForUpdate()->get();
        $batch = $batches->first();
        if (! $batch || $batches->count() !== 1 || $batch->id !== $return->posting_batch_id || $batch->source_type !== 'purchase_return'
            || $batch->source_id !== $return->id || $batch->idempotency_key !== $key || $batch->posted_by !== $return->posted_by
            || $batch->posted_at === null || $batch->reversal_of_id !== null || $batch->getRawOriginal('posting_date') !== $return->getRawOriginal('return_date')
            || $batch->description !== 'Purchase return '.$return->return_number) {
            throw AssistantFault::unavailable();
        }
        $reversalKey = 'reversal-batch-'.$batch->public_id;
        $reversals = PostingBatch::where('company_id', $company)->where(fn ($query) => $query->where('reversal_of_id', $batch->id)
            ->orWhere('idempotency_key', $reversalKey)->orWhere(fn ($origin) => $origin->where('source_type', 'reversal')->where('source_id', $batch->id)))
            ->limit(2)->lockForUpdate()->get();
        if ($return->isPosted() && $batch->isPosted() && $batch->reversed_by_batch_id === null && $reversals->isEmpty()
            && $return->void_business_date === null && $return->void_posting_batch_id === null && $return->voided_by === null && $return->voided_at === null && $return->void_reason === null) {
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
        if ($reverse->posted_at === null || $reverse->base_currency_code !== 'ILS' || $reverse->transaction_currency_code !== 'ILS'
            || $reverse->exchange_rate !== $batch->exchange_rate || $return->void_business_date === null || trim((string) $return->void_reason) === ''
            || $reverse->getRawOriginal('posting_date') !== $return->getRawOriginal('void_business_date')) {
            throw AssistantFault::unavailable();
        }
        $lines = $batch->lines()->orderBy('line_number')->lockForUpdate()->get();
        $opposite = $reverse->lines()->orderBy('line_number')->lockForUpdate()->get();
        if ($opposite->count() !== $lines->count()) {
            throw AssistantFault::unavailable();
        }
        foreach ($lines as $index => $line) {
            $other = $opposite[$index];
            if ($other->line_number !== $line->line_number || $other->ledger_account_id !== $line->ledger_account_id
                || $other->debit_base !== $line->credit_base || $other->credit_base !== $line->debit_base
                || $other->transaction_currency_code !== $line->transaction_currency_code
                || $other->transaction_amount !== $line->transaction_amount || $other->exchange_rate !== $line->exchange_rate) {
                throw AssistantFault::unavailable();
            }
        }

        return 'void';
    }
}
