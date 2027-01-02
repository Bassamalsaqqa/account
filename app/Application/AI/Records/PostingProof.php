<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\InventoryOperation;
use App\Models\PostingBatch;
use App\Models\PostingLine;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryMovementService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Authenticate the original posting independently of the later, compensating event. */
final readonly class PostingProof
{
    private function __construct(public string $status, public string $digest, public string $legacy) {}

    /**
     * @param  list<mixed>  $prefix
     * @param  array<int,Model>  $rows
     */
    public static function verify(SalesInvoice|Purchase $document, array $prefix, array $rows): self
    {
        $batch = null;
        $lines = $stock = $facts = $legacy = [];
        foreach ($rows as $row) {
            $raw = $row->getRawOriginal();
            if ($row instanceof PostingBatch) {
                $batch = $row;
                $raw['status'] = PostingBatch::STATUS_POSTED;
                $raw['reversed_by_batch_id'] = null;
            } elseif ($row === $document) {
                $raw['status'] = 'posted';
                foreach (['voided_at', 'voided_by', 'void_reason', 'void_posting_batch_id', 'void_business_date'] as $field) {
                    if (array_key_exists($field, $raw)) {
                        $raw[$field] = null;
                    }
                }
            } elseif ($row instanceof StockMovement) {
                $stock[$row->id] = $row;
            } elseif ($row instanceof PostingLine) {
                $lines[] = $row;
            }
            // Old receipts hashed every column. Accept only an exact match, including
            // the original update metadata where it can be recovered after a void.
            if ($row === $document || $row instanceof PostingBatch) {
                if ($document->isVoid()) {
                    $raw['updated_at'] = $row instanceof PostingBatch ? $raw['created_at'] : $raw['posted_at'];
                    if ($row instanceof SalesInvoice) {
                        $raw['updated_by'] = $raw['posted_by'];
                    }
                }
                $legacy[] = $raw;
                unset($raw['updated_at']);
                if ($row instanceof SalesInvoice) {
                    unset($raw['updated_by']);
                }
            } else {
                $legacy[] = $raw;
            }
            $facts[] = $raw;
        }
        $date = self::journal($document, $batch, $lines);
        self::stock($document, $stock, $date);

        return new self($document->status, hash('sha256', json_encode([...$prefix, $facts], JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode([...$prefix, $legacy], JSON_THROW_ON_ERROR)));
    }

    /** @param  list<PostingLine>  $lines */
    private static function journal(SalesInvoice|Purchase $document, ?PostingBatch $batch, array $lines): ?string
    {
        $date = $document instanceof Purchase ? $document->getRawOriginal('void_business_date') : null;
        if ($document->posted_at === null) {
            throw AssistantFault::unavailable();
        }
        if ($document->isPosted()) {
            if ($date !== null || $document->voided_at !== null || $document->voided_by !== null
                || $document->void_reason !== null || $document->void_posting_batch_id !== null) {
                throw AssistantFault::unavailable();
            }
        } elseif (! $document->voided_by || ! $document->voided_at || $document->voided_at->lt($document->posted_at)
            || ($document instanceof Purchase && (! $date || trim((string) $document->void_reason) === '' || $date < $document->getRawOriginal('purchase_date')))) {
            throw AssistantFault::unavailable();
        }
        if (! $batch) {
            // The purchase command builder has already proven a zero-value receipt.
            if (! $document instanceof Purchase || $document->posting_batch_id !== null || $document->void_posting_batch_id !== null) {
                throw AssistantFault::unavailable();
            }

            return $date;
        }

        $key = 'reversal-batch-'.$batch->public_id;
        $rows = PostingBatch::where('company_id', $document->company_id)->where(fn ($q) => $q->where('reversal_of_id', $batch->id)
            ->orWhere('idempotency_key', $key)->orWhere(fn ($source) => $source->where('source_type', 'reversal')->where('source_id', $batch->id)))
            ->limit(2)->lockForUpdate()->get();
        if ($document->isPosted()) {
            if (! $batch->isPosted() || $batch->reversed_by_batch_id !== null || $rows->isNotEmpty()) {
                throw AssistantFault::unavailable();
            }

            return null;
        }
        $reverse = $rows->first();
        if (! $reverse || $rows->count() !== 1 || ! $batch->isReversed() || ! $reverse->isPosted()
            || $reverse->id !== $batch->reversed_by_batch_id || $reverse->id !== $document->void_posting_batch_id
            || $reverse->reversal_of_id !== $batch->id || $reverse->reversed_by_batch_id !== null
            || $reverse->source_type !== 'reversal' || $reverse->source_id !== $batch->id || $reverse->idempotency_key !== $key
            || $reverse->posted_by !== $document->voided_by || ! $reverse->posted_at || $reverse->posted_at->lt($batch->posted_at)
            || $reverse->base_currency_code !== $batch->base_currency_code || $reverse->transaction_currency_code !== $batch->transaction_currency_code
            || $reverse->exchange_rate !== $batch->exchange_rate || ($date !== null && $date !== $reverse->getRawOriginal('posting_date'))) {
            throw AssistantFault::unavailable();
        }
        $inverse = $reverse->lines()->orderBy('line_number')->lockForUpdate()->get();
        if ($inverse->count() !== count($lines)) {
            throw AssistantFault::unavailable();
        }
        foreach ($lines as $i => $line) {
            $other = $inverse[$i];
            if ($other->line_number !== $line->line_number || $other->ledger_account_id !== $line->ledger_account_id
                || $other->credit_base !== $line->debit_base || $other->debit_base !== $line->credit_base
                || $other->transaction_currency_code !== $line->transaction_currency_code
                || $other->transaction_amount !== $line->transaction_amount || $other->exchange_rate !== $line->exchange_rate) {
                throw AssistantFault::unavailable();
            }
        }

        return $reverse->getRawOriginal('posting_date');
    }

    // Returns also reference the original movement. Exclude only allocations
    // traceable to this document and line, never an unverified source label.
    private static function linkedReturn(SalesInvoice|Purchase $document): Builder
    {
        $sale = $document instanceof SalesInvoice;
        $source = $sale ? 'sales_return' : 'purchase_return';
        $allocations = $sale ? 'sales_return_lot_allocations' : 'purchase_return_allocations';
        $company = $document->company_id;
        $query = DB::table($source.'s as r')->select('r.id')
            ->join($source.'_lines as l', 'l.'.$source.'_id', '=', 'r.id')
            ->join($allocations.' as a', 'a.'.$source.'_line_id', '=', 'l.id')
            ->where('r.company_id', $company)->where('l.company_id', $company)->where('a.company_id', $company)
            ->whereColumn('a.'.$source.'_id', 'r.id')->whereColumn('a.stock_movement_id', 'stock_movements.id')
            ->whereColumn('r.id', 'stock_movements.source_id')->where('stock_movements.source_type', $source)
            ->where('stock_movements.movement_type', $sale ? StockMovement::TYPE_SALE_RETURN : StockMovement::TYPE_PURCHASE_RETURN)
            ->whereColumn('r.posted_by', 'stock_movements.created_by')->whereNotNull('r.posted_at')
            ->whereColumn($sale ? 'r.issue_date' : 'r.return_date', 'stock_movements.movement_date')
            ->whereColumn('r.warehouse_id', 'stock_movements.warehouse_id')->whereColumn('l.product_id', 'stock_movements.product_id')
            ->where($sale ? 'r.sales_invoice_id' : 'r.purchase_id', $document->id)
            ->where(function (Builder $status) use ($document) {
                $status->where(fn (Builder $void) => $void->where('r.status', 'void')->whereNotNull('r.voided_at')->whereNotNull('r.voided_by'));
                if ($document->isPosted()) {
                    $status->orWhere('r.status', 'posted');
                }
            })->lockForUpdate();

        if ($sale) {
            return $query->join('sales_invoice_lot_allocations as sold', 'sold.sales_invoice_line_id', '=', 'l.sales_invoice_line_id')
                ->where('sold.company_id', $company)->where('sold.sales_invoice_id', $document->id)
                ->whereColumn('sold.stock_movement_id', 'stock_movements.reversal_of_id')
                ->whereColumn('a.quantity_allocated_base', 'stock_movements.quantity_delta_base')
                ->whereColumn('a.total_cost_base', 'stock_movements.value_delta_base');
        }

        return $query->join('purchase_lines as received', 'received.id', '=', 'l.purchase_line_id')
            ->where('received.company_id', $company)->where('received.purchase_id', $document->id)
            ->whereColumn('received.stock_movement_id', 'stock_movements.reversal_of_id')
            ->whereColumn('a.original_stock_movement_id', 'stock_movements.reversal_of_id')
            ->whereColumn('l.id', 'stock_movements.source_line_id')
            ->whereRaw('a.quantity_base = -stock_movements.quantity_delta_base')
            ->whereRaw('a.inventory_value_removed_base = -stock_movements.value_delta_base');
    }

    /** @param  array<int,StockMovement>  $originals */
    private static function stock(SalesInvoice|Purchase $document, array $originals, ?string $date): void
    {
        $sale = $document instanceof SalesInvoice;
        $type = $sale ? 'sales_invoice_void' : 'purchase_void';
        $company = $document->company_id;
        $rows = StockMovement::where('company_id', $company)->where(fn ($q) => $q->whereIn('reversal_of_id', array_keys($originals))
            ->orWhere(fn ($source) => $source->where('source_type', $type)->where('source_id', $document->id)))
            ->whereNotExists(self::linkedReturn($document))
            ->orderBy('id')->limit(count($originals) + 1)->lockForUpdate()->get();
        if (! $originals || $rows->count() !== ($document->isVoid() ? count($originals) : 0)) {
            throw AssistantFault::unavailable();
        }
        if ($document->isPosted()) {
            return;
        }
        if (! $date || ! $document->voided_by) {
            throw AssistantFault::unavailable();
        }
        $groups = $parts = [];
        $reason = $sale ? "Void of Sales Invoice {$document->invoice_number}" : "Void Purchase {$document->purchase_number}";
        foreach ($rows as $row) {
            $original = $originals[$row->reversal_of_id] ?? throw AssistantFault::unavailable();
            unset($originals[$row->reversal_of_id]);
            if ($row->source_type !== $type || $row->source_id !== $document->id || $row->source_line_id !== $original->source_line_id
                || $row->movement_type !== ($sale ? StockMovement::TYPE_SALE_RETURN : StockMovement::TYPE_PURCHASE_RETURN)
                || $row->reason !== $reason || $row->created_by !== $document->voided_by || $row->getRawOriginal('movement_date') !== $date
                || $row->product_id !== $original->product_id || $row->warehouse_id !== $original->warehouse_id || $row->lot_id !== $original->lot_id
                || ! BigDecimal::of($row->quantity_delta_base)->negated()->isEqualTo($original->quantity_delta_base)
                || ! BigDecimal::of($row->value_delta_base)->negated()->isEqualTo($original->value_delta_base)) {
                throw AssistantFault::unavailable();
            }
            $key = $sale ? "sales_invoice_{$document->id}_void_stock" : "purchase_{$document->id}_line_{$original->source_line_id}_void_stock";
            $quantity = $sale ? BigDecimal::of($original->quantity_delta_base)->negated() : BigDecimal::of($original->source_quantity);
            if (! $quantity->isEqualTo($row->source_quantity) || ($sale
                ? ($row->unit_cost_base !== $original->unit_cost_base || ! BigDecimal::of($row->conversion_to_base)->isEqualTo(1))
                : ($row->unit_id !== $original->unit_id || $row->conversion_to_base !== $original->conversion_to_base))) {
                throw AssistantFault::unavailable();
            }
            // Purchase voids remove the exact historical value. The persisted
            // cost is derived per base unit, independently of the command cost.
            if (! $sale && (! BigDecimal::of($original->quantity_delta_base)->isPositive()
                || ! BigDecimal::of($original->value_delta_base)->dividedBy($original->quantity_delta_base, 6, RoundingMode::HALF_UP)
                    ->isEqualTo($row->unit_cost_base))) {
                throw AssistantFault::unavailable();
            }
            $groups[$key][] = $row->id;
            $parts[$key][] = new StockMovementLineCommand($original->product_id, $original->warehouse_id, Quantity::of((string) $quantity),
                $row->unit_id, $original->unit_cost_base, $original->lot_id, valueDeltaBase: (string) BigDecimal::of($original->value_delta_base)->abs(),
                originalMovementId: $original->id);
        }
        foreach ($groups as $key => $ids) {
            $operation = StockEvidence::operation($company, $key);
            if ($operation->operation_type !== InventoryOperation::TYPE_MOVEMENT || $operation->idempotency_key !== $key
                || $operation->created_by !== $document->voided_by || $operation->line_count !== count($ids)) {
                throw AssistantFault::unavailable();
            }
            $movements = StockEvidence::movements($operation, $key, count($ids));
            $first = $movements->firstOrFail();
            $command = new StockMovementCommand($company, $first->movement_type, $date, $parts[$key], $type, $document->id,
                $key, $document->voided_by, $first->source_line_id, $reason);
            if ($operation->request_hash !== app(InventoryMovementService::class)->computeMovementRequestHash($command)) {
                throw AssistantFault::unavailable();
            }
            foreach ($movements as $i => $movement) {
                if ($movement->id !== $ids[$i] || $movement->idempotency_key !== (count($ids) === 1 ? $key : $key.':'.$i)) {
                    throw AssistantFault::unavailable();
                }
            }
        }
    }
}
