<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\InventoryOperation;
use App\Models\LedgerAccount;
use App\Models\PostingBatch;
use App\Models\PostingLine;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryMovementService;
use Brick\Math\BigDecimal;

final class StockCorrectionMatch
{
    /** @param array<string,mixed> $terms */
    public static function verify(
        AssistantIdentity $who,
        string $action,
        array $terms,
        string $id,
        string $key,
        int $product,
        int $warehouse,
        int $unit,
        ?int $lot,
    ): void {
        $company = $who->company->id;
        $form = StockCorrectionForm::normalize($action, $terms['form']);
        $new = $form['expiry_date'] !== null;
        $type = StockCorrections::type($action);
        $line = new StockMovementLineCommand($product, $warehouse, Quantity::of($form['quantity']), $unit,
            $form['unit_cost_base'], $new ? null : $lot, $new ? $form['lot_number'] : null, $form['expiry_date']);
        $command = new StockMovementCommand($company, $type, $terms['movement_date'], [$line],
            StockCorrections::source($action), $company, $key.':inv',
            $who->actor->id, reason: $form['reason']);
        $operation = StockEvidence::operation($company, $key);
        if ($operation->idempotency_key !== $command->idempotencyKey
            || $operation->operation_type !== InventoryOperation::TYPE_MOVEMENT || $operation->line_count !== 1
            || $operation->created_by !== $command->createdBy
            || $operation->request_hash !== app(InventoryMovementService::class)->computeMovementRequestHash($command)) {
            throw AssistantFault::unavailable();
        }
        $row = StockEvidence::movements($operation, $key, 1)->firstOrFail();
        $quantity = $line->quantity->toBigDecimal()->multipliedBy($terms['conversion_to_base'])->toScale(6);
        $delta = StockCorrections::increases($type) ? $quantity : $quantity->negated();
        if ($row->public_id !== $id || $row->idempotency_key !== $command->idempotencyKey || $row->movement_type !== $type
            || $row->created_by !== $command->createdBy || $row->getRawOriginal('movement_date') !== $command->movementDate
            || $row->source_type !== $command->sourceType || $row->source_id !== $company || $row->source_line_id !== null
            || $row->reversal_of_id !== null || $row->reason !== $command->reason || $row->product_id !== $product
            || $row->warehouse_id !== $warehouse || $row->unit_id !== $unit || $row->lot_id !== $lot
            || ! $quantity->isPositive() || (string) $quantity !== $terms['quantity_base'] || $row->getRawOriginal('quantity_delta_base') !== (string) $delta
            || $row->getRawOriginal('source_quantity') !== $line->quantity->toScale() || $row->getRawOriginal('conversion_to_base') !== $terms['conversion_to_base']
            || $terms['currency'] !== 'ILS' || ($terms['lot']['number'] ?? null) !== $form['lot_number']
            || ($lot !== null && (($terms['lot']['id'] === null) !== $new
                || ! StockCorrectionForm::validDate($terms['lot']['expiry_date'])
                || ($terms['lot']['expiry_date'] < $command->movementDate) !== ($action === 'stock.dispose')))
            || ($new && ($terms['lot']['expiry_date'] !== $form['expiry_date']
                || StockMovement::where('company_id', $company)->where('lot_id', $lot)->where('id', '<', $row->id)
                    ->lockForUpdate()->first() !== null))) {
            throw AssistantFault::unavailable();
        }
        $history = StockCorrectionValue::history($company, $product, $warehouse, $lot, $row->id);
        if ($action === StockCorrections::OPENING && ! $history['first_in_warehouse']) {
            throw AssistantFault::unavailable();
        }
        $expected = StockCorrectionValue::expected($history, $delta, $line->unitCostBase);
        if ($row->getRawOriginal('unit_cost_base') !== $expected['unit_cost_base'] || $row->getRawOriginal('value_delta_base') !== $expected['value_delta_base']
            || $row->getRawOriginal('quantity_after_product_company') !== $expected['quantity_after_product_company']
            || $row->getRawOriginal('average_cost_after') !== $expected['average_cost_after']
            || (string) BigDecimal::of($history['stock'])->plus($delta) !== $terms['warehouse_after']
            || ($lot === null ? null : (string) BigDecimal::of($history['tracked'])->plus($delta)) !== $terms['lot_after']) {
            throw AssistantFault::unavailable();
        }
        self::journal($row, $key);
    }

    private static function journal(StockMovement $row, string $key): void
    {
        $value = BigDecimal::of($row->getRawOriginal('value_delta_base'))->abs();
        $batches = StockEvidence::journals($row->company_id, $key, $row);
        if ($value->isZero() && $batches->isEmpty()) {
            return;
        }
        $batch = $batches->first();
        if ($value->isZero() || ! $batch || $batches->count() !== 1 || $batch->idempotency_key !== $key.':gl'
            || ! $batch->isPosted() || $batch->posted_at === null || $batch->posted_by !== $row->created_by
            || $batch->reversal_of_id !== null || $batch->reversed_by_batch_id !== null
            || PostingBatch::where('company_id', $row->company_id)->where('reversal_of_id', $batch->id)->lockForUpdate()->first()
            || $batch->source_type !== $row->source_type || $batch->source_id !== $row->id
            || $batch->getRawOriginal('posting_date') !== $row->getRawOriginal('movement_date')
            || $batch->transaction_currency_code !== 'ILS' || $batch->base_currency_code !== 'ILS'
            || $batch->exchange_rate !== '1.0000000000') {
            throw AssistantFault::unavailable();
        }
        $lines = PostingLine::where('company_id', $row->company_id)->where('posting_batch_id', $batch->id)
            ->orderBy('line_number')->limit(3)->lockForUpdate()->get();
        if ($lines->count() !== 2) {
            throw AssistantFault::unavailable();
        }
        $offset = StockCorrections::offset($row->movement_type);
        $accounts = StockCorrections::increases($row->movement_type) ? ['inventory', $offset] : [$offset, 'inventory'];
        foreach ($lines as $index => $line) {
            $account = LedgerAccount::where('company_id', $row->company_id)->whereKey($line->ledger_account_id)
                ->lockForUpdate()->value('system_key');
            if ($account !== $accounts[$index] || $line->line_number !== $index + 1
                || $line->debit_base !== ($index === 0 ? (string) $value : '0.000000')
                || $line->credit_base !== ($index === 1 ? (string) $value : '0.000000')
                || $line->transaction_amount !== (string) $value || $line->transaction_currency_code !== 'ILS'
                || $line->exchange_rate !== '1.0000000000') {
                throw AssistantFault::unavailable();
            }
        }
    }
}
