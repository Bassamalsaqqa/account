<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Actions\Purchasing\CreatePurchaseReturnDraftAction;
use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Actions\Purchasing\UpdatePurchaseReturnDraftAction;
use App\Application\Platform\TenantWriteAccess;
use App\Domain\Inventory\Exceptions\InsufficientStockException;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Livewire\Concerns\SavesReturnOnce;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Company;
use App\Models\GoodsReceiptNote;
use App\Models\InventoryBalance;
use App\Models\InventoryLotBalance;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnAllocation;
use App\Models\PurchaseReturnLine;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseReturnAmounts;
use App\Services\Purchasing\PurchaseReturnValidationException;
use App\Services\Purchasing\StagedReturnAvailability;
use App\Services\Sales\DocumentDescription;
use App\Services\Sales\SalesActorGuard;
use App\Support\DocumentIdentity;
use App\Support\QuantityStep;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\Uid\Ulid;

#[Layout('layouts.app')]
class PurchaseReturnForm extends Component
{
    use AuthorizesPurchasingPages;
    use SavesReturnOnce;

    #[Locked]
    public string $mode = 'create';

    #[Locked]
    public string $publicId;

    #[Locked]
    public int $purchaseId;

    #[Locked]
    public ?int $returnId = null;

    #[Locked]
    public ?string $returnPublicId = null;

    #[Locked]
    public bool $staged = false;

    /** @var array<string, string> */
    #[Locked]
    public array $sourceOptions = [];

    #[Locked]
    public string $returnSource = '';

    #[Locked]
    public bool $sourceReady = false;

    #[Locked]
    public ?string $receiptDate = null;

    public string $purchaseNumber = '';

    public string $purchasePublicId = '';

    public string $purchaseDate = '';

    public string $vendorName = '';

    public string $warehouseName = '';

    public string $currencyCode = '';

    public string $return_date = '';

    public string $reason = '';

    public string $notes = '';

    /**
     * @var list<array{
     *     purchase_line_id: int,
     *     source_line: int,
     *     item_description: string,
     *     line_total: ?string,
     *     available_quantity: string,
     *     quantity_step: string,
     *     product_sku: string,
     *     unit_name: string,
     *     purchased_quantity: string,
     *     prior_returned_quantity: string,
     *     remaining_quantity: string,
     *     return_quantity: string,
     *     track_expiry: bool,
     *     allocations: list<array{
     *         original_stock_movement_id: int,
     *         purchase_line_lot_id: ?int,
     *         inventory_lot_id: ?int,
     *         lot_number: ?string,
     *         expiry_date: ?string,
     *         original_quantity: string,
     *         prior_returned_quantity: string,
     *         remaining_quantity: string,
     *         available_quantity: string,
     *         quantity: string
     *     }>
     * }>
     */
    public array $lines = [];

    public ?string $preReturnTotal = null;

    public ?string $returnSubtotal = null;

    public ?string $returnDiscount = null;

    public ?string $returnTax = null;

    public ?string $returnTotal = null;

    public ?string $postReturnTotal = null;

    public bool $hasReturnQuantities = false;

    public ?string $returnCalculationError = null;

    public function mount(string $publicId, CompanyContext $context): void
    {
        $this->pageCompanyId = $context->companyId();
        $this->authorizePurchasing('purchasing.purchase.view');
        $company = $this->authorizePurchasing('purchasing.return.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $this->publicId = $publicId;
        $isCreate = request()->routeIs('purchase-returns.create')
            || (! PurchaseReturn::where('company_id', $company->id)->where('public_id', $publicId)->exists()
                && Purchase::where('company_id', $company->id)->where('public_id', $publicId)->exists());

        if ($isCreate) {
            $this->initCreate($publicId);
            $this->beginReturnRequest();
        } else {
            $this->initEdit($publicId);
        }
    }

    private function initCreate(string $purchasePublicId): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        /** @var Purchase $purchase */
        $purchase = Purchase::where('company_id', $company->id)
            ->where('public_id', $purchasePublicId)
            ->with(['lines.product.baseUnit', 'lines.productUnit.unit', 'lines.lots.inventoryLot', 'vendor', 'warehouse'])
            ->firstOrFail();

        if (! $purchase->isPosted()) {
            abort(404, 'Only posted purchases can be returned.');
        }

        $this->mode = 'create';
        $this->purchaseId = $purchase->id;
        $this->purchasePublicId = $purchase->public_id;
        $this->purchaseNumber = $purchase->purchase_number ?? '';
        $this->purchaseDate = $purchase->purchase_date->format('Y-m-d');
        $this->vendorName = $purchase->vendor->displayName();
        $this->warehouseName = $purchase->warehouse->displayName();
        $this->currencyCode = $purchase->currency_code;

        $today = Carbon::now($company->timezone)->toDateString();
        $this->return_date = $today >= $this->purchaseDate ? $today : $this->purchaseDate;

        $this->loadPurchaseLines($purchase);
    }

    private function initEdit(string $returnPublicId): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        /** @var PurchaseReturn $return */
        $return = PurchaseReturn::where('company_id', $company->id)
            ->where('public_id', $returnPublicId)
            ->with(['purchase.lines.product.baseUnit', 'purchase.lines.productUnit.unit', 'purchase.lines.lots.inventoryLot', 'lines.allocations', 'vendor', 'warehouse'])
            ->firstOrFail();

        if (! $return->isDraft()) {
            abort(404, 'Only draft returns can be edited.');
        }

        $purchase = $return->purchase;
        $this->mode = 'edit';
        $this->returnId = $return->id;
        $this->returnPublicId = $return->public_id;
        $this->purchaseId = $purchase->id;
        $this->purchasePublicId = $purchase->public_id;
        $this->purchaseNumber = $purchase->purchase_number ?? '';
        $this->purchaseDate = $purchase->purchase_date->format('Y-m-d');
        $this->vendorName = $purchase->vendor->displayName();
        $this->warehouseName = $purchase->warehouse->displayName();
        $this->currencyCode = $purchase->currency_code;
        $this->return_date = $return->return_date->format('Y-m-d');
        $this->reason = $return->reason ?? '';
        $this->notes = $return->notes ?? '';

