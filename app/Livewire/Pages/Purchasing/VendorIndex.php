<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Domain\Purchasing\Queries\VendorBalanceQuery;
use App\Livewire\Concerns\HasTablePageSize;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Vendor;
use App\Services\Search\ArabicSearchNormalizer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class VendorIndex extends Component
{
    use AuthorizesPurchasingPages;
    use HasTablePageSize;
    use WithPagination;

    public function mount(CompanyContext $context): void
    {
        $this->pageCompanyId = $context->companyId();
        $this->authorizePurchasingReadOnly('vendors.view');
    }

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $company = $this->authorizePurchasingReadOnly('vendors.view');
        $user = auth()->user();

        $canManage = $user->hasPermissionTo('vendors.manage');
        $canCreatePurchase = $user->hasPermissionTo('purchasing.purchase.create') && $user->hasPermissionTo('purchasing.cost.view');
        $withCost = $this->canReadVendorFinancials();
        $canCreatePayment = $withCost && $user->hasPermissionTo('money.vendor_payment.create');

        $query = Vendor::where('company_id', $company->id);

        if (trim($this->search) !== '') {
            ArabicSearchNormalizer::applySearchTerms($query, trim($this->search),
                ['name_ar', 'name_en', 'business_name_ar', 'business_name_en', 'code', 'phone', 'whatsapp', 'email'],
                ['name_ar', 'business_name_ar']);
        }

        if ($this->statusFilter === 'active') {
            $query->where('status', 'active');
        } elseif ($this->statusFilter === 'inactive') {
            $query->where('status', 'inactive');
        }

        $vendors = $query->orderBy(app()->getLocale() === 'en' ? 'name_en' : 'name_ar')
            ->orderBy('id')->paginate($this->tablePageSize());
        $currencyBalances = $withCost ? app(VendorBalanceQuery::class)->execute($vendors->pluck('id')->all()) : [];

        return view('livewire.pages.purchasing.vendor-index', [
            'vendors' => $vendors,
            'withCost' => $withCost,
            'currencyBalances' => $currencyBalances,
            'canManage' => $canManage,
            'canCreatePurchase' => $canCreatePurchase,
            'canCreatePayment' => $canCreatePayment,
            'company' => $company,
        ]);
    }
}
