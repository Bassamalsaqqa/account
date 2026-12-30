<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Check;
use App\Models\CommandReceipt;
use App\Models\InventoryOperation;
use App\Models\PostingBatch;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\VendorPayment;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Purchasing\PurchasePostingCommandBuilder;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class PostedPurchaseMatch
{
    public static function assertUnposted(Purchase $purchase): void
    {
        if (self::batches($purchase)->isNotEmpty()
            || StockMovement::where('company_id', $purchase->company_id)->where('source_type', 'purchase')
                ->where('source_id', $purchase->id)->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }
        foreach ($purchase->lines as $line) {
            if (StockEvidence::exists($purchase->company_id, "purchase_{$purchase->id}_line_{$line->id}_stock")) {
                throw AssistantFault::unavailable();
            }
        }
    }

    /**
     * @param  array<string,mixed>  $source
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public static function verify(AssistantIdentity $who, array $source, array $terms, array $record, string $key, ?string $executionHash): string
    {
        $invoice = $source['terms'];
        $company = $who->company->id;
        if ($terms !== ['source' => $source['record'] + ['operation_ref' => $terms['source']['operation_ref']],
            'invoice' => $invoice, 'received_in_full' => true, 'settlement' => 'unpaid', 'paid' => '0.00', 'amount_due' => $invoice['total']]
            || count($record) !== 2 || ($record['id'] ?? null) !== $source['record']['id']
            || ! is_string($record['number'] ?? null) || trim($record['number']) === ''
            || BigDecimal::of($invoice['total'])->isNegative() || StockEvidence::exists($company, $key)) {
            throw AssistantFault::unavailable();
        }
        $purchase = Purchase::where('company_id', $company)->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $purchase || $purchase->public_id !== $record['id'] || $purchase->purchase_number !== $record['number']
            || ! $purchase->isPosted() || $purchase->posted_by !== $who->actor->id || $purchase->created_by !== $who->actor->id
            || $purchase->is_staged || $purchase->getRawOriginal('response_snapshot') !== null
            || $purchase->goodsReceiptNotes()->lockForUpdate()->first() || $purchase->landedCostAllocations()->lockForUpdate()->first()
            || ! BigDecimal::of($purchase->grand_total_currency)->isEqualTo($invoice['total'])
            || ! BigDecimal::of($purchase->grand_total_base)->isEqualTo($invoice['total'])) {
            throw AssistantFault::unavailable();
        }

        // ImmediatePurchaseCommands stores the token fingerprint, not a purchase foreign key.
        // Bind it while the reviewed token is in memory, then authenticate the same row on recovery.
        $commands = CommandReceipt::where('company_id', $company)->where('idempotency_key', $key)->limit(2)->lockForUpdate()->get();
        $command = $commands->first();
        $suffix = hash('sha256', $who->actor->id.'|'.$purchase->id.'|'.$key);
        if (! $command || $commands->count() !== 1 || $command->user_id !== $who->actor->id
            || $command->action !== 'purchasing.purchase.immediate_settlement' || $command->idempotency_key !== $key
            || $command->target_invoice_id !== null || $command->sales_invoice_id !== null
            || ($executionHash !== null && ! hash_equals($executionHash, $command->request_hash))
            || VendorPayment::where('company_id', $company)->where('idempotency_key', 'fin1-payment:'.$suffix)->lockForUpdate()->first()
            || Check::where('company_id', $company)->where('idempotency_key', 'fin1-check:'.$suffix)->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }

        $purchase->load(['lines' => fn ($query) => $query->lockForUpdate(), 'lines.lots' => fn ($query) => $query->lockForUpdate()]);
        $header = $purchase->attributesToArray();
        $header['purchase_date'] = $purchase->getRawOriginal('purchase_date');
        $header['due_date'] = $purchase->getRawOriginal('due_date');
        $lines = array_values($purchase->lines->map->attributesToArray()->all());
        if (PurchaseDraftMatch::evidence($invoice, $header, $lines) !== $source['evidence']) {
            throw AssistantFault::unavailable();
        }

        $rows = [$command, $purchase, ...$purchase->lines, ...self::stock($purchase), ...self::journal($purchase)];
        app(PurchasePostingCommandBuilder::class)->validatePosted($purchase);
        $facts = array_map(static fn (Model $row): array => $row->getRawOriginal(), $rows);

        return hash('sha256', json_encode([$source, $terms, $facts], JSON_THROW_ON_ERROR));
    }

    /** @return list<Model> */
    private static function stock(Purchase $purchase): array
    {
        $rows = [];
        foreach ($purchase->lines as $line) {
            $key = "purchase_{$purchase->id}_line_{$line->id}_stock";
            $operation = StockEvidence::operation($purchase->company_id, $key);
            $movement = StockEvidence::movements($operation, $key, 1)->firstOrFail();
            if ($line->lots->isNotEmpty() || $movement->lot_id !== null || $movement->id !== $line->stock_movement_id
                || $movement->idempotency_key !== $key || $operation->idempotency_key !== $key
                || $operation->operation_type !== InventoryOperation::TYPE_MOVEMENT || $operation->line_count !== 1
                || $operation->created_by !== $purchase->posted_by
                || $movement->source_type !== 'purchase' || $movement->source_id !== $purchase->id || $movement->source_line_id !== $line->id
                || $line->landed_cost_allocated_base === null || ! BigDecimal::of($line->landed_cost_allocated_base)->isZero()) {
                throw AssistantFault::unavailable();
            }
            $part = new StockMovementLineCommand($line->product_id, $purchase->warehouse_id, Quantity::of($line->getRawOriginal('quantity')),
                $movement->unit_id, $line->getRawOriginal('inventory_unit_cost_base'), valueDeltaBase: $movement->getRawOriginal('value_delta_base'));
            $expected = new StockMovementCommand($purchase->company_id, StockMovement::TYPE_PURCHASE,
                $purchase->getRawOriginal('purchase_date'), [$part], 'purchase', $purchase->id, $key, $purchase->posted_by, $line->id);
            if ($operation->request_hash !== app(InventoryMovementService::class)->computeMovementRequestHash($expected)) {
                throw AssistantFault::unavailable();
            }
            $rows[] = $operation;
            $rows[] = $movement;
        }

        return $rows;
    }

    /** @return Collection<int,PostingBatch> */
    private static function batches(Purchase $purchase): Collection
    {
        return PostingBatch::where('company_id', $purchase->company_id)
            ->where(fn ($query) => $query->where(['source_type' => 'purchase', 'source_id' => $purchase->id])
                ->orWhere('idempotency_key', "purchase_{$purchase->id}_posting"))->limit(2)->lockForUpdate()->get();
    }

    /** @return list<Model> */
    private static function journal(Purchase $purchase): array
    {
        $batches = self::batches($purchase);
        if ($purchase->posting_batch_id === null && $batches->isEmpty()) {
            // validatePosted independently establishes that the canonical command is empty.
            return [];
        }
        $batch = $batches->first();
        if (! $batch || $batches->count() !== 1 || $batch->id !== $purchase->posting_batch_id
            || $batch->posted_at === null || $batch->reversal_of_id !== null || $batch->reversed_by_batch_id !== null
            || PostingBatch::where('company_id', $purchase->company_id)->where('reversal_of_id', $batch->id)->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }
        $batch->setRelation('lines', $batch->lines()->orderBy('line_number')->lockForUpdate()->get());
        $purchase->setRelation('postingBatch', $batch);

        return [$batch, ...$batch->lines];
    }
}
