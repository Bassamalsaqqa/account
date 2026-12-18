<?php

declare(strict_types=1);

namespace App\Actions\Purchasing;

use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\DTO\StockMovementCommand;
use App\Domain\Inventory\DTO\StockMovementLineCommand;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\Exceptions\IdempotencyConflictException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Domain\Purchasing\Exceptions\PurchasingReversalBlockedException;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\InventoryOperation;
use App\Models\NativeCommandReceipt;
use App\Models\PostingBatch;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit\AuditService;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Posting\AccountingReversalService;
use App\Services\Purchasing\GoodsReceiptCapability;
use App\Services\Purchasing\GoodsReceiptScope;
use App\Services\Purchasing\PurchaseDocumentRules;
use App\Services\Purchasing\PurchaseReturnPostedIntegrityValidator;
use App\Services\Purchasing\PurchaseReturnVoidCapability;
use App\Services\Purchasing\PurchaseReturnVoidScope;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class VoidPurchaseReturnAction
{
    private function __clone() {}

    private ?GoodsReceiptScope $activeGoodsReceiptScope = null;

    public function ownsGoodsReceiptScope(GoodsReceiptScope $scope): bool
    {
        return $this->activeGoodsReceiptScope === $scope;
    }

    private ?PurchaseReturnVoidScope $activeReturnVoidScope = null;

    public function ownsReturnVoidScope(PurchaseReturnVoidScope $scope): bool
    {
        return $this->activeReturnVoidScope === $scope;
    }

    /**
     * Inspect all blockers preventing the purchase return from being voided.
     * Returns structured, localizable blocker details without throwing.
     *
     * @return list<array{code: string, message: string, translation_key: string, translation_params: array<string, mixed>, details: array<string, mixed>}>
     */
    public function inspectBlockers(PurchaseReturn $return): array
    {
        $context = app(CompanyContext::class);
        $actor = auth()->user();
        if (! $actor instanceof User || ! $context->hasCompany() || (int) $context->companyId() !== (int) $return->company_id) {
            throw new AuthorizationException('Authenticated active company actor required.');
        }

        return DB::transaction(function () use ($return, $actor, $context): array {
            $companyId = (int) $context->companyId();
            app(SalesActorGuard::class)->lockAndAuthorize($companyId, $actor, 'purchasing.return.void');
            app(SalesActorGuard::class)->lockAndAuthorize($companyId, $actor, 'purchasing.cost.view');
            $return = PurchaseReturn::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($return->id);

            $blockers = $this->inspectAuthorized($return);
            if ($blockers === [] && $return->isPosted()) {
                $this->lockLines($return);
                try {
                    $this->physicalPlan($return);
                } catch (PurchasingReversalBlockedException $exception) {
                    return $exception->blockers;
                }
            }

            return $blockers;
        });
    }

    /** @return list<array{code: string, message: string, translation_key: string, translation_params: array<string, mixed>, details: array<string, mixed>}> */
    private function inspectAuthorized(PurchaseReturn $return): array
    {
        $companyId = (int) $return->company_id;
        $blockers = [];

        // 1. Parent purchase status check
        /** @var Purchase|null $purchase */
        $purchase = Purchase::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->lockForUpdate()->find($return->purchase_id);

        if ($purchase === null || ! $purchase->isPosted()) {
            $blockers[] = [
                'code' => $purchase?->isVoid() ? 'parent_purchase_voided' : 'parent_purchase_not_posted',
                'message' => $purchase?->isVoid()
                    ? 'Cannot void purchase return because original purchase is voided.'
                    : 'Cannot void purchase return because original purchase is not in posted status.',
                'translation_key' => $purchase?->isVoid()
                    ? 'purchasing.void_return_blocked_parent_voided'
                    : 'purchasing.void_return_blocked_parent_not_posted',
                'translation_params' => ['purchase_id' => $return->purchase_id],
                'details' => ['purchase_id' => $return->purchase_id, 'status' => $purchase?->status],
            ];
        }

        // 2. Inactive warehouse check
        $warehouse = Warehouse::where('company_id', $companyId)->find($return->warehouse_id);
        if ($warehouse === null || ! $warehouse->active) {
            $blockers[] = [
                'code' => 'inactive_warehouse',
                'message' => 'Original receiving warehouse is inactive.',
                'translation_key' => 'purchasing.inactive_warehouse',
                'translation_params' => ['warehouse_id' => $return->warehouse_id],
                'details' => ['warehouse_id' => $return->warehouse_id],
            ];
        }

        // 3. Inactive products check
        $lines = $return->lines()->withoutGlobalScopes()->where('company_id', $companyId)->get();
        $checkedProducts = [];
        foreach ($lines as $line) {
            $productId = (int) $line->product_id;
            if (isset($checkedProducts[$productId])) {
                continue;
            }
            $checkedProducts[$productId] = true;
            $product = Product::where('company_id', $companyId)->find($productId);
            if ($product === null || ! $product->active) {
                $blockers[] = [
                    'code' => 'inactive_product',
                    'message' => "Product [{$productId}] is inactive.",
                    'translation_key' => 'purchasing.inactive_product',
                    'translation_params' => ['product_id' => $productId],
                    'details' => ['product_id' => $productId],
                ];
            }
        }

        return $blockers;
    }

    /**
     * Canonically void a posted purchase return.
     * Restores inventory and reverses accounting effects within atomic company-serialized boundary.
     */
    public function execute(PurchaseReturn $return, User $actor, string $reason, ?string $voidDate = null): PurchaseReturn
    {
        $context = app(CompanyContext::class);
        if (! $context->hasCompany() || (int) $context->companyId() !== (int) $return->company_id) {
            throw new NoActiveCompanyException("Active company context does not match purchase return company [{$return->company_id}].");
        }

        if (! auth()->check() || (int) auth()->id() !== (int) $actor->id) {
            throw new AuthorizationException('Actor must be authenticated and match user.');
        }

        if (! $actor->belongsToCompany($return->company_id)) {
            throw new AuthorizationException("User does not belong to company [{$return->company_id}].");
        }

        setPermissionsTeamId($return->company_id);

        if (! $actor->hasPermissionTo('purchasing.return.void')) {
            throw new AuthorizationException('User does not have permission to void purchase returns.');
        }

        if (! $actor->hasPermissionTo('purchasing.cost.view')) {
            throw new AuthorizationException('User does not have permission to view purchasing costs.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Void reason is required.');
        }

        return app(TenantWriteAccess::class)->transaction((int) $return->company_id, function () use ($return, $actor, $reason, $voidDate): PurchaseReturn {
            /** @var Company $company */
            $company = Company::where('id', $return->company_id)->lockForUpdate()->firstOrFail();

            app(SalesActorGuard::class)->lockAndAuthorize((int) $company->id, $actor, 'purchasing.return.void');
            app(SalesActorGuard::class)->lockAndAuthorize((int) $company->id, $actor, 'purchasing.cost.view');

            /** @var PurchaseReturn $locked */
            $locked = PurchaseReturn::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('id', $return->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempotent retry check
            if ($locked->isVoid()) {
                if (trim((string) $locked->void_reason) !== trim($reason)) {
                    throw new IdempotencyConflictException('Cannot void purchase return: reason mismatch on retry.');
                }
                if ($voidDate !== null) {
                    $effectiveDate = $locked->void_business_date?->format('Y-m-d');
                    if ($effectiveDate !== null && $effectiveDate !== $voidDate) {
                        throw new IdempotencyConflictException('Cannot void purchase return: date mismatch on retry.');
                    }
                }

                return $locked->fresh(['lines.allocations', 'postingBatch', 'voidPostingBatch']);
            }

            if (! $locked->isPosted()) {
                throw new InvalidArgumentException("Cannot void purchase return in [{$locked->status}] status. Only posted returns can be voided.");
            }

            $this->lockLines($locked);

            // Inspect blockers
            $blockers = $this->inspectAuthorized($locked);
            if (! empty($blockers)) {
                throw new PurchasingReversalBlockedException($blockers);
            }

            $plan = $this->physicalPlan($locked);

            // Date resolution
            if ($voidDate !== null) {
                app(PurchaseDocumentRules::class)->date($voidDate);
                if ($voidDate < $locked->return_date->format('Y-m-d')) {
                    throw new InvalidArgumentException('Void date cannot precede return date.');
                }
            } else {
                $voidDate = now($company->timezone)->toDateString();
                if ($voidDate < $locked->return_date->format('Y-m-d')) {
                    $voidDate = $locked->return_date->format('Y-m-d');
                }
            }

            $scope = app(PurchaseReturnVoidScope::class);
            $this->activeReturnVoidScope = $scope;

            try {
                return $scope->withinCanonicalReturnVoid($this, $locked, $actor, function (PurchaseReturnVoidCapability $capability) use ($company, $locked, $actor, $reason, $voidDate, $scope, $plan): PurchaseReturn {
                    // Compensating inbound stock movements
                    $movementService = app(InventoryMovementService::class);

                    foreach ($locked->lines as $line) {
                        $parts = [];
                        foreach ($line->allocations as $alloc) {
                            /** @var StockMovement $origMovement */
                            $origMovement = StockMovement::withoutGlobalScopes()
                                ->where('company_id', $company->id)
                                ->lockForUpdate()->findOrFail($alloc->stock_movement_id);

                            $parts[] = new StockMovementLineCommand(
                                productId: (int) $line->product_id,
                                warehouseId: (int) $locked->warehouse_id,
                                quantity: Quantity::of($origMovement->source_quantity),
                                unitId: (int) $origMovement->unit_id,
                                unitCostBase: (string) $origMovement->unit_cost_base,
                                lotId: $alloc->inventory_lot_id,
                                valueDeltaBase: (string) BigDecimal::of($origMovement->value_delta_base)->abs(),
                                originalMovementId: (int) $origMovement->id
                            );
                        }

                        $command = new StockMovementCommand(
                            companyId: (int) $company->id,
                            movementType: StockMovement::TYPE_PURCHASE,
                            movementDate: $voidDate,
                            lines: $parts,
                            sourceType: 'purchase_return_void',
                            sourceId: (int) $locked->id,
                            idempotencyKey: 'purchase_return_'.$locked->id.'_line_'.$line->id.'_void_stock',
                            createdBy: (int) $actor->id,
                            sourceLineId: (int) $line->id,
                            reason: "Void Purchase Return {$locked->return_number}"
                        );

                        $movementService->recordPurchaseReturnVoid($command, $capability);
                    }

                    if ($plan !== null) {
                        $this->restorePhysicalStock($locked, $actor, $voidDate, ...$plan);
                    }

                    // Accounting reversal
                    $reversalBatch = null;
                    if ($locked->posting_batch_id !== null) {
                        /** @var PostingBatch $originalBatch */
                        $originalBatch = PostingBatch::withoutGlobalScopes()
                            ->where('company_id', $company->id)
                            ->findOrFail($locked->posting_batch_id);

                        $reversalBatch = app(AccountingReversalService::class)->reverse(
                            $originalBatch,
                            $actor,
                            $reason,
                            $voidDate
                        );
                    }

                    // Complete canonical void
                    $locked->completeCanonicalVoid($reversalBatch, $reason, $actor, $capability, $voidDate);

                    $scope->assertPersistedVoid($this, $locked);

                    app(AuditService::class)->log(
                        (int) $company->id,
                        'purchase_return.voided',
                        'Purchase return voided',
                        $actor->id,
                        $locked,
                        ['status' => PurchaseReturn::STATUS_POSTED],
                        $locked->only(['status', 'voided_at', 'voided_by', 'void_reason', 'void_posting_batch_id'])
                    );

                    return $locked->fresh(['lines.allocations', 'postingBatch', 'voidPostingBatch']);
                });
            } finally {
                $this->activeReturnVoidScope = null;
            }
        }, attempts: 3);
    }

    private function lockLines(PurchaseReturn $return): void
    {
        $return->setRelation(
            'lines',
            $return->lines()->withoutGlobalScopes()->where('company_id', $return->company_id)->orderBy('id')->lockForUpdate()->get()
        );

        foreach ($return->lines as $line) {
            $line->setRelation(
                'allocations',
                $line->allocations()->withoutGlobalScopes()->where('company_id', $return->company_id)->orderBy('id')->lockForUpdate()->get()
            );
        }
    }

    private function blocked(string $code = 'physical_return_provenance'): never
    {
        throw new PurchasingReversalBlockedException([[
            'code' => $code,
            'message' => (string) __("purchasing.$code"),
            'translation_key' => "purchasing.$code",
            'translation_params' => [],
            'details' => [],
        ]]);
    }

    /** @return array{Purchase, Warehouse, Warehouse, list<StockMovement>}|null */
    private function physicalPlan(PurchaseReturn $return): ?array
    {
        $company = $return->company_id;
        // New web and mobile transfers use the immutable return ID. Older
        // mobile transfers were keyed from the completed command receipt.
        $operation = InventoryOperation::where('company_id', $company)
            ->where('idempotency_key', 'purchase_return_'.$return->id.'_to_transit')
            ->lockForUpdate()->first();
        $receipts = NativeCommandReceipt::where('company_id', $company)
            ->where('entity_type', 'purchase_return')->where('entity_id', $return->id)
            ->where('command_type', 'purchase_return')->where('status', 'completed')
            ->lockForUpdate()->get();
        foreach ($receipts as $receipt) {
            $legacy = InventoryOperation::where('company_id', $company)
                ->where('idempotency_key', 'return_transfer_'.hash('sha256', trim($receipt->idempotency_key)))
                ->lockForUpdate()->first();
            if ($legacy !== null) {
                if ($operation !== null || $receipt->actor_id !== $return->posted_by || $receipt->entity_public_id !== $return->public_id) {
                    $this->blocked();
                }
                $operation = $legacy;
            }
        }
        if ($return->origin_warehouse_id === null && $return->origin_goods_receipt_note_id === null && $operation === null) {
            return null;
        }

        if (! auth()->user()?->hasPermissionTo('inventory.stock.transfer')) {
            $this->blocked('physical_return_permission');
        }

        $purchase = Purchase::where('company_id', $company)->lockForUpdate()->find($return->purchase_id);
        $transit = Warehouse::where('company_id', $company)->lockForUpdate()->find($return->warehouse_id);
        $store = Warehouse::where('company_id', $company)->lockForUpdate()->find($return->origin_warehouse_id);
        $grn = GoodsReceiptNote::where('company_id', $company)->where('purchase_id', $return->purchase_id)
            ->where('status', GoodsReceiptNote::STATUS_POSTED)->where('warehouse_id', $return->origin_warehouse_id)
            ->lockForUpdate()->find($return->origin_goods_receipt_note_id);
        if (! $purchase?->is_staged || ! $purchase->isPosted() || ! $transit?->is_transit || ! $transit->active
            || $purchase->warehouse_id !== $transit->id || ! $store?->active || $store->is_transit || $grn === null
            || $operation === null || $operation->operation_type !== InventoryOperation::TYPE_TRANSFER
            || $operation->created_by !== $return->posted_by) {
            $this->blocked();
        }

        $pairs = $operation->movements()->where('company_id', $company)->orderBy('id')->lockForUpdate()->get();
        if ($pairs->count() !== 2 * $operation->line_count || $pairs->isEmpty()) {
            $this->blocked();
        }
        // Validate the posted allocation chain and exact line totals. Draft availability
        // cannot be replayed here because it already deducts this posted return.
        try {
            app(PurchaseReturnPostedIntegrityValidator::class)->validate($return);
        } catch (InvalidArgumentException) {
            $this->blocked();
        }

        $originals = [];
        foreach ($return->lines as $line) {
            // StagedReturnOrigin emits one transfer per original purchase movement.
            foreach ($line->allocations->groupBy('original_stock_movement_id') as $allocations) {
                $lotId = $allocations->first()->inventory_lot_id;
                $qty = BigDecimal::zero();
                $unit = null;
                foreach ($allocations as $allocation) {
                    $issue = StockMovement::where('company_id', $company)->lockForUpdate()->find($allocation->stock_movement_id);
                    $part = BigDecimal::of($allocation->quantity_base);
                    if (! $issue || $issue->movement_type !== StockMovement::TYPE_PURCHASE_RETURN
                        || $issue->lot_id !== $lotId || ($unit !== null && $unit !== $issue->unit_id)
                        || ! $part->negated()->isEqualTo($issue->quantity_delta_base)
                        || ! $part->isEqualTo($issue->source_quantity) || ! BigDecimal::of($issue->conversion_to_base)->isEqualTo(1)
                        || ! BigDecimal::of($issue->value_delta_base)->negated()->isEqualTo($allocation->inventory_value_removed_base)) {
                        $this->blocked();
                    }
                    $qty = $qty->plus($part);
                    $unit = $issue->unit_id;
                }

                $this->verifyReceiptQuantity($grn, $line, $lotId, $qty, $transit, $store);

                $matches = $pairs->filter(fn (StockMovement $move) => $move->movement_type === StockMovement::TYPE_TRANSFER_OUT
                    && $move->product_id === $line->product_id && $move->lot_id === $lotId
                    && $qty->negated()->isEqualTo($move->quantity_delta_base));
                // Equal lines can produce indistinguishable transfers. Consume each
                // verified pair once and require the entire operation to be exhausted.
                $index = $matches->keys()->first();
                if ($index === null || $index % 2 !== 0 || ! $pairs->has($index + 1)) {
                    $this->blocked();
                }
                $fromStore = $pairs->pull($index);
                $toTransit = $pairs->pull($index + 1);
                if (! $this->matchesPair($fromStore, $toTransit, $store, $transit, $grn, $qty)
                    || $fromStore->source_line_id !== null || $fromStore->created_by !== $return->posted_by
                    || ! $fromStore->movement_date->isSameDay($return->return_date)
                    || $fromStore->unit_id !== $unit || ! $qty->isEqualTo($fromStore->source_quantity)
                    || ! BigDecimal::of($fromStore->conversion_to_base)->isEqualTo(1)) {
                    $this->blocked();
                }
                $originals[] = $fromStore;
            }
        }
        if ($pairs->isNotEmpty()) {
            $this->blocked();
        }

        return [$purchase, $transit, $store, $originals];
    }

    private function verifyReceiptQuantity(GoodsReceiptNote $grn, PurchaseReturnLine $line, ?int $lotId, BigDecimal $qty, Warehouse $transit, Warehouse $store): void
    {
        $company = $grn->company_id;
        $received = GoodsReceiptNoteLine::where('company_id', $company)->where('goods_receipt_note_id', $grn->id)
            ->where('purchase_line_id', $line->purchase_line_id)->where('lot_id', $lotId)->lockForUpdate()->get();
        $total = BigDecimal::zero();
        foreach ($received as $item) {
            $amount = BigDecimal::of($item->quantity_base);
            $history = StockMovement::where('company_id', $company)->where('inventory_operation_id', $grn->inventory_operation_id)
                ->where('source_line_id', $item->id)->where('product_id', $line->product_id)->where('lot_id', $lotId)
                ->whereIn('id', [$item->transfer_out_movement_id, $item->transfer_in_movement_id])->lockForUpdate()->get()->keyBy('id');
            $out = $history->get($item->transfer_out_movement_id);
            $in = $history->get($item->transfer_in_movement_id);
            if ($item->product_id !== $line->product_id || $item->product_unit_id !== $line->product_unit_id
                || ! BigDecimal::of($item->quantity)->multipliedBy($line->unit_conversion_ratio)->isEqualTo($amount)
                || ! $amount->isPositive() || ! $out || ! $in || ! $out->movement_date->isSameDay($grn->receipt_date)
                || ! $this->matchesPair($out, $in, $transit, $store, $grn, $amount)) {
                $this->blocked();
            }
            $total = $total->plus($amount);
        }
        if ($qty->isGreaterThan($total)) {
            $this->blocked();
        }
    }

    private function matchesPair(StockMovement $out, StockMovement $in, Warehouse $from, Warehouse $to, GoodsReceiptNote $grn, BigDecimal $qty): bool
    {
        return $out->warehouse_id === $from->id && $in->warehouse_id === $to->id
            && $out->movement_type === StockMovement::TYPE_TRANSFER_OUT && $in->movement_type === StockMovement::TYPE_TRANSFER_IN
            && $out->source_type === 'goods_receipt' && $in->source_type === 'goods_receipt'
            && $out->source_id === $grn->id && $in->source_id === $grn->id
            && $out->movement_date->isSameDay($in->movement_date) && $out->unit_cost_base === $in->unit_cost_base
            && $out->created_by === $in->created_by && $out->source_line_id === $in->source_line_id
            && $out->inventory_operation_id === $in->inventory_operation_id
            && $out->product_id === $in->product_id && $out->lot_id === $in->lot_id && $out->unit_id === $in->unit_id
            && $out->source_quantity === $in->source_quantity && $out->conversion_to_base === $in->conversion_to_base
            && BigDecimal::of($out->source_quantity)->multipliedBy($out->conversion_to_base)->isEqualTo($qty)
            && $qty->isEqualTo($in->quantity_delta_base) && $qty->negated()->isEqualTo($out->quantity_delta_base)
            && $qty->multipliedBy($in->unit_cost_base)->toScale(6, RoundingMode::HALF_UP)->isEqualTo($in->value_delta_base)
            && BigDecimal::of($in->value_delta_base)->negated()->isEqualTo($out->value_delta_base);
    }

    /** @param list<StockMovement> $originals */
    private function restorePhysicalStock(PurchaseReturn $return, User $actor, string $date, Purchase $purchase, Warehouse $transit, Warehouse $store, array $originals): void
    {
        $scope = app(GoodsReceiptScope::class);
        $this->activeGoodsReceiptScope = $scope;
        try {
            $scope->withinReturnTransfer($this, $purchase, $transit, $store, $actor,
                function (GoodsReceiptCapability $capability) use ($return, $actor, $date, $transit, $store, $originals): void {
                    $lines = array_map(fn (StockMovement $move) => new StockTransferLineCommand(
                        productId: $move->product_id, quantity: Quantity::of($move->source_quantity),
                        unitId: $move->unit_id, lotId: $move->lot_id,
                    ), $originals);
                    $moves = app(InventoryMovementService::class)->transfer(new StockTransferCommand(
                        companyId: $return->company_id, sourceWarehouseId: $transit->id, destinationWarehouseId: $store->id,
                        movementDate: $date, lines: $lines, idempotencyKey: 'purchase_return_void_transfer_'.$return->id,
                        createdBy: $actor->id, sourceType: 'goods_receipt', sourceId: $return->origin_goods_receipt_note_id,
                        reason: "Void physical purchase return {$return->return_number}", capability: $capability,
                    ));

                    // Canonical transfers use the current company average. Never shift a valuation
                    // difference onto unrelated pooled stock, even when the quantities balance.
                    foreach ($originals as $i => $original) {
                        $out = $moves[2 * $i];
                        $in = $moves[2 * $i + 1];
                        foreach (['unit_id', 'source_quantity', 'conversion_to_base', 'product_id', 'lot_id'] as $field) {
                            if ($original->$field !== $out->$field || $original->$field !== $in->$field) {
                                $this->blocked();
                            }
                        }
                        foreach (['quantity_delta_base', 'value_delta_base'] as $field) {
                            $expected = BigDecimal::of($original->$field);
                            if (! $expected->isEqualTo($out->$field) || ! $expected->negated()->isEqualTo($in->$field)) {
                                $this->blocked('physical_return_valuation');
                            }
                        }
                    }
                });
        } finally {
            $this->activeGoodsReceiptScope = null;
        }
    }
}
