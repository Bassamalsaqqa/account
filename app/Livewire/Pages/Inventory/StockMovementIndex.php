<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory;

use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Concerns\HasTablePageSize;
use App\Livewire\Pages\Inventory\Concerns\AuthorizesInventoryPages;
use App\Livewire\Pages\Inventory\Concerns\ResolvesStockDocuments;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class StockMovementIndex extends Component
{
    use AuthorizesInventoryPages;
    use HandlesSearchableSelectors;
    use HasTablePageSize;
    use ResolvesStockDocuments;
    use WithPagination;

    #[Url(as: 'product')]
    public ?string $productFilter = null;

    #[Url(as: 'warehouse')]
    public string $warehouseFilter = '';

    #[Url(as: 'type')]
    public string $typeFilter = '';

    #[Url(as: 'from')]
    public string $fromDate = '';

    #[Url(as: 'to')]
    public string $toDate = '';

    public function updatedProductFilter(): void
    {
        $this->resetPage();
    }

    public function updatedWarehouseFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatedFromDate(): void
    {
        $this->resetPage();
    }

    public function updatedToDate(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['productFilter', 'warehouseFilter', 'typeFilter', 'fromDate', 'toDate']);
        $this->resetPage();
    }

    public function mount(CompanyContext $context): void
    {
        abort_unless(auth()->check() && $context->hasCompany(), 403);
        $this->pageCompanyId = $context->companyId();
    }

    public function render(): View
    {
        /** @var User $user */
        $user = auth()->user();
        abort_unless(auth()->check(), 403);
        $company = $this->authorizeInventoryReadOnly(
            $user->hasPermissionTo('inventory.stock.view') ? 'inventory.stock.view' : 'inventory.product.manage'
        );

        $canViewCost = $user->hasPermissionTo('inventory.cost.view');

        $query = StockMovement::where('company_id', $company->id)
            ->with(['product.baseUnit', 'unit', 'warehouse', 'lot', 'user']);

        if ($this->productFilter !== '' && $this->productFilter !== null) {
            $query->where('product_id', $this->productFilter);
        }

        if ($this->warehouseFilter !== '') {
            $query->where('warehouse_id', $this->warehouseFilter);
        }

        if ($this->typeFilter !== '') {
            $query->where('movement_type', $this->typeFilter);
        }

        $dateErrors = validator($this->only(['fromDate', 'toDate']), [
            'fromDate' => ['nullable', 'date_format:Y-m-d'],
            'toDate' => ['nullable', 'date_format:Y-m-d', ...($this->fromDate !== '' ? ['after_or_equal:fromDate'] : [])],
        ])->errors();

        if ($dateErrors->isNotEmpty()) {
            // Do not show unfiltered history or let the database coerce a malformed URL date.
            $query->whereRaw('1 = 0');
        } else {
            if ($this->fromDate !== '') {
                $query->where('movement_date', '>=', $this->fromDate);
            }
            if ($this->toDate !== '') {
                $query->where('movement_date', '<=', $this->toDate);
            }
        }

        if (! $canViewCost) {
            $query->select(['id', 'public_id', 'company_id', 'movement_date', 'movement_type',
                'source_type', 'source_id', 'warehouse_id', 'product_id', 'unit_id', 'lot_id',
                'source_quantity', 'quantity_delta_base', 'inventory_operation_id', 'created_by', 'reason']);
        }
        $movements = $query->orderByDesc('movement_date')->orderByDesc('id')->paginate($this->tablePageSize());

        $products = Product::where('company_id', $company->id)
            ->orderBy('name_ar')
            ->orderBy('id')
            ->limit(25)
            ->get(['id', 'name_ar', 'name_en', 'sku']);

        if ($this->productFilter !== '' && $this->productFilter !== null && ! $products->contains('id', (int) $this->productFilter)) {
            $selected = Product::where('company_id', $company->id)
                ->where('id', (int) $this->productFilter)
                ->first(['id', 'name_ar', 'name_en', 'sku']);
            if ($selected) {
                $products->prepend($selected);
            }
        }

        $warehouses = Warehouse::where('company_id', $company->id)->orderBy('name_ar')->get(['id', 'name_ar', 'name_en']);

        // A warehouse filter can hide the other leg. Pair by the canonical
        // transfer operation, never by product, day or the generic source ID.
        $operations = $movements->getCollection()
            ->whereIn('movement_type', [StockMovement::TYPE_TRANSFER_OUT, StockMovement::TYPE_TRANSFER_IN])
            ->pluck('inventory_operation_id')->filter()->unique();
        $transferWarehouses = [];
        if ($operations->isNotEmpty()) {
            $locations = $warehouses->keyBy('id');
            $legs = StockMovement::where('company_id', $company->id)
                ->whereIn('inventory_operation_id', $operations)
                ->whereIn('movement_type', [StockMovement::TYPE_TRANSFER_OUT, StockMovement::TYPE_TRANSFER_IN])
                ->distinct()->get(['inventory_operation_id', 'movement_type', 'warehouse_id']);
            foreach ($legs as $leg) {
                $transferWarehouses[$leg->inventory_operation_id][$leg->movement_type] = $locations->get($leg->warehouse_id)?->name();
            }
        }

        $movementTypes = [
            StockMovement::TYPE_SALE,
            StockMovement::TYPE_SALE_RETURN,
            StockMovement::TYPE_PURCHASE,
            StockMovement::TYPE_PURCHASE_RETURN,
            StockMovement::TYPE_OPENING_BALANCE,
            StockMovement::TYPE_DAMAGE,
            StockMovement::TYPE_LOSS,
            StockMovement::TYPE_ADJUSTMENT_INCREASE,
            StockMovement::TYPE_ADJUSTMENT_DECREASE,
            StockMovement::TYPE_DAMAGE_OR_LOSS,
            StockMovement::TYPE_EXPIRY_DISPOSAL,
            StockMovement::TYPE_TRANSFER_OUT,
            StockMovement::TYPE_TRANSFER_IN,
        ];

        [$origins, $movementReasons] = $this->stockDocuments($movements->items(), (int) $company->id, $user);

        return view('livewire.pages.inventory.stock-movement-index', [
            'movements' => $movements,
            'dateErrors' => $dateErrors,
            'transferWarehouses' => $transferWarehouses,
            'origins' => $origins,
            'movementReasons' => $movementReasons,
            'products' => $products,
            'warehouses' => $warehouses,
            'movementTypes' => $movementTypes,
            'canViewCost' => $canViewCost,
            'company' => $company,
        ]);
    }
}
