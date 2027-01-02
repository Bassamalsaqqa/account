<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Inventory;

use App\Actions\Company\UpdateExpiryWarningDaysAction;
use App\Actions\Inventory\DisposeExpiredStockAction;
use App\Application\Inventory\AvailableLotQuery;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Livewire\Concerns\HasTablePageSize;
use App\Livewire\Pages\Inventory\Concerns\AuthorizesInventoryPages;
use App\Models\Company;
use App\Models\InventoryCostState;
use App\Models\InventoryLotBalance;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Search\SearchableSelectorService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

#[Layout('layouts.app')]
class ExpiryCenter extends Component
{
    use AuthorizesInventoryPages;
    use HasTablePageSize;
    use WithPagination;

    public string $warningDays = '30';

    #[Url]
    public string $search = '';

    #[Url(as: 'filter')]
    public string $timeframeFilter = 'all';

    #[Url(as: 'from')]
    public string $customFromDate = '';

    #[Url(as: 'to')]
    public string $customToDate = '';

    #[Url(as: 'product')]
    public string $productFilter = '';

    #[Url(as: 'warehouse')]
    public string $warehouseFilter = '';

    // Quick Disposal Modal State
    public bool $showDisposalModal = false;

    public ?int $disposingLotBalanceId = null;

    public ?InventoryLotBalance $disposingLotBalance = null;

    public string $disposalQuantity = '';

    public string $disposalReason = '';

    public string $disposalDate = '';

    public string $formIdempotencyKey = '';

    public ?string $successMessage = null;

    public ?string $errorMessage = null;

    public function mount(CompanyContext $context): void
    {
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizeExpiryReadOnly();
        $this->warningDays = (string) ($company->inventorySettings->default_expiry_warning_days ?? 30);

        $this->disposalDate = now($context->company()->timezone)->toDateString();
        $this->formIdempotencyKey = (string) Str::ulid();
    }

    private function authorizeExpiry(): Company
    {
        abort_unless(auth()->check(), 403);
        /** @var User $user */
        $user = auth()->user();
        setPermissionsTeamId($this->pageCompanyId);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        try {
            $permission = $user->hasPermissionTo('inventory.stock.view') ? 'inventory.stock.view' : 'inventory.product.manage';
        } catch (PermissionDoesNotExist) {
            abort(403);
        }

        return $this->authorizeInventory($permission);
    }

    private function authorizeExpiryReadOnly(): Company
    {
        abort_unless(auth()->check(), 403);
        /** @var User $user */
        $user = auth()->user();
        setPermissionsTeamId($this->pageCompanyId);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        try {
            $permission = $user->hasPermissionTo('inventory.stock.view') ? 'inventory.stock.view' : 'inventory.product.manage';
        } catch (PermissionDoesNotExist) {
            abort(403);
        }

        return $this->authorizeInventoryReadOnly($permission);
    }

