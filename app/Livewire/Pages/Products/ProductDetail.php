<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Products;

use App\Domain\Inventory\Services\StockQuantityBreakdown;
use App\Domain\Purchasing\Queries\ProductPurchaseHistoryQuery;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\InventoryLotBalance;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class ProductDetail extends Component
{
    use HasTablePageSize;
    use WithPagination;

    private const TABS = ['overview', 'warehouses', 'lots', 'movements', 'units', 'barcodes', 'images', 'purchase_history'];

    public Product $product;

    #[Url(as: 'tab', except: 'overview')]
    public mixed $activeTab = 'overview';

    public function mount(CompanyContext $context, string $publicId): void
    {
        $company = $context->company();

        $this->product = Product::where('company_id', $company->id)
            ->where('public_id', $publicId)
            ->with(['category', 'brand', 'baseUnit', 'images', 'barcodes', 'productUnits.unit'])
            ->firstOrFail();

        $this->authorize('view', $this->product);
    }

    public function setTab(string $tab): void
    {
        /** @var User $user */
        $user = auth()->user();
        $canViewPurchasingCost = $user->hasPermissionTo('purchasing.cost.view');

        if ($tab === 'purchase_history' && ! $canViewPurchasingCost) {
            $this->activeTab = 'overview';

            return;
        }

        if (in_array($tab, self::TABS, true)) {
            $this->resetPage('warehousePage');
            $this->resetPage('lotsPage');
            $this->resetPage('movementsPage');
            $this->resetPage('purchaseHistoryPage');
            $this->activeTab = $tab;
        }
    }

    public function render(CompanyContext $context): View
    {
        $company = $context->company();
        abort_unless((int) $this->product->company_id === (int) $company->id, 403);
        $this->authorize('view', $this->product);
        $this->product->load(['baseUnit', 'productUnits.unit']);

        /** @var User $user */
        $user = auth()->user();
        $canViewCost = $user->hasPermissionTo('inventory.cost.view');
        $canManageProduct = $user->hasPermissionTo('inventory.product.manage');
        $canViewPurchasingCost = $user->hasPermissionTo('purchasing.cost.view');
        $canViewPurchases = $user->hasPermissionTo('purchasing.purchase.view');
        $canViewVendors = $user->hasPermissionTo('vendors.view');

        if (! in_array($this->activeTab, self::TABS, true)
            || ($this->activeTab === 'lots' && ! $this->product->track_expiry)
            || ($this->activeTab === 'purchase_history' && ! $canViewPurchasingCost)) {
            $this->activeTab = 'overview';
        }

        // Balances by warehouse
        $warehouseBalances = InventoryBalance::where('company_id', $company->id)
            ->where('product_id', $this->product->id)
            ->with('warehouse')
            ->get();

        $stockTotal = BigDecimal::zero();
        $warehouseBreakdowns = [];
        foreach ($warehouseBalances as $balance) {
            $stockTotal = $stockTotal->plus((string) $balance->quantity_base);
            $warehouseBreakdowns[$balance->id] = app(StockQuantityBreakdown::class)->forProduct($this->product, (string) $balance->quantity_base);
        }
        $stockBreakdown = app(StockQuantityBreakdown::class)->forProduct($this->product, (string) $stockTotal);

        // Lots if expiry tracked (deferred query when tab is active)
        $lots = collect();
        if ($this->product->track_expiry) {
            if ($this->activeTab === 'lots') {
                $lots = InventoryLotBalance::where('company_id', $company->id)
                    ->where('product_id', $this->product->id)
                    ->with(['lot', 'warehouse'])
                    ->where('quantity_base', '>', 0)->orderBy('id')->paginate($this->tablePageSize(), ['*'], 'lotsPage');
            } else {
                $lotsCount = InventoryLotBalance::where('company_id', $company->id)
                    ->where('product_id', $this->product->id)
                    ->where('quantity_base', '>', 0)
                    ->count();
                $lots = new LengthAwarePaginator([], $lotsCount, $this->tablePageSize(), 1);
            }
        }

        // Never hydrate movement costs for a quantity-only reader.
        $movementFields = ['id', 'company_id', 'warehouse_id', 'movement_date', 'movement_type', 'source_type', 'source_id', 'quantity_delta_base', 'reason'];
        if ($canViewCost) {
            $movementFields[] = 'unit_cost_base';
            $movementFields[] = 'value_delta_base';
        }
        $movements = ($this->activeTab === 'movements')
            ? StockMovement::where('company_id', $company->id)
                ->where('product_id', $this->product->id)
                ->with('warehouse')
                ->orderByDesc('id')
                ->paginate($this->tablePageSize(), $movementFields, 'movementsPage')
            : new LengthAwarePaginator([], 0, $this->tablePageSize(), 1);

        // Cost state (strictly gated)
        $costState = null;
        if ($canViewCost) {
            $costState = InventoryCostState::where('company_id', $company->id)
                ->where('product_id', $this->product->id)
                ->first();
        }

        $purchaseHistory = collect();
        if ($canViewPurchasingCost && $this->activeTab === 'purchase_history') {
            $purchaseHistory = app(ProductPurchaseHistoryQuery::class)->paginate($this->product, $company->id, $this->tablePageSize());
        }

        return view('livewire.pages.products.product-detail', [
            'canReceiveStock' => $this->product->active && $this->product->track_stock && $user->hasPermissionTo('purchasing.purchase.create') && $canViewPurchasingCost,
            'product' => $this->product,
            'warehouseBalances' => $this->paginateTableRows($warehouseBalances, 'warehousePage'),
            'stockTotal' => (string) $stockTotal->toScale(6),
            'stockBreakdown' => $stockBreakdown,
            'warehouseBreakdowns' => $warehouseBreakdowns,
            'lots' => $lots,
            'movements' => $movements,
            'movementSources' => $this->movementSources($company->id, $user, $movements->items()),
            'costState' => $costState,
            'canViewCost' => $canViewCost,
            'canManageProduct' => $canManageProduct,
            'canViewPurchasingCost' => $canViewPurchasingCost,
            'canViewPurchases' => $canViewPurchases,
            'canViewVendors' => $canViewVendors,
            'purchaseHistory' => $purchaseHistory,
            'company' => $company,
        ]);
    }

    /**
     * Resolve only the current page's document identities. A void changes the
     * direction of a movement, but its source is still the original document.
     *
     * @param  array<int, StockMovement>  $movements
     * @return array<int, string>
     */
    private function movementSources(int $companyId, User $user, array $movements): array
    {
        $sources = [];
        foreach ($movements as $movement) {
            $type = match ($movement->source_type) {
                'sales_invoice_void' => 'sales_invoice',
                'sales_return_void' => 'sales_return',
                'purchase_void' => 'purchase',
                'purchase_return_void' => 'purchase_return',
                default => $movement->source_type,
            };
            $sources[$type][$movement->id] = (int) $movement->source_id;
        }

        $links = [];
        foreach ([
            'sales_invoice' => ['sales_invoices', 'sales.invoice.view', 'invoices.show'],
            'sales_return' => ['sales_returns', 'sales.return.view', 'returns.show'],
            'purchase' => ['purchases', 'purchasing.purchase.view', 'purchases.show'],
            'purchase_return' => ['purchase_returns', 'purchasing.purchase.view', 'purchase-returns.show'],
            'goods_receipt' => ['goods_receipt_notes', 'purchasing.purchase.view', 'purchases.show'],
        ] as $type => [$table, $permission, $route]) {
            $ids = $sources[$type] ?? [];
            if ($ids === [] || ! $user->hasPermissionTo($permission)) {
                continue;
            }

            $query = DB::table($table)->where($table.'.company_id', $companyId)
                ->whereIn($table.'.id', array_unique(array_values($ids)));
            $target = $table;
            if ($type === 'goods_receipt') {
                $query->join('purchases', 'purchases.id', '=', 'goods_receipt_notes.purchase_id')
                    ->where('purchases.company_id', $companyId);
                $target = 'purchases';
            }
            $found = $query->pluck($target.'.public_id', $table.'.id');
            foreach ($ids as $movementId => $id) {
                if (isset($found[$id])) {
                    $links[$movementId] = route($route, ['publicId' => $found[$id]]);
                }
            }
        }

        return $links;
    }
}
