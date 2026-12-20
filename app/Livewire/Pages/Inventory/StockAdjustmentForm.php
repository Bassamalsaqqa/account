<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory;

use App\Actions\Inventory\AdjustStockAction;
use App\Application\Inventory\AvailableLotQuery;
use App\Application\Inventory\InventoryFormAvailability;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Pages\Inventory\Concerns\AuthorizesInventoryPages;
use App\Livewire\Pages\Inventory\Concerns\HandlesInventoryDraftControls;
use App\Models\Company;
use App\Models\InventoryLot;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class StockAdjustmentForm extends Component
{
    use AuthorizesInventoryPages;
    use HandlesInventoryDraftControls;
    use HandlesSearchableSelectors;

    protected function authorizeInventoryContext(): Company
    {
        return $this->authorizeInventory('inventory.stock.adjust');
    }

    protected function authorizeInventoryContextReadOnly(): Company
    {
        return $this->authorizeInventoryReadOnly('inventory.stock.adjust');
    }

    public ?int $product_id = null;

    public ?int $warehouse_id = null;

    public string $type = StockMovement::TYPE_ADJUSTMENT_INCREASE;

    public string $quantity = '';

    public ?int $unit_id = null;

    public string $unit_cost_base = '';

    public ?int $lot_id = null;

    public string $lot_number = '';

    public string $expiry_date = '';

    public string $reason = '';

    public string $movement_date = '';

    public string $formIdempotencyKey = '';

    public ?string $successMessage = null;

    public ?string $errorMessage = null;

    public function mount(CompanyContext $context): void
    {
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizeInventoryContextReadOnly();
        $this->movement_date = now($company->timezone)->toDateString();
        $this->formIdempotencyKey = (string) Str::ulid();

        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)
            ->orderByDesc('is_default')->limit(2)->get(['id', 'is_default']);
        $this->warehouse_id = $warehouses->count() === 1 ? $warehouses->first()->id : $warehouses->firstWhere('is_default', true)?->id;
    }

    public function updatedProductId(): void
    {
        $this->lot_id = null;
        $this->lot_number = '';
        $this->expiry_date = '';

        $company = $this->authorizeInventory('inventory.stock.adjust');
        if ($this->product_id) {
            $product = Product::where('company_id', $company->id)->where('active', true)->where('track_stock', true)->find($this->product_id);
            if ($product) {
                $unitValid = $this->unit_id && ($this->unit_id === $product->base_unit_id || ProductUnit::where('company_id', $company->id)->where('product_id', $product->id)->where('unit_id', $this->unit_id)->where('active', true)->exists());
                if (! $unitValid) {
                    $this->unit_id = $product->base_unit_id;
                }
            }
        } else {
            $this->unit_id = null;
        }
    }

    public function updatedWarehouseId(): void
    {
        $this->lot_id = null;
    }

    public function updatedMovementDate(): void
    {
        $this->lot_id = null;
        $this->resetErrorBag('lot_id');
    }

    public function updatedType(): void
    {
        $this->lot_id = null;
        $this->lot_number = '';
        $this->expiry_date = '';
    }

    public function save(CompanyContext $context, AdjustStockAction $action): void
    {
        $company = $this->authorizeInventory('inventory.stock.adjust');
        /** @var User $user */
        $user = auth()->user();
        $canViewCost = $user->hasPermissionTo('inventory.cost.view');

        $this->errorMessage = null;
        $this->successMessage = null;

        $validated = $this->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $company->id)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $company->id)],
            'type' => ['required', 'string', Rule::in([
                StockMovement::TYPE_ADJUSTMENT_INCREASE,
                StockMovement::TYPE_ADJUSTMENT_DECREASE,
                StockMovement::TYPE_DAMAGE_OR_LOSS,
            ])],
            'quantity' => ['required', 'regex:/\A\d+(\.\d+)?\z/', 'gt:0'],
            'unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')->where('company_id', $company->id)],
            'unit_cost_base' => ['nullable', 'regex:/\A\d+(\.\d+)?\z/', 'min:0'],
            'lot_id' => ['nullable', 'integer', Rule::exists('inventory_lots', 'id')->where('company_id', $company->id)],
            'lot_number' => ['nullable', 'string', 'max:128'],
            'expiry_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:500'],
            'movement_date' => ['required', 'date'],
        ], StockFormFeedback::messages(), StockFormFeedback::fields());

        /** @var Product $product */
        $product = Product::where('company_id', $company->id)->where('id', $validated['product_id'])->firstOrFail();
        /** @var Warehouse $warehouse */
        $warehouse = Warehouse::where('company_id', $company->id)->where('id', $validated['warehouse_id'])->firstOrFail();

        // Lot requirements
        if ($product->track_expiry) {
            if ($validated['type'] !== StockMovement::TYPE_ADJUSTMENT_INCREASE && empty($validated['lot_id'])) {
                $this->addError('lot_id', __('inventory.lot_required_for_expiry_decrease'));

                return;
            }
            if ($validated['type'] !== StockMovement::TYPE_ADJUSTMENT_INCREASE && ! empty($validated['lot_id'])) {
                $lot = InventoryLot::where('company_id', $company->id)->where('product_id', $product->id)->find($validated['lot_id']);
                if ($lot?->expiry_date !== null && $lot->expiry_date->toDateString() < $validated['movement_date']) {
                    $this->addError('lot_id', __('inventory.expired_lot_use_expiry_center'));

                    return;
                }
            }
        }

        $rawCost = trim($this->unit_cost_base);
        $isCostProvided = $rawCost !== '';

        if (! $canViewCost && $isCostProvided) {
            abort(403);
        }

        $cost = null;
        if ($canViewCost && $isCostProvided) {
            $cost = $rawCost;
        }

        if (empty($this->formIdempotencyKey)) {
            $this->formIdempotencyKey = (string) Str::ulid();
        }

        $idempotencyKey = 'adj-'.$this->formIdempotencyKey;

        try {
            $action->execute(
                company: $company,
                product: $product,
                warehouse: $warehouse,
                type: $validated['type'],
                quantity: Quantity::of($validated['quantity']),
                reason: $validated['reason'],
                user: $user,
                idempotencyKey: $idempotencyKey,
                unitCostBase: $cost,
                unitId: $validated['unit_id'] ?: null,
                lotId: ! empty($validated['lot_id']) ? (int) $validated['lot_id'] : null,
                lotNumber: ! empty($validated['lot_number']) ? $validated['lot_number'] : null,
                expiryDate: ! empty($validated['expiry_date']) ? $validated['expiry_date'] : null,
                movementDate: $validated['movement_date'],
            );

            $this->reset(['quantity', 'unit_cost_base', 'lot_id', 'lot_number', 'expiry_date', 'reason']);
            $this->formIdempotencyKey = (string) Str::ulid();
            $this->successMessage = __('inventory.adjustment_success');
            $this->errorMessage = null;
        } catch (\Throwable $e) {
            [$field, $this->errorMessage] = StockFormFeedback::failure($e);
            if ($field !== null) {
                $this->addError($field, $this->errorMessage);
            }
        }
    }

    public function boot(): void
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizeInventoryReadOnly('inventory.stock.adjust');
        }
    }

    public function render(CompanyContext $context): View
    {
        $company = $this->authorizeInventoryReadOnly('inventory.stock.adjust');

        /** @var User $user */
        $user = auth()->user();
        $canViewCost = $user->hasPermissionTo('inventory.cost.view');

        $productsQuery = Product::where('company_id', $company->id)
            ->where('active', true)
            ->where('track_stock', true);

        $products = $productsQuery->orderBy('name_ar')->orderBy('id')->limit(25)->get(['id', 'name_ar', 'name_en', 'sku']);
        $warehouses = Warehouse::where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('is_default', 'desc')
            ->orderBy('name_ar')
            ->get();

        $selectedProduct = $this->product_id
            ? Product::with(['baseUnit', 'productUnits.unit'])->where('company_id', $company->id)->find($this->product_id)
            : null;

        if ($selectedProduct && ! $products->contains('id', $selectedProduct->id)) {
            $products->prepend($selectedProduct);
        }

        $availableUnits = collect();
        $availableLots = collect();

        if ($selectedProduct) {
            $unitsList = [];
            if ($selectedProduct->baseUnit !== null) {
                $unitsList[] = $selectedProduct->baseUnit;
            }
            foreach ($selectedProduct->productUnits as $pu) {
                if ($pu->unit !== null) {
                    $unitsList[] = $pu->unit;
                }
            }
            $availableUnits = collect($unitsList)->unique('id')->values();

            if ($selectedProduct->track_expiry && $this->warehouse_id) {
                $availableLots = app(AvailableLotQuery::class)->get($company->id, $selectedProduct->id, $this->warehouse_id);
                $referenceDate = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $this->movement_date) === 1
                    ? $this->movement_date : now($company->timezone)->toDateString();
                $availableLots = $availableLots->filter(fn ($balance) => $balance->lot?->expiry_date === null || $balance->lot->expiry_date->toDateString() >= $referenceDate);
            }
        }

        return view('livewire.pages.inventory.stock-adjustment-form', [
            'canBrowseStock' => auth()->user()->hasAnyPermission(['inventory.stock.view', 'inventory.product.manage']),
            'products' => $products,
            'warehouses' => $warehouses,
            'selectedProduct' => $selectedProduct,
            'stockAvailability' => app(InventoryFormAvailability::class)->forProduct((int) $company->id, $selectedProduct, $this->warehouse_id),
            'availableUnits' => $availableUnits,
            'availableLots' => $availableLots,
            'canViewCost' => $canViewCost,
            'company' => $company,
            'lotReferenceDate' => now($company->timezone)->startOfDay(),
        ]);
    }
}