        $this->loadPurchaseLines($purchase, $return);
        $this->beginReturnRequest($return);
    }

    private function loadPurchaseLines(Purchase $purchase, ?PurchaseReturn $return = null): void
    {
        $existingLinesByPurchaseLine = $return?->lines->keyBy('purchase_line_id') ?? collect();
        $this->initializeSource($purchase, $return);
        $this->lines = [];
        foreach ($purchase->lines as $line) {
            /** @var PurchaseReturnLine|null $draftLine */
            $draftLine = $existingLinesByPurchaseLine->get($line->id);
            $draftQty = $draftLine !== null ? (string) $draftLine->quantity : '';

            $allocations = [];
            if ($line->product->track_expiry) {
                $draftAllocByLotId = $draftLine !== null ? $draftLine->allocations->keyBy('purchase_line_lot_id') : collect();
                foreach ($line->lots as $lot) {
                    /** @var PurchaseReturnAllocation|null $existingAlloc */
                    $existingAlloc = $draftAllocByLotId->get($lot->id);
                    $allocQty = $existingAlloc !== null ? (string) $existingAlloc->quantity : '';

                    $allocations[] = [
                        'original_stock_movement_id' => (int) $lot->stock_movement_id,
                        'purchase_line_lot_id' => (int) $lot->id,
                        'inventory_lot_id' => (int) $lot->created_inventory_lot_id,
                        'lot_number' => $lot->lot_number,
                        'expiry_date' => $lot->expiry_date?->format('Y-m-d'),
                        'original_quantity' => (string) $lot->quantity,
                        'prior_returned_quantity' => '0',
                        'remaining_quantity' => (string) $lot->quantity,
                        'available_quantity' => '0',
                        'quantity' => $allocQty,
                    ];
                }
            }

            $this->lines[] = [
                'purchase_line_id' => (int) $line->id,
                'source_line' => (int) $line->line_number,
                'line_total' => null,
                'item_description' => DocumentDescription::choose($line->item_description, $line->product_name_ar, $line->product_name_en, app()->getLocale()),
                'product_sku' => $line->product_sku,
                'unit_name' => app()->getLocale() === 'en' ? ($line->unit_name_en ?: $line->unit_name_ar) : ($line->unit_name_ar ?: $line->unit_name_en),
                'purchased_quantity' => (string) $line->quantity,
                'prior_returned_quantity' => '0',
                'remaining_quantity' => '0',
                'available_quantity' => '0',
                'quantity_step' => QuantityStep::forUnit($line->productUnit->unit, [(string) $line->quantity]),
                'return_quantity' => $draftQty,
                'track_expiry' => (bool) $line->product->track_expiry,
                'allocations' => $allocations,
            ];
        }

        $this->recalculateTotals();
    }

    private function initializeSource(Purchase $purchase, ?PurchaseReturn $draft = null): void
    {
        $this->staged = $purchase->isStaged();
        if (! $this->staged) {
            return;
        }

        $origin = $draft?->getAttribute('origin_goods_receipt_note_id');
        if ($draft && $origin === null) {
            $this->returnSource = 'transit';
        }
        $active = Warehouse::query()->where('company_id', $purchase->company_id)->where('active', true);
        if ((clone $active)->where('is_transit', true)->whereKey($purchase->warehouse_id)->exists()) {
            $this->sourceOptions['transit'] = __('staged_return.transit');
        }

        $receipts = $purchase->goodsReceiptNotes()
            ->where('company_id', $purchase->company_id)
            ->where('status', GoodsReceiptNote::STATUS_POSTED)
            ->whereIn('warehouse_id', $active->where('is_transit', false)->select('id'))
            ->with('warehouse')->get();
        foreach ($receipts as $receipt) {
            $this->sourceOptions[$receipt->public_id] = $receipt->grn_number.' · '.$receipt->receipt_date->toDateString().' · '.$receipt->warehouse->displayName();
            if ($origin !== null && (int) $origin === $receipt->id) {
                $this->returnSource = $receipt->public_id;
            }
        }
        if (! $draft && count($this->sourceOptions) === 1) {
            $this->returnSource = (string) array_key_first($this->sourceOptions);
        }
        if ($draft && ! isset($this->sourceOptions[$this->returnSource])) {
            $this->addError('return_source', __('staged_return.unavailable'));
        }
    }

    public function selectSource(string $source): void
    {
        if (! $this->staged || ! isset($this->sourceOptions[$source])) {
            $this->addError('return_source', __('staged_return.unavailable'));

            return;
        }

        if ($source !== $this->returnSource) {
            foreach ($this->lines as $index => $line) {
                $this->lines[$index]['return_quantity'] = '';
                foreach ($line['allocations'] as $key => $allocation) {
                    $this->lines[$index]['allocations'][$key]['quantity'] = '';
                }
            }
            $this->returnSource = $source;
        }
        $this->resetErrorBag();
        $this->recalculateTotals();
    }

    private function refreshAvailability(Purchase $purchase): bool
    {
        $availability = null;
        if (isset($this->sourceOptions[$this->returnSource])) {
            try {
                $availability = app(StagedReturnAvailability::class)->forSource($purchase, $this->returnSource);
            } catch (InvalidArgumentException) {
                $this->addError('return_source', __('staged_return.unavailable'));
            }
        }

        if ($availability !== null) {
            $this->resetErrorBag('return_source');
        }
        $this->warehouseName = $availability['warehouse_name'] ?? '';
        $this->receiptDate = $availability['receipt_date'] ?? null;
        $this->sourceReady = $availability !== null;
        foreach ($this->lines as $index => $line) {
            $cap = $availability['lines'][$line['purchase_line_id']] ?? null;
            $remaining = $cap['quantity'] ?? '0';
            $this->lines[$index]['remaining_quantity'] = $remaining;
            $this->lines[$index]['available_quantity'] = $remaining;
            foreach ($line['allocations'] as $key => $allocation) {
                $this->lines[$index]['allocations'][$key]['available_quantity'] = $cap['lots'][$allocation['purchase_line_lot_id']] ?? '0';
            }
        }

        return $this->sourceReady;
    }

    public function boot(): void
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizePurchasing('purchasing.purchase.view');
            $this->authorizePurchasing('purchasing.return.manage');
            $this->authorizePurchasing('purchasing.cost.view');
        }
    }

    public function render(): View
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizePurchasing('purchasing.purchase.view');
            $this->authorizePurchasing('purchasing.return.manage');
            $this->authorizePurchasing('purchasing.cost.view');
        }

        return view('livewire.pages.purchasing.purchase-return-form', [
            'needsTransfer' => $this->needsTransferPermission(),
        ]);
    }

    private function needsTransferPermission(): bool
    {
        return $this->staged && $this->sourceReady && $this->returnSource !== 'transit'
            && ! auth()->user()->hasPermissionTo('inventory.stock.transfer');
    }

    /**
     * Batch step return quantity for a purchase line within 0..currentremaining DB cap.
     *
     * @param  array<string, mixed>  $expectedIdentity
     * @param  array<int, string>  $directions
     * @return array{ok: bool, quantity?: string, minimumReached?: bool, message?: string}
     */
    public function batchStepQuantity(int $index, mixed $expectedQuantity, array $expectedIdentity, array $directions, string $field = 'return_quantity'): array
    {
        $this->authorizePurchasing('purchasing.purchase.view');
        $company = $this->authorizePurchasing('purchasing.return.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $refuse = function (string $message) use ($index): array {
            $this->addError("lines.{$index}.return_quantity", $message);

            return ['ok' => false, 'message' => $message];
        };

        if ($field !== 'return_quantity') {
            return $refuse(__('mobile.quantity_stale'));
        }

        if ($directions === [] || count($directions) > 100 || ! array_is_list($directions)) {
            return $refuse(__('refinement.invalid_direction'));
        }

        foreach ($directions as $direction) {
            if (! in_array($direction, ['up', 'down', '+', '-', 'increment', 'decrement'], true)) {
                return $refuse(__('refinement.invalid_direction'));
            }
        }

        if ($index < 0 || ! isset($this->lines[$index])) {
            return $refuse(__('mobile.line_not_found'));
        }

        if ($this->returnId !== null) {
            abort_unless(PurchaseReturn::where('company_id', $company->id)->whereKey($this->returnId)
                ->where('purchase_id', $this->purchaseId)->where('status', PurchaseReturn::STATUS_DRAFT)->exists(), 403);
        }

        $lineData = $this->lines[$index];

        $identity = [];
        foreach (DocumentIdentity::FIELDS as $idField) {
            $identity[$idField] = $lineData[$idField] ?? null;
        }
        if (count($expectedIdentity) !== count($identity)) {
            return $refuse(__('mobile.quantity_stale'));
        }
        foreach ($identity as $idField => $val) {
            if (! array_key_exists($idField, $expectedIdentity) || $expectedIdentity[$idField] !== $val) {
                return $refuse(__('mobile.quantity_stale'));
            }
        }

        $trimmedExpected = is_string($expectedQuantity) ? trim($expectedQuantity) : null;
        if ($trimmedExpected === null || ($trimmedExpected !== '' && preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $trimmedExpected) !== 1)) {
            return $refuse(__('mobile.quantity_stale'));
        }

        $currentQtyStr = trim((string) $lineData['return_quantity']);
        $expectedQtyStr = trim($expectedQuantity);
        if (str_contains($currentQtyStr, '.')) {
            $currentQtyStr = rtrim(rtrim($currentQtyStr, '0'), '.');
        }
        if (str_contains($expectedQtyStr, '.')) {
            $expectedQtyStr = rtrim(rtrim($expectedQtyStr, '0'), '.');
        }
        if ($currentQtyStr === '') {
            $currentQtyStr = '0';
        }
        if ($expectedQtyStr === '') {
            $expectedQtyStr = '0';
        }
        if ($currentQtyStr !== $expectedQtyStr) {
            return $refuse(__('mobile.quantity_stale'));
        }

        $purchaseLineId = (int) $lineData['purchase_line_id'];

        /** @var PurchaseLine|null $sourceLine */
        $sourceLine = PurchaseLine::where('id', $purchaseLineId)
            ->where('company_id', $company->id)
            ->where('purchase_id', $this->purchaseId)
            ->whereHas('purchase', function ($q) use ($company) {
                $q->where('company_id', $company->id)
                    ->where('status', Purchase::STATUS_POSTED);
            })
            ->with(['productUnit.unit', 'product.baseUnit', 'lots'])
            ->first();

        if ($sourceLine === null) {
            return $refuse(__('refinement.source_line_not_found'));
        }

        $freshMaxReturnable = $this->freshCapacity($index, $sourceLine);
        if ($freshMaxReturnable === null) {
            return $refuse(__('staged_return.unavailable'));
        }

        // Resolve unit precision
        $unit = $sourceLine->productUnit !== null ? $sourceLine->productUnit->unit : $sourceLine->product?->baseUnit;
        $allowsFraction = $unit ? (bool) $unit->allows_fraction : false;
        $maxDecimals = $allowsFraction ? min(max(0, (int) $unit->decimal_places), 6) : 0;
        foreach ([(string) $sourceLine->quantity, (string) $freshMaxReturnable] as $historicalQuantity) {
            $decPart = explode('.', $historicalQuantity)[1] ?? '';
            $maxDecimals = max($maxDecimals, min(strlen(rtrim($decPart, '0')), 6));
        }

        $stepValue = $maxDecimals > 0
            ? '0.'.str_repeat('0', $maxDecimals - 1).'1'
            : '1';
        $stepBd = BigDecimal::of($stepValue);

        $rawCurrent = trim((string) $lineData['return_quantity']);
        if ($rawCurrent === '') {
            $rawCurrent = '0';
        }

        if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $rawCurrent) !== 1) {
            return $refuse(__('refinement.exact_string_required'));
        }

        try {
            $currentBd = BigDecimal::of($rawCurrent);
        } catch (\Throwable) {
            return $refuse(__('refinement.exact_string_required'));
        }

        if ($currentBd->isNegative()) {
            $currentBd = BigDecimal::zero();
        }

        foreach ($directions as $dir) {
            $isIncrement = in_array(strtolower(trim($dir)), ['up', '+', 'increment'], true);
            if ($isIncrement) {
                $currentBd = $currentBd->plus($stepBd);
                if ($currentBd->isGreaterThan($freshMaxReturnable)) {
                    $currentBd = $freshMaxReturnable;
                }
            } else {
                $currentBd = $currentBd->minus($stepBd);
                if ($currentBd->isNegative()) {
                    $currentBd = BigDecimal::zero();
                }
                if ($currentBd->isGreaterThan($freshMaxReturnable)) {
                    $currentBd = $freshMaxReturnable;
                }
            }
        }

        $formatted = (string) $currentBd->toScale($maxDecimals, RoundingMode::DOWN);
        $this->lines[$index]['return_quantity'] = $formatted;
        $this->resetErrorBag("lines.{$index}.return_quantity");
        $this->recalculateTotals();

        return ['ok' => true, 'quantity' => $formatted, 'minimumReached' => $currentBd->isZero()];
    }

    /**
     * Step return quantity for a purchase line within 0..currentremaining DB cap.
     */
    public function stepReturnQuantity(int|string $index, string $direction): void
    {
        $idx = (int) $index;
        $line = $this->lines[$idx] ?? null;
        if ($line === null) {
            return;
        }
        $identity = [];
        foreach (DocumentIdentity::FIELDS as $idField) {
            $identity[$idField] = $line[$idField] ?? null;
        }
        $this->batchStepQuantity($idx, $line['return_quantity'], $identity, [$direction], 'return_quantity');
    }

    /**
     * Set return quantity for a purchase line directly to full fresh returnable DB cap.
     */
    public function returnFullRemaining(int|string $index): void
    {
        $this->authorizePurchasing('purchasing.purchase.view');
        $company = $this->authorizePurchasing('purchasing.return.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        if (! array_key_exists($index, $this->lines)) {
            return;
        }

        if ($this->returnId !== null) {
            abort_unless(PurchaseReturn::where('company_id', $company->id)->whereKey($this->returnId)
                ->where('purchase_id', $this->purchaseId)->where('status', PurchaseReturn::STATUS_DRAFT)->exists(), 403);
        }
        $lineData = $this->lines[$index];
        $purchaseLineId = (int) $lineData['purchase_line_id'];

        /** @var PurchaseLine|null $sourceLine */
        $sourceLine = PurchaseLine::where('id', $purchaseLineId)
            ->where('company_id', $company->id)
            ->where('purchase_id', $this->purchaseId)
            ->whereHas('purchase', function ($q) use ($company) {
                $q->where('company_id', $company->id)
                    ->where('status', Purchase::STATUS_POSTED);
            })
            ->with(['productUnit.unit', 'product.baseUnit', 'lots'])
            ->first();

        if ($sourceLine === null) {
            $this->addError("lines.{$index}.return_quantity", __('refinement.source_line_not_found'));

            return;
        }

        $freshMaxReturnable = $this->freshCapacity((int) $index, $sourceLine);
        if ($freshMaxReturnable === null) {
            return;
        }

        $unit = $sourceLine->productUnit !== null ? $sourceLine->productUnit->unit : $sourceLine->product?->baseUnit;
        $allowsFraction = $unit ? (bool) $unit->allows_fraction : false;
        $maxDecimals = $allowsFraction ? min(max(0, (int) $unit->decimal_places), 6) : 0;
        foreach ([(string) $sourceLine->quantity, (string) $freshMaxReturnable] as $historicalQuantity) {
            $decPart = explode('.', $historicalQuantity)[1] ?? '';
            $maxDecimals = max($maxDecimals, min(strlen(rtrim($decPart, '0')), 6));
        }
        $allowsFraction = $maxDecimals > 0;

        $formatted = $maxDecimals > 0 ? (string) $freshMaxReturnable : (string) $freshMaxReturnable->toScale(0, RoundingMode::DOWN);
        $this->lines[$index]['return_quantity'] = $formatted;
        $this->resetErrorBag("lines.{$index}.return_quantity");
        $this->recalculateTotals();
    }

    private function freshCapacity(int $index, PurchaseLine $sourceLine): ?BigDecimal
    {
        $purchase = Purchase::where('company_id', $this->pageCompanyId)->whereKey($this->purchaseId)->firstOrFail();
        if ($this->staged) {
            if (! $this->refreshAvailability($purchase)) {
                $this->resetCalculatedTotals();
                $this->addError('return_source', __('staged_return.choose'));

                return null;
            }

            return BigDecimal::of($this->lines[$index]['remaining_quantity']);
        }

        $this->refreshLimits($purchase, collect([$sourceLine->id => $sourceLine]), $this->priorLines([$sourceLine->id]));

        return BigDecimal::of($this->lines[$index]['available_quantity']);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, PurchaseReturnLine>>
     */
    private function priorLines(array $ids): Collection
    {
        return PurchaseReturnLine::where('company_id', $this->pageCompanyId)
            ->whereIn('purchase_line_id', $ids)
            ->when($this->returnId !== null, fn ($q) => $q->where('purchase_return_id', '!=', $this->returnId))
            ->whereHas('purchaseReturn', fn ($q) => $q->where('company_id', $this->pageCompanyId)
                ->where('purchase_id', $this->purchaseId)->where('status', PurchaseReturn::STATUS_POSTED))
            ->get()->toBase()->groupBy(static fn (PurchaseReturnLine $line): int => (int) $line->purchase_line_id);
    }

    /**
     * Keep a purchase line's unreturned quantity separate from stock available
     * for confirmation. A draft does not reserve the stock or its lots.
     *
     * @param  Collection<int, PurchaseLine>  $sources
     * @param  Collection<int, Collection<int, PurchaseReturnLine>>  $prior
     */
    private function refreshLimits(Purchase $purchase, Collection $sources, Collection $prior): void
    {
        $lotIds = $sources->flatMap(fn ($source) => $source->lots->pluck('id'));
        $lotReturns = $lotIds->isEmpty() ? collect() : DB::table('purchase_return_allocations as a')
            ->join('purchase_returns as r', 'a.purchase_return_id', '=', 'r.id')
            ->where('r.company_id', $purchase->company_id)->where('a.company_id', $purchase->company_id)
            ->where('r.purchase_id', $purchase->id)->where('r.status', PurchaseReturn::STATUS_POSTED)
            ->whereIn('a.purchase_line_lot_id', $lotIds)
            ->selectRaw('a.purchase_line_lot_id, SUM(a.quantity) as returned')
            ->groupBy('a.purchase_line_lot_id')->pluck('returned', 'purchase_line_lot_id');

        $balances = $this->staged ? collect() : InventoryBalance::where('company_id', $purchase->company_id)
            ->where('warehouse_id', $purchase->warehouse_id)->whereIn('product_id', $sources->pluck('product_id'))
            ->pluck('quantity_base', 'product_id');
        $lotBalances = $this->staged || $lotIds->isEmpty() ? collect() : InventoryLotBalance::where('company_id', $purchase->company_id)
            ->where('warehouse_id', $purchase->warehouse_id)
            ->whereIn('lot_id', $sources->flatMap(fn ($source) => $source->lots->pluck('created_inventory_lot_id')))
            ->pluck('quantity_base', 'lot_id');

        foreach ($this->lines as $idx => $line) {
            $source = $sources->get($line['purchase_line_id']);
            if (! $source) {
                continue;
            }
            $this->lines[$idx]['line_total'] = null;
            $returned = BigDecimal::zero();
            foreach ($prior->get($source->id, []) as $previous) {
                $returned = $returned->plus($previous->quantity);
            }
            $remaining = BigDecimal::max('0', BigDecimal::of($source->quantity)->minus($returned));
            $this->lines[$idx]['prior_returned_quantity'] = (string) $returned;
            $ratio = BigDecimal::of($source->unit_conversion_ratio);
            $available = $this->staged ? BigDecimal::min($remaining, $line['remaining_quantity']) : $remaining;
            if (! $this->staged && $source->stock_movement_id !== null && $ratio->isPositive()) {
                $stock = BigDecimal::of($balances->get($source->product_id, '0'))->dividedBy($ratio, 6, RoundingMode::DOWN);
                $available = BigDecimal::min($remaining, BigDecimal::max('0', $stock));
            }
            $lots = $source->lots->keyBy('id');
            $lotCapacity = BigDecimal::zero();
            foreach ($line['allocations'] as $key => $allocation) {
                $lot = $lots->get($allocation['purchase_line_lot_id']);
                if (! $lot) {
                    continue;
                }
                $previous = (string) $lotReturns->get($lot->id, '0');
                $left = BigDecimal::max('0', BigDecimal::of($lot->quantity)->minus($previous));
                $stock = $this->staged ? BigDecimal::of($allocation['available_quantity'])
                    : ($ratio->isPositive() ? BigDecimal::of($lotBalances->get($lot->created_inventory_lot_id, '0'))->dividedBy($ratio, 6, RoundingMode::DOWN) : BigDecimal::zero());
                $this->lines[$idx]['allocations'][$key]['prior_returned_quantity'] = $previous;
                $this->lines[$idx]['allocations'][$key]['remaining_quantity'] = (string) $left;
                $this->lines[$idx]['allocations'][$key]['available_quantity'] = (string) $stock;
                $lotCapacity = $lotCapacity->plus(BigDecimal::min($left, BigDecimal::max('0', $stock)));
            }
            if ($lots->isNotEmpty()) {
                $available = BigDecimal::min($available, $lotCapacity);
            }
            $this->lines[$idx]['remaining_quantity'] = (string) ($this->staged ? $available : $remaining)->toScale(6);
            $this->lines[$idx]['available_quantity'] = (string) $available->toScale(6);
            $this->lines[$idx]['quantity_step'] = QuantityStep::forUnit($source->productUnit->unit, [(string) $source->quantity, (string) $remaining, (string) $available]);
        }
    }

    public function recalculate(): void
    {
        $this->recalculateTotals();
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'lines.') && (str_ends_with($property, '.return_quantity') || str_ends_with($property, '.quantity'))) {
            $this->resetErrorBag($property);
            if (str_contains($property, '.allocations.')) {
                $this->resetErrorBag(strstr($property, '.allocations.', true).'.return_quantity');
            }
            $this->recalculateTotals();
        }
    }

    public function recalculateTotals(): void
    {
        if (! isset($this->purchaseId)) {
            $this->resetTotals();

            return;
        }

        $company = app(CompanyContext::class)->company();

        /** @var Purchase|null $purchase */
        $purchase = Purchase::where('company_id', $company->id)
            ->where('id', $this->purchaseId)
            ->where('status', Purchase::STATUS_POSTED)
            ->first();

        if ($purchase === null) {
            $this->resetTotals();
            $this->addError('save', __('return_workflow.unavailable'));

            return;
        }

        // Avoid leaking restricted cost values: verify purchasing.cost.view
        if (auth()->check() && ! auth()->user()->hasPermissionTo('purchasing.cost.view')) {
            $this->resetTotals();

            return;
        }

        $this->resetErrorBag(['save', 'lines', 'lines.*.return_quantity', 'lines.*.allocations.*.quantity']);
        $this->currencyCode = (string) $purchase->currency_code;

        $priorReturnsQuery = DB::table('purchase_returns')
            ->where('company_id', $company->id)
            ->where('purchase_id', $this->purchaseId)
            ->where('status', PurchaseReturn::STATUS_POSTED);

        if ($this->returnId !== null) {
            $priorReturnsQuery->where('id', '!=', $this->returnId);
        }

        $priorReturnsTotal = (string) $priorReturnsQuery->sum('grand_total_currency');
        $origPurchaseTotal = BigDecimal::of((string) $purchase->grand_total_currency);
        $preReturn = $origPurchaseTotal->minus(BigDecimal::of($priorReturnsTotal ?: '0'));
        $this->preReturnTotal = (string) $preReturn->toScale(6);

        if ($this->staged && ! $this->refreshAvailability($purchase)) {
            $this->returnCalculationError = null;
            $this->resetCalculatedTotals();

            return;
        }

        $sourceLineIds = [];
        foreach ($this->lines as $line) {
            $sourceLineIds[] = (int) $line['purchase_line_id'];
        }

        if (empty($sourceLineIds)) {
            $this->resetCalculatedTotals();

            return;
        }

        $sourceLines = PurchaseLine::where('company_id', $company->id)
            ->where('purchase_id', $this->purchaseId)
            ->whereIn('id', $sourceLineIds)
            ->with(['lots', 'productUnit.unit'])
            ->get()
            ->keyBy('id');

        $allPriorReturnLines = $this->priorLines($sourceLines->keys()->all());
        $this->refreshLimits($purchase, $sourceLines, $allPriorReturnLines);

        $returnSubtotal = BigDecimal::zero();
        $returnDiscount = BigDecimal::zero();
        $returnTax = BigDecimal::zero();
        $returnTotal = BigDecimal::zero();
        $hasPositiveReturn = false;

        $calculator = app(PurchaseReturnAmounts::class);

        $returnRecord = $this->returnId !== null
            ? PurchaseReturn::where('company_id', $company->id)->where('id', $this->returnId)->first()
            : null;
        /** @var int|null $frozenPrecision */
        $frozenPrecision = $returnRecord?->getAttribute('currency_minor_units')
            ?? $purchase->getAttribute('currency_minor_units');

        foreach ($this->lines as $idx => $line) {
            $field = "lines.{$idx}.return_quantity";
            $qtyStr = trim((string) $line['return_quantity']);
            if ($qtyStr === '' || $qtyStr === '0') {
                continue;
            }

            if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $qtyStr) !== 1) {
                $this->returnCalculationError = __('purchasing.invalid_return_quantity');
                $this->addError($field, $this->returnCalculationError);
                $this->resetCalculatedTotals();

                return;
            }

            try {
                $qty = BigDecimal::of($qtyStr);
            } catch (\Throwable) {
                $this->returnCalculationError = __('purchasing.invalid_return_quantity');
                $this->addError($field, $this->returnCalculationError);
                $this->resetCalculatedTotals();

                return;
            }

            if (! $qty->isPositive()) {
                continue;
            }

            $purchaseLineId = (int) $line['purchase_line_id'];
            $sourceLine = $sourceLines->get($purchaseLineId);
            if ($sourceLine === null) {
                $this->returnCalculationError = __('refinement.source_line_not_found');
                $this->addError($field, $this->returnCalculationError);
                $this->resetCalculatedTotals();

                return;
            }

            $priorLinesForLine = $allPriorReturnLines->get($sourceLine->id, collect());
            $serverMaxReturnable = BigDecimal::of($line['remaining_quantity']);
            if ($this->staged) {
                $allocated = BigDecimal::zero();
                foreach ($line['allocations'] as $key => $allocation) {
                    $value = trim((string) $allocation['quantity']);
                    if ($value !== '' && (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $value) !== 1
                        || BigDecimal::of($value)->isGreaterThan($allocation['available_quantity']))) {
                        $this->returnCalculationError = __('purchasing.allocation_quantity_exceeds_lot');
                        $this->addError("lines.{$idx}.allocations.{$key}.quantity", $this->returnCalculationError);
                        $this->resetCalculatedTotals();

                        return;
                    }
                    if ($value !== '') {
                        $allocated = $allocated->plus($value);
                    }
                }
                if ($line['track_expiry'] && ! $allocated->isEqualTo($qty)) {
                    $this->returnCalculationError = __('purchasing.lot_allocation_mismatch');
                    $this->addError($field, $this->returnCalculationError);
                    $this->resetCalculatedTotals();

                    return;
                }
            }

            if ($qty->isGreaterThan($serverMaxReturnable)) {
                $this->returnCalculationError = __('purchasing.return_quantity_exceeds_remaining');
                $this->addError($field, $this->returnCalculationError);
                $this->resetCalculatedTotals();

                return;
            }

            try {
                $lineAmounts = $calculator->calculateLine(
                    $sourceLine,
                    $qty,
                    $priorLinesForLine,
                    $purchase->currency_code,
                    $frozenPrecision
                );
                $this->lines[$idx]['line_total'] = (string) $lineAmounts['total'];
                $returnSubtotal = $returnSubtotal->plus($lineAmounts['subtotal']);
                $returnDiscount = $returnDiscount->plus($lineAmounts['discount']);
                $returnTax = $returnTax->plus($lineAmounts['tax']);
                $returnTotal = $returnTotal->plus($lineAmounts['total']);
                $hasPositiveReturn = true;
            } catch (\Throwable) {
                $this->returnCalculationError = __('purchasing.return_calculation_failed');
                $this->addError($field, $this->returnCalculationError);
                $this->resetCalculatedTotals();

                return;
            }
        }

        if (! $hasPositiveReturn) {
            $this->returnCalculationError = null;
            $this->resetCalculatedTotals();

            return;
        }

        $this->returnCalculationError = null;
        $this->hasReturnQuantities = $hasPositiveReturn;
        $this->returnSubtotal = (string) $returnSubtotal->toScale(6);
        $this->returnDiscount = (string) $returnDiscount->toScale(6);
        $this->returnTax = (string) $returnTax->toScale(6);
        $this->returnTotal = (string) $returnTotal->toScale(6);
        $this->postReturnTotal = (string) $preReturn->minus($returnTotal)->toScale(6);
    }

    private function resetCalculatedTotals(): void
    {
        $this->returnSubtotal = null;
        $this->returnDiscount = null;
        $this->returnTax = null;
        $this->returnTotal = null;
        $this->postReturnTotal = null;
        $this->hasReturnQuantities = false;
    }

    private function resetTotals(): void
    {
        $this->currencyCode = '';
        $this->preReturnTotal = null;
        $this->returnCalculationError = null;
        $this->resetCalculatedTotals();
    }

    public function saveAndConfirm(): void
    {
        $this->saveDraft(true);
    }

    public function saveDraft(bool $confirm = false): void
    {
        $this->authorizePurchasing('purchasing.purchase.view');
        $company = $this->authorizePurchasing('purchasing.return.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $this->resetErrorBag();

        if ($confirm && $this->needsTransferPermission()) {
            $this->addError('save', __('staged_return.handoff'));

            return;
        }

        if (trim($this->return_date) === '') {
            $this->addError('return_date', __('purchasing.return_date_required'));

            return;
        }

        if ($this->return_date < $this->purchaseDate) {
            $this->addError('return_date', __('purchasing.return_date_before_purchase'));

            return;
        }

        $header = [$this->purchaseId, $this->return_date, trim($this->reason), trim($this->notes)];
        if ($this->staged) {
            $header[] = $this->returnSource;
        }
        $deferPosting = $this->staged && $confirm;
        $return = $this->saveReturnOnce(PurchaseReturn::class, $this->returnPublicId, $confirm, $header,
            fn () => $this->persistReturn($company, $confirm && ! $deferPosting), $deferPosting);
        if ($deferPosting && $return?->isDraft()) {
            $return = $this->postStagedDraft($return);
        }
        if ($this->staged && $return?->isDraft()) {
            $this->useSavedDraft($return);
            $this->beginReturnRequest($return);
        }
        if ($return === null || ($confirm && $return->isDraft())) {
            return;
        }
        session()->flash('success', __($confirm ? 'return_workflow.confirmed' : 'return_workflow.saved'));
        $this->redirect(route('purchase-returns.show', $return->public_id), navigate: true);
    }

    private function persistReturn(Company $company, bool $confirm): ?PurchaseReturn
    {
        $this->recalculateTotals();
        if ($this->staged) {
            if ($this->receiptDate !== null && $this->return_date < $this->receiptDate) {
                $this->addError('return_date', __('return_origin.before_receipt'));

                return null;
            }
            if (! $this->sourceReady || $this->preReturnTotal === null) {
                if (! $this->getErrorBag()->has('return_source')) {
                    $this->addError('return_source', __('staged_return.choose'));
                }

                return null;
            }
        }

        if ($this->preReturnTotal === null) {
            return null;
        }

        $actionLines = [];
        foreach ($this->lines as $idx => $line) {
            $qtyStr = trim($line['return_quantity']);
            if ($qtyStr === '' || $qtyStr === '0') {
                continue;
            }

            if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $qtyStr) !== 1) {
                $this->addError("lines.{$idx}.return_quantity", __('purchasing.invalid_return_quantity'));

                return null;
            }
            $qty = BigDecimal::of($qtyStr);

            if (! $qty->isPositive()) {
                continue;
            }

            $rem = BigDecimal::of($line['remaining_quantity']);
            if ($qty->isGreaterThan($rem)) {
                $this->addError("lines.{$idx}.return_quantity", __('purchasing.return_quantity_exceeds_remaining'));
                $this->addError('save', __('purchasing.return_quantity_exceeds_remaining'));

                return null;
            }

            $lineData = [
                'purchase_line_id' => $line['purchase_line_id'],
                'quantity' => (string) $qty,
            ];

            if ($line['track_expiry']) {
                $allocSum = BigDecimal::zero();
                $lineAllocations = [];
                foreach ($line['allocations'] as $aIdx => $alloc) {
                    $aQtyStr = trim($alloc['quantity']);
                    if ($aQtyStr === '' || $aQtyStr === '0') {
                        continue;
                    }

                    if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $aQtyStr) !== 1) {
                        $this->addError("lines.{$idx}.allocations.{$aIdx}.quantity", __('purchasing.invalid_return_quantity'));

                        return null;
                    }
                    $aQty = BigDecimal::of($aQtyStr);

                    if ($this->staged && $aQty->isGreaterThan($alloc['available_quantity'])) {
                        $this->addError("lines.{$idx}.allocations.{$aIdx}.quantity", __('purchasing.allocation_quantity_exceeds_lot'));

                        return null;
                    }

                    if ($aQty->isPositive()) {
                        $lineAllocations[] = [
                            'original_stock_movement_id' => $alloc['original_stock_movement_id'],
                            'purchase_line_lot_id' => $alloc['purchase_line_lot_id'],
                            'inventory_lot_id' => $alloc['inventory_lot_id'],
                            'quantity' => (string) $aQty,
                        ];
                        $allocSum = $allocSum->plus($aQty);
                    }
                }

                if (! $allocSum->isEqualTo($qty)) {
                    $this->addError("lines.{$idx}.return_quantity", __('purchasing.lot_allocation_mismatch'));

                    return null;
                }

                $lineData['allocations'] = $lineAllocations;
            }

            $actionLines[] = $lineData;
        }

        if ($this->returnCalculationError !== null) {
            $this->addError('save', $this->returnCalculationError);

            return null;
        }

        if (empty($actionLines)) {
            $this->addError('lines.0.return_quantity', __('return_workflow.enter_quantity'));

            return null;
        }

        try {
            if ($this->mode === 'create') {
                $action = app(CreatePurchaseReturnDraftAction::class);
                $return = $action->execute($company, auth()->user(), [
                    'purchase_id' => $this->purchaseId,
                    'return_date' => $this->return_date,
                    'reason' => trim($this->reason) !== '' ? trim($this->reason) : null,
                    'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
                    'lines' => $actionLines,
                    ...($this->staged ? ['return_source' => $this->returnSource] : []),
                ], new Ulid($this->returnRequestId));
            } else {
                $action = app(UpdatePurchaseReturnDraftAction::class);
                $return = PurchaseReturn::where('company_id', $company->id)
                    ->where('id', $this->returnId)
                    ->firstOrFail();

                $return = $action->execute($return, auth()->user(), [
                    'return_date' => $this->return_date,
                    'reason' => trim($this->reason) !== '' ? trim($this->reason) : null,
                    'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
                    'lines' => $actionLines,
                    ...($this->staged ? ['return_source' => $this->returnSource] : []),
                ]);
            }
        } catch (PurchaseReturnValidationException $e) {
            $this->recalculateTotals();
            $this->addError('save', __($e->translationKey, $e->translationParams));
            if (preg_match('/for (?:purchase )?line \[(\d+)\]/', $e->getMessage(), $matches)) {
                $failedLineId = (int) $matches[1];
                foreach ($this->lines as $idx => $l) {
                    if ((int) $l['purchase_line_id'] === $failedLineId) {
                        $this->addError("lines.{$idx}.return_quantity", __($e->translationKey, $e->translationParams));
                        break;
                    }
                }
            }

            return null;
        } catch (InvalidArgumentException $e) {
            $msg = match (true) {
                str_starts_with($e->getMessage(), 'Requested return quantity') => __('purchasing.return_quantity_exceeds_remaining'),
                $e->getMessage() === 'Original warehouse is inactive.' => __('purchasing.inactive_warehouse'),
                $e->getMessage() === 'Return date cannot be earlier than original purchase date.' => __('purchasing.return_date_before_purchase'),
                $e->getMessage() === 'Purchase return must contain at least one line.' => __('purchasing.at_least_one_return_line_required'),
                $e->getMessage() === 'Purchase return line quantity must be positive.' => __('purchasing.positive_return_quantity_required'),
                $e->getMessage() === 'Purchase return line quantity exceeds remaining returnable quantity.' => __('purchasing.return_quantity_exceeds_remaining'),
                $e->getMessage() === 'Allocations required for expiry-tracked product.' => __('purchasing.allocations_required_for_expiry'),
                $e->getMessage() === 'Allocations are not supported for non-expiry products.' => __('purchasing.allocations_unsupported_for_non_expiry'),
                $e->getMessage() === 'Expiry allocation quantity must be positive.' => __('purchasing.positive_allocation_quantity_required'),
                $e->getMessage() === 'Sum of allocations must match line quantity.' => __('purchasing.lot_allocation_mismatch'),
                $e->getMessage() === 'Allocation quantity exceeds remaining lot quantity.' => __('purchasing.allocation_quantity_exceeds_lot'),
                $e->getMessage() === 'Original stock movement does not belong to this purchase lot.' => __('purchasing.invalid_lot_movement'),
                $e->getMessage() === 'Original stock movement not found.' => __('purchasing.lot_movement_not_found'),
                $e->getMessage() === 'Original transaction currency is disabled in the company.' => __('purchasing.disabled_currency'),
                $e->getMessage() === 'Historical purchase tax account is missing or inactive.' => __('purchasing.inactive_tax_account'),
                default => __('purchasing.draft_save_failed'),
            };
            $this->addError('save', $msg);
            if (preg_match('/for (?:purchase )?line \[(\d+)\]/', $e->getMessage(), $matches)) {
                $failedLineId = (int) $matches[1];
                foreach ($this->lines as $idx => $l) {
                    if ((int) $l['purchase_line_id'] === $failedLineId) {
                        $this->addError("lines.{$idx}.return_quantity", __('purchasing.return_quantity_exceeds_remaining'));
                        break;
                    }
                }
            }

            return null;
        }

        return $confirm ? $this->postReturn($return) : $return;
    }

    private function postStagedDraft(PurchaseReturn $draft): PurchaseReturn
    {
        // The draft commits independently. Recheck it under the company lock before posting.
        $revision = $this->returnRevision($draft);

        return app(TenantWriteAccess::class)->transaction($this->pageCompanyId, function () use ($draft, $revision) {
            $guard = app(SalesActorGuard::class);
            $guard->lockAndAuthorize($this->pageCompanyId, auth()->user(), 'purchasing.purchase.view');
            if ($this->returnSource !== 'transit') {
                $guard->lockAndAuthorize($this->pageCompanyId, auth()->user(), 'inventory.stock.transfer');
            }
            $current = PurchaseReturn::where('company_id', $this->pageCompanyId)->lockForUpdate()->findOrFail($draft->id);
            if ($current->isVoid() || $revision !== $this->returnRevision($current)) {
                throw ValidationException::withMessages(['save' => __('workflow.saved_draft_changed')]);
            }

            return $current->isPosted() ? $current : $this->postReturn($current);
        }, attempts: 3);
    }

    private function postReturn(PurchaseReturn $return): PurchaseReturn
    {
        try {
            return app(PostPurchaseReturnAction::class)->execute($return, auth()->user());
        } catch (InvalidArgumentException|\DomainException|ModelNotFoundException|InvalidInventoryMovementException|InvalidUnitConversionException|InvalidQuantityException|InsufficientStockException $exception) {
            $this->useSavedDraft($return);
            $this->recalculateTotals();
            $this->addError('save', match (true) {
                $exception instanceof PurchaseReturnValidationException => __($exception->translationKey, $exception->translationParams),
                $exception instanceof InsufficientStockException => __('return_workflow.stock_changed'),
                default => __('return_workflow.confirm_failed'),
            });
            if ($exception instanceof InsufficientStockException) {
                foreach ($this->lines as $idx => $line) {
                    if (filled($line['return_quantity']) && BigDecimal::of(trim($line['return_quantity']))->isGreaterThan($line['available_quantity'])) {
                        $this->addError("lines.{$idx}.return_quantity", __('return_workflow.stock_changed'));
                    }
                }
            }

            return $return;
        }
    }

    private function useSavedDraft(PurchaseReturn $return): void
    {
        $this->mode = 'edit';
        $this->returnId = (int) $return->id;
        $this->returnPublicId = $return->public_id;
    }
}
