<?php

declare(strict_types=1);

namespace App\Actions\Purchasing;

use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\Exceptions\IdempotencyConflictException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Domain\Purchasing\DTO\RecordGoodsReceiptCommand;
use App\Domain\Purchasing\Exceptions\OverReceiptLimitException;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteLine;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Purchasing\GoodsReceiptCapability;
use App\Services\Purchasing\GoodsReceiptScope;
use App\Services\Purchasing\PurchaseDocumentRules;
use App\Services\Purchasing\PurchaseReceiptTotals;
use App\Services\Sales\DocumentSequenceService;
use App\Support\Mobile\NativeAdmissionGuard;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class RecordPurchaseGoodsReceiptAction
{
    private function __clone() {}

    private ?GoodsReceiptScope $activeGoodsReceiptScope = null;

    public function ownsGoodsReceiptScope(GoodsReceiptScope $scope): bool
    {
        return $this->activeGoodsReceiptScope === $scope;
    }

    /**
     * Atomically validate and execute canonical Goods Receipt Note (GRN) with paired internal transfer.
     */
    public function execute(
        Company $company,
        Purchase $purchase,
        User $actor,
        RecordGoodsReceiptCommand $command,
        ?MobileAccessToken $mobileToken = null,
        ?MobileDevice $mobileDevice = null
    ): GoodsReceiptNote {
        if ($this->activeGoodsReceiptScope !== null) {
            throw new LogicException('Goods receipt action cannot be reentered.');
        }

        return app(TenantWriteAccess::class)->transaction((int) $company->id, function () use (
            $company,
            $purchase,
            $actor,
            $command,
            $mobileToken,
            $mobileDevice
        ): GoodsReceiptNote {
            // 1. Enforce strict lock order and native admission: Company -> Membership -> User -> Device -> Token
            $admission = app(NativeAdmissionGuard::class)->lockAndAuthorize(
                (int) $company->id,
                $actor,
                $mobileToken,
                $mobileDevice,
                ['inventory.stock.transfer', 'purchasing.purchase.view']
            );

            $lockedCompany = $admission['company'];
            $lockedActor = $admission['user'];
            $lockedDevice = $admission['device'];

            app(CompanyContext::class)->setCompany($lockedCompany, $lockedActor);

            // 2. Pessimistic lock Purchase FOR UPDATE
            /** @var Purchase $lockedPurchase */
            $lockedPurchase = Purchase::where('company_id', $lockedCompany->id)
                ->where('id', $purchase->id)
                ->with(['vendor'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedPurchase->isPosted()) {
                throw new InvalidArgumentException('Purchase bill must be posted before goods can be received.');
            }

            if ($lockedPurchase->status === Purchase::STATUS_VOID) {
                throw new InvalidArgumentException('Cannot receive goods against a voided purchase bill.');
            }

            if (! $lockedPurchase->is_staged) {
                throw new InvalidArgumentException('Cannot create a Goods Receipt Note for a direct-receipt purchase bill.');
            }

            app(PurchaseDocumentRules::class)->date($command->receiptDate);

            // 4. Request Hash & Strict Scoped Replay Lookup
            $normalizedPayload = [
                'source_purchase_id' => (string) $lockedPurchase->public_id,
                'actor_id' => (int) $lockedActor->id,
                'device_id' => (string) $lockedDevice->device_id,
                'command' => $command->toPayloadArray(),
            ];
            $requestHash = hash('sha256', json_encode($normalizedPayload, JSON_THROW_ON_ERROR));

            /** @var GoodsReceiptNote|null $existingGrn */
            $existingGrn = GoodsReceiptNote::where('company_id', $lockedCompany->id)
                ->where('idempotency_key', $command->idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existingGrn !== null) {
                // Same key, different purchase => 409 Conflict
                if ((int) $existingGrn->purchase_id !== (int) $lockedPurchase->id) {
                    throw new IdempotencyConflictException("Idempotency key [{$command->idempotencyKey}] was previously committed for a different purchase bill.");
                }

                // Cross-actor replay => 403 Forbidden
                if ((int) $existingGrn->created_by !== (int) $lockedActor->id) {
                    throw new AuthorizationException('Idempotency key replay across different actors is forbidden.');
                }

                // Replay check
                if (hash_equals($existingGrn->request_hash, $requestHash)) {
                    return $existingGrn;
                }

                throw new IdempotencyConflictException("Idempotency key [{$command->idempotencyKey}] was previously committed with different receipt parameters.");
            }

            if ($command->receiptDate < $lockedPurchase->purchase_date->toDateString()) {
                throw new InvalidArgumentException('Receipt date cannot precede the purchase date.');
            }

            // 5. Lock Purchase Lines in ID order
            $purchaseLines = PurchaseLine::where('company_id', $lockedCompany->id)
                ->where('purchase_id', $lockedPurchase->id)
                ->with(['lots.inventoryLot', 'product.baseUnit', 'productUnit.unit'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // 6. Lock Warehouses in ID order
            $sourceWhId = (int) $lockedPurchase->warehouse_id;
            $destWhId = (int) $command->destinationWarehouseId;

            if ($sourceWhId === $destWhId) {
                throw new InvalidArgumentException('Source in-transit warehouse and destination physical warehouse must be different.');
            }

            $whIds = collect([$sourceWhId, $destWhId])->sort()->values()->all();
            $warehouses = Warehouse::where('company_id', $lockedCompany->id)
                ->whereIn('id', $whIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Warehouse|null $sourceWarehouse */
            $sourceWarehouse = $warehouses->get($sourceWhId);
            /** @var Warehouse|null $destWarehouse */
            $destWarehouse = $warehouses->get($destWhId);

            if ($sourceWarehouse === null || ! $sourceWarehouse->is_transit) {
                throw new InvalidArgumentException('Purchase receiving warehouse is not an active in-transit warehouse.');
            }

            if ($destWarehouse === null || $destWarehouse->is_transit || ! $destWarehouse->active) {
                throw new InvalidArgumentException('Destination warehouse must be an active non-transit warehouse.');
            }

            // 7. Aggregate requested base quantities per line and validate over-receipt
            $totals = new PurchaseReceiptTotals($lockedCompany->id, $purchaseLines->keys());
            $requestedByLot = [];
            $requestedBasePerLine = [];
            $parsedLines = [];

            foreach ($command->lines as $lineCmd) {
                /** @var PurchaseLine|null $purchaseLine */
                $purchaseLine = $purchaseLines->get($lineCmd->purchaseLineId);
                if ($purchaseLine === null) {
                    throw new InvalidArgumentException("Purchase line [{$lineCmd->purchaseLineId}] does not belong to purchase bill [{$lockedPurchase->id}].");
                }

                $quantityObj = Quantity::of($lineCmd->quantity);
                $quantityObj->validateUnitConstraints($purchaseLine->productUnit->unit);
                $ratio = BigDecimal::of($purchaseLine->unit_conversion_ratio);
                $quantityBase = $lineCmd->quantity->multipliedBy($ratio)->toScale(6);
                if (! $quantityBase->isPositive() || $quantityBase->isGreaterThan('999999999999.999999')
                    || $lineCmd->quantity->isGreaterThan('999999999999.999999')) {
                    throw new InvalidArgumentException('Receipt quantities must fit DECIMAL(18,6) and be positive.');
                }

                $lineId = (int) $purchaseLine->id;
                if (! isset($requestedBasePerLine[$lineId])) {
                    $requestedBasePerLine[$lineId] = BigDecimal::zero();
                }
                $requestedBasePerLine[$lineId] = $requestedBasePerLine[$lineId]->plus($quantityBase);

                $lotId = null;
                $number = trim((string) $lineCmd->lotNumber);
                $expiry = trim((string) $lineCmd->expiryDate);
                if ($purchaseLine->lots->isNotEmpty() || $purchaseLine->product->track_expiry || $number !== '' || $expiry !== '') {
                    $matches = $purchaseLine->lots->filter(fn ($lot) => ($number === '' || $number === $lot->lot_number)
                        && ($expiry === '' || $expiry === $lot->expiry_date?->toDateString()));
                    if ($matches->count() !== 1) {
                        throw new InvalidArgumentException('Identify exactly one original purchase lot.');
                    }
                    $lot = $matches->first();
                    $inventory = $lot->inventoryLot;
                    if (! $inventory || $lot->company_id !== $lockedCompany->id || $inventory->company_id !== $lockedCompany->id
                        || $inventory->product_id !== $purchaseLine->product_id || $inventory->source_type !== 'purchase'
                        || (int) $inventory->source_id !== $lockedPurchase->id || (int) $inventory->source_line_id !== $lineId
                        || $inventory->lot_number !== $lot->lot_number || $inventory->expiry_date?->toDateString() !== $lot->expiry_date?->toDateString()) {
                        throw new InvalidArgumentException('Original purchase lot provenance does not match.');
                    }
                    $lotId = $inventory->id;
                    $requestedByLot[$lotId] = ($requestedByLot[$lotId] ?? BigDecimal::zero())->plus($quantityBase);
                    $available = BigDecimal::of($lot->quantity_base)->minus($totals->consumed($lineId, $lotId));
                    if ($requestedByLot[$lotId]->isGreaterThan($available)) {
                        throw OverReceiptLimitException::forLine($purchaseLine->public_id, (string) $requestedByLot[$lotId], (string) $available);
                    }
                }

                $parsedLines[] = [
                    'lineCmd' => $lineCmd,
                    'purchaseLine' => $purchaseLine,
                    'quantityBase' => $quantityBase,
                    'lotId' => $lotId,
                ];
            }

            // Compute remaining receivable per line and validate aggregate requested quantity
            $lineRemainingMap = [];
            foreach ($purchaseLines as $pl) {
                $orderedBase = BigDecimal::of((string) $pl->quantity_base);
                $prevReceivedBase = $totals->received($pl->id);
                $preReceiptReturnedBase = $totals->returned($pl->id);
                $remainingBase = $totals->remaining($pl);

                $lineRemainingMap[$pl->id] = [
                    'orderedBase' => $orderedBase,
                    'prevReceivedBase' => $prevReceivedBase,
                    'preReceiptReturnedBase' => $preReceiptReturnedBase,
                    'remainingBase' => $remainingBase,
                ];

                if (isset($requestedBasePerLine[$pl->id])) {
                    $totalRequestedForLine = $requestedBasePerLine[$pl->id];
                    if ($totalRequestedForLine->isGreaterThan($remainingBase)) {
                        throw OverReceiptLimitException::forLine(
                            $pl->public_id,
                            (string) $totalRequestedForLine->toScale(6),
                            (string) $remainingBase->toScale(6)
                        );
                    }
                }
            }

            // 8. Persist Canonical Draft Header and Lines before Transfer
            $scope = app(GoodsReceiptScope::class);
            $this->activeGoodsReceiptScope = $scope;

            try {
                return $scope->withinGoodsReceipt(
                    $this,
                    $lockedPurchase,
                    $sourceWarehouse,
                    $destWarehouse,
                    $lockedActor,
                    function (GoodsReceiptCapability $capability) use (
                        $lockedCompany,
                        $lockedPurchase,
                        $sourceWarehouse,
                        $destWarehouse,
                        $lockedActor,
                        $command,
                        $requestHash,
                        $parsedLines,
                        $purchaseLines,
                        $lineRemainingMap,
                        $requestedBasePerLine,
                        $scope
                    ): GoodsReceiptNote {
                        $year = (int) substr($command->receiptDate, 0, 4);
                        $number = app(DocumentSequenceService::class)->generateNextNumber(
                            (int) $lockedCompany->id,
                            DocumentSequence::TYPE_GOODS_RECEIPT,
                            $year
                        );
                        $scope->recordAllocatedNumber($this, $number);

                        // A. Persist real canonical GRN header in draft status
                        $grn = GoodsReceiptNote::create([
                            'public_id' => (string) Str::ulid(),
                            'company_id' => $lockedCompany->id,
                            'purchase_id' => $lockedPurchase->id,
                            'grn_number' => $number,
                            'warehouse_id' => $destWarehouse->id,
                            'receipt_date' => $command->receiptDate,
                            'status' => GoodsReceiptNote::STATUS_DRAFT,
                            'inventory_operation_id' => null,
                            'notes' => $command->notes,
                            'idempotency_key' => $command->idempotencyKey,
                            'request_hash' => $requestHash,
                            'response_snapshot' => null,
                            'created_by' => $lockedActor->id,
                        ]);

                        // B. Persist real canonical GRN lines in draft status
                        $draftGrnLines = [];
                        $stockTransferLines = [];

                        foreach ($parsedLines as $item) {
                            $lineCmd = $item['lineCmd'];
                            /** @var PurchaseLine $purchaseLine */
                            $purchaseLine = $item['purchaseLine'];
                            $quantityBase = $item['quantityBase'];
                            $lotId = $item['lotId'];

                            $grnLine = GoodsReceiptNoteLine::create([
                                'public_id' => (string) Str::ulid(),
                                'company_id' => $lockedCompany->id,
                                'goods_receipt_note_id' => $grn->id,
                                'purchase_line_id' => $purchaseLine->id,
                                'product_id' => $purchaseLine->product_id,
                                'product_unit_id' => $purchaseLine->product_unit_id,
                                'lot_id' => $lotId,
                                'quantity' => (string) $lineCmd->quantity->toScale(6),
                                'quantity_base' => (string) $quantityBase->toScale(6),
                                'transfer_out_movement_id' => null,
                                'transfer_in_movement_id' => null,
                            ]);

                            $draftGrnLines[] = [
                                'grnLine' => $grnLine,
                                'purchaseLine' => $purchaseLine,
                                'quantityBase' => $quantityBase,
                            ];

                            // Transfer the exact base amount so the current pack ratio cannot be applied again.
                            $stockTransferLines[] = new StockTransferLineCommand(
                                productId: (int) $purchaseLine->product_id,
                                quantity: Quantity::of($quantityBase),
                                unitId: (int) $purchaseLine->product->base_unit_id,
                                lotId: $lotId,
                                sourceLineId: (int) $grnLine->id
                            );
                        }

                        // C. Execute Paired Stock Transfer with REAL GRN & line provenance
                        $transferCmd = new StockTransferCommand(
                            companyId: (int) $lockedCompany->id,
                            sourceWarehouseId: (int) $sourceWarehouse->id,
                            destinationWarehouseId: (int) $destWarehouse->id,
                            movementDate: $command->receiptDate,
                            lines: $stockTransferLines,
                            idempotencyKey: 'grn_transfer_'.$command->idempotencyKey,
                            createdBy: (int) $lockedActor->id,
                            sourceType: 'goods_receipt',
                            sourceId: (int) $grn->id,
                            reason: "Goods Receipt Note {$number}",
                            capability: $capability
                        );

                        $movements = app(InventoryMovementService::class)->transfer($transferCmd);
                        $operationId = (int) $movements[0]->inventory_operation_id;

                        // D. Link movements to draft lines without raw SQL bypasses
                        $responseLines = [];
                        foreach ($draftGrnLines as $idx => $draftItem) {
                            /** @var GoodsReceiptNoteLine $grnLine */
                            $grnLine = $draftItem['grnLine'];
                            /** @var PurchaseLine $purchaseLine */
                            $purchaseLine = $draftItem['purchaseLine'];
                            $quantityBase = $draftItem['quantityBase'];

                            $outMov = $movements[$idx * 2];
                            $inMov = $movements[$idx * 2 + 1];

                            if (! $quantityBase->isEqualTo($inMov->quantity_delta_base)
                                || ! $quantityBase->negated()->isEqualTo($outMov->quantity_delta_base)) {
                                throw new LogicException('Transfer quantities do not match the original purchase conversion.');
                            }

                            $grnLine->transfer_out_movement_id = $outMov->id;
                            $grnLine->transfer_in_movement_id = $inMov->id;
                            $grnLine->save();

                            $remData = $lineRemainingMap[$purchaseLine->id];
                            $newCumulativeReceived = $remData['prevReceivedBase']->plus($requestedBasePerLine[$purchaseLine->id]);
                            $newRemaining = $remData['orderedBase']->minus($newCumulativeReceived)->minus($remData['preReceiptReturnedBase']);
                            if ($newRemaining->isNegative()) {
                                $newRemaining = BigDecimal::zero();
                            }

                            $responseLines[] = [
                                'line_id' => (string) $purchaseLine->public_id,
                                'product_id' => (string) $purchaseLine->product->public_id,
                                'product_name' => (string) ($purchaseLine->product_name_ar ?? $purchaseLine->product->displayName()),
                                'ordered_quantity' => (string) $remData['orderedBase']->toScale(6),
                                'previously_received_quantity' => (string) $remData['prevReceivedBase']->toScale(6),
                                'received_now' => (string) $quantityBase->toScale(6),
                                'remaining_quantity' => (string) $newRemaining->toScale(6),
                                'is_line_complete' => $newRemaining->isZero(),
                                'unit_name' => (string) ($purchaseLine->product->baseUnit?->displayName() ?? 'وحدة'),
                            ];
                        }

                        // E. Determine overall receiving status across all bill lines
                        $allComplete = true;
                        foreach ($purchaseLines as $pl) {
                            $remData = $lineRemainingMap[$pl->id];
                            $reqForLine = $requestedBasePerLine[$pl->id] ?? BigDecimal::zero();
                            $plRemaining = $remData['remainingBase']->minus($reqForLine);
                            if ($plRemaining->isPositive()) {
                                $allComplete = false;
                                break;
                            }
                        }

                        $overallStatus = $allComplete ? 'received' : 'partial';

                        $responseSnapshot = [
                            'id' => (string) $grn->public_id,
                            'grn_number' => (string) $number,
                            'purchase_id' => (string) $lockedPurchase->public_id,
                            'bill_number' => (string) ($lockedPurchase->vendor_invoice_number ?? $lockedPurchase->public_id),
                            'supplier_name' => (string) ($lockedPurchase->vendor?->displayName() ?? 'مورد عام'),
                            'receipt_date' => $command->receiptDate,
                            'destination_warehouse' => (string) $destWarehouse->displayName(),
                            'overall_receiving_status' => $overallStatus,
                            'lines' => $responseLines,
                            'posted_at' => now()->format('Y-m-d\TH:i:s\Z'),
                        ];

                        // F. Transition GRN to posted and freeze final metadata
                        $grn->inventory_operation_id = $operationId;
                        $grn->status = GoodsReceiptNote::STATUS_POSTED;
                        $grn->response_snapshot = $responseSnapshot;
                        $grn->save();

                        return $grn;
                    }
                );
            } finally {
                $this->activeGoodsReceiptScope = null;
            }
        });
    }
}
