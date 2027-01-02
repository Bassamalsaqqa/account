<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Models\InventoryOperation;
use App\Models\PostingBatch;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;

/** A reviewed inventory event owns its request key and every suffixed leg. */
final class StockEvidence
{
    private static function legPattern(string $key): string
    {
        // Canonical document keys contain literal underscores.
        return strtr($key, ['!' => '!!', '%' => '!%', '_' => '!_']).':%';
    }

    public static function exists(int $company, string $key): bool
    {
        foreach ([InventoryOperation::class, StockMovement::class, PostingBatch::class] as $model) {
            if ($model::where('company_id', $company)->where(fn ($query) => $query->where('idempotency_key', $key)
                ->orWhereRaw("idempotency_key LIKE ? ESCAPE '!'", [self::legPattern($key)]))->lockForUpdate()->first()) {
                return true;
            }
        }

        return false;
    }

    public static function operation(int $company, string $key): InventoryOperation
    {
        $rows = InventoryOperation::where('company_id', $company)
            ->where(fn ($query) => $query->where('idempotency_key', $key)->orWhereRaw("idempotency_key LIKE ? ESCAPE '!'", [self::legPattern($key)]))
            ->limit(2)->lockForUpdate()->get();
        if ($rows->count() !== 1) {
            throw AssistantFault::unavailable();
        }

        return $rows->firstOrFail();
    }

    /** @return Collection<int,StockMovement> */
    public static function movements(InventoryOperation $operation, string $key, int $count): Collection
    {
        $rows = self::originalMovements($operation, $key, $count);
        if (StockMovement::where('company_id', $operation->company_id)->whereIn('reversal_of_id', $rows->modelKeys())
            ->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }

        return $rows;
    }

    /** For document postings whose compensating movements are checked separately.
     * @return Collection<int,StockMovement> */
    public static function originalMovements(InventoryOperation $operation, string $key, int $count): Collection
    {
        $rows = StockMovement::where('company_id', $operation->company_id)
            ->where(fn ($query) => $query->where('inventory_operation_id', $operation->id)
                ->orWhere('idempotency_key', $key)->orWhereRaw("idempotency_key LIKE ? ESCAPE '!'", [self::legPattern($key)]))
            ->orderBy('id')->limit($count + 1)->lockForUpdate()->get();
        if ($rows->count() !== $count || $rows->contains(fn ($row) => $row->inventory_operation_id !== $operation->id)) {
            throw AssistantFault::unavailable();
        }

        return $rows;
    }

    /** @return Collection<int,PostingBatch> */
    public static function journals(int $company, string $key, ?StockMovement $row = null): Collection
    {
        return PostingBatch::where('company_id', $company)
            ->where(function ($query) use ($key, $row) {
                $query->where('idempotency_key', $key)->orWhereRaw("idempotency_key LIKE ? ESCAPE '!'", [self::legPattern($key)]);
                if ($row !== null) {
                    $query->orWhere(fn ($source) => $source->where('source_type', $row->source_type)->where('source_id', $row->id));
                }
            })->limit(2)->lockForUpdate()->get();
    }
}