    public function boot(): void
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizeExpiryReadOnly();
        }
    }

    public function saveWarningDays(UpdateExpiryWarningDaysAction $action): void
    {
        $company = $this->authorizeExpiry();
        $this->successMessage = null;
        $this->errorMessage = null;
        $this->validate(['warningDays' => ['required', 'integer', 'min:1', 'max:365']], [], StockFormFeedback::fields());
        $action->execute($company, (int) $this->warningDays, auth()->user());
        $this->successMessage = __('inventory.warning_saved');
    }

    public function openDisposalModal(int $lotBalanceId, CompanyContext $context): void
    {
        $company = $this->authorizeInventory('inventory.stock.adjust');
        /** @var InventoryLotBalance $lb */
        $lb = InventoryLotBalance::where('company_id', $company->id)
            ->where('id', $lotBalanceId)
            ->with(['lot', 'product', 'warehouse'])
            ->firstOrFail();

        $this->resetValidation();
        $this->successMessage = null;
        $this->errorMessage = null;
        $this->disposingLotBalanceId = $lb->id;
        $this->disposingLotBalance = $lb;
        $this->disposalQuantity = SalesMoneyFormatter::displayQuantity((string) $lb->quantity_base);
        $this->disposalReason = __('inventory.default_disposal_reason');
        $this->disposalDate = now($company->timezone)->toDateString();
        $this->formIdempotencyKey = (string) Str::ulid();
        $this->showDisposalModal = true;
    }

    public function confirmDisposal(CompanyContext $context, DisposeExpiredStockAction $action): void
    {
        $company = $this->authorizeInventory('inventory.stock.adjust');
        /** @var User $user */
        $user = auth()->user();

        $this->successMessage = null;
        $this->errorMessage = null;
        $validated = $this->validate([
            'disposalQuantity' => ['required', 'regex:/\A\d+(\.\d+)?\z/', 'gt:0'],
            'disposalReason' => ['required', 'string', 'max:500'],
            'disposalDate' => ['required', 'date'],
        ], StockFormFeedback::messages(), StockFormFeedback::fields());

        if (! $this->disposingLotBalance) {
            return;
        }

        if (empty($this->formIdempotencyKey)) {
            $this->formIdempotencyKey = (string) Str::ulid();
        }

        $idempotencyKey = 'disp-'.$this->formIdempotencyKey;

        try {
            $action->execute(
                company: $company,
                product: $this->disposingLotBalance->product,
                warehouse: $this->disposingLotBalance->warehouse,
                lotId: $this->disposingLotBalance->lot_id,
                quantity: Quantity::of($validated['disposalQuantity']),
                reason: $validated['disposalReason'],
                user: $user,
                idempotencyKey: $idempotencyKey,
                movementDate: $validated['disposalDate'],
            );

            $this->showDisposalModal = false;
            $this->reset(['disposingLotBalanceId', 'disposingLotBalance', 'disposalQuantity', 'disposalReason']);
            $this->formIdempotencyKey = (string) Str::ulid();
            $this->successMessage = __('stock_workflow.disposed');
            $this->errorMessage = null;
        } catch (\Throwable $e) {
            [$field, $this->errorMessage] = StockFormFeedback::failure($e);
            if ($field === 'quantity') {
                $this->addError('disposalQuantity', $this->errorMessage);
            }
        }
    }

    public function updatedShowDisposalModal(): void
    {
        if (! $this->showDisposalModal) {
            $this->errorMessage = null;
            $this->resetValidation(['disposalQuantity', 'disposalReason', 'disposalDate']);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'timeframeFilter', 'customFromDate', 'customToDate', 'productFilter', 'warehouseFilter'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'timeframeFilter', 'customFromDate', 'customToDate', 'productFilter', 'warehouseFilter']);
        $this->resetPage();
    }

    public function render(CompanyContext $context): View
    {
        $company = $this->authorizeExpiryReadOnly();

        /** @var User $user */
        $user = auth()->user();
        $canViewCost = $user->hasPermissionTo('inventory.cost.view');
        $canAdjust = $user->hasPermissionTo('inventory.stock.adjust');
        $canManageWarning = $user->can('update', $company);
        $savedWarningDays = $company->inventorySettings()->value('default_expiry_warning_days') ?? 30;

        $query = InventoryLotBalance::where('inventory_lot_balances.company_id', $company->id)
            ->where('inventory_lot_balances.quantity_base', '>', 0)
            ->join('inventory_lots', 'inventory_lot_balances.lot_id', '=', 'inventory_lots.id')
            ->where('inventory_lots.company_id', $company->id)
            ->whereColumn('inventory_lots.product_id', 'inventory_lot_balances.product_id')
            ->select('inventory_lot_balances.*')
            ->with(['lot', 'product.baseUnit', 'warehouse']);

        if (trim($this->search) !== '') {
            $term = '%'.SearchableSelectorService::escapeLike(trim($this->search)).'%';
            $query->where(fn ($lots) => $lots->where('inventory_lots.lot_number', 'like', $term)
                ->orWhereHas('product', fn ($products) => $products->where(fn ($product) => $product
                    ->where('name_ar', 'like', $term)->orWhere('name_en', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhereHas('barcodes', fn ($codes) => $codes->where('barcode', 'like', $term)))));
        }

        if ($this->productFilter !== '') {
            $query->where('inventory_lot_balances.product_id', $this->productFilter);
        }

        if ($this->warehouseFilter !== '') {
            $query->where('inventory_lot_balances.warehouse_id', $this->warehouseFilter);
        }

        $today = now($company->timezone)->toDateString();
        // Lot expiry is a date-only value: compare calendar days in one timezone.
        $expiryReferenceDate = Carbon::parse($today)->startOfDay();

        if ($this->timeframeFilter === 'unknown') {
            $query->whereNull('inventory_lots.expiry_date');
        } elseif ($this->timeframeFilter === 'warning') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '>=', $today)
                ->where('inventory_lots.expiry_date', '<=', $expiryReferenceDate->copy()->addDays($savedWarningDays)->toDateString());
        } elseif ($this->timeframeFilter === 'expired') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '<', $today);
        } elseif ($this->timeframeFilter === '7') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '>=', $today)
                ->where('inventory_lots.expiry_date', '<=', $expiryReferenceDate->copy()->addDays(7)->toDateString());
        } elseif ($this->timeframeFilter === '30') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '>=', $today)
                ->where('inventory_lots.expiry_date', '<=', $expiryReferenceDate->copy()->addDays(30)->toDateString());
        } elseif ($this->timeframeFilter === '60') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '>=', $today)
                ->where('inventory_lots.expiry_date', '<=', $expiryReferenceDate->copy()->addDays(60)->toDateString());
        } elseif ($this->timeframeFilter === '90') {
            $query->whereNotNull('inventory_lots.expiry_date')
                ->where('inventory_lots.expiry_date', '>=', $today)
                ->where('inventory_lots.expiry_date', '<=', $expiryReferenceDate->copy()->addDays(90)->toDateString());
        } elseif ($this->timeframeFilter === 'custom') {
            if ($this->customFromDate !== '') {
                $query->where('inventory_lots.expiry_date', '>=', $this->customFromDate);
            }
            if ($this->customToDate !== '') {
                $query->where('inventory_lots.expiry_date', '<=', $this->customToDate);
            }
        }

        $lotBalances = AvailableLotQuery::inExpiryOrder($query)->paginate($this->tablePageSize());

        // Exact decimal valuation computation in PHP service layer (strictly gated, no Blade float math)
        $lotValuations = [];
        if ($canViewCost) {
            $costStates = InventoryCostState::where('company_id', $company->id)
                ->whereIn('product_id', $lotBalances->pluck('product_id'))
                ->get(['product_id', 'average_cost_base'])->keyBy('product_id');
            foreach ($lotBalances as $lb) {
                $costState = $costStates->get($lb->product_id);
                if ($costState !== null) {
                    $qty = BigDecimal::of((string) $lb->quantity_base);
                    $avgCost = BigDecimal::of((string) $costState->average_cost_base);
                    $lotValuations[$lb->id] = SalesMoneyFormatter::displayMoney($qty->multipliedBy($avgCost), $company->base_currency_code);
                } else {
                    $lotValuations[$lb->id] = SalesMoneyFormatter::displayMoney('0', $company->base_currency_code);
                }
            }
        }

        $products = Product::where('company_id', $company->id)->where('track_expiry', true)->orderBy('name_ar')->get(['id', 'name_ar', 'name_en', 'sku']);
        $warehouses = Warehouse::where('company_id', $company->id)->orderBy('name_ar')->get();

        return view('livewire.pages.inventory.expiry-center', [
            'lotBalances' => $lotBalances,
            'products' => $products,
            'warehouses' => $warehouses,
            'lotValuations' => $lotValuations,
            'canViewCost' => $canViewCost,
            'canAdjust' => $canAdjust,
            'canManageWarning' => $canManageWarning,
            'savedWarningDays' => $savedWarningDays,
            'company' => $company,
            'expiryReferenceDate' => $expiryReferenceDate,
        ]);
    }
}
