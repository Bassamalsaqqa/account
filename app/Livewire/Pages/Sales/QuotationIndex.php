<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Livewire\Concerns\HasTablePageSize;
use App\Models\Customer;
use App\Models\Quotation;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class QuotationIndex extends Component
{
    use HasTablePageSize;
    use WithPagination;

    #[Locked]
    public int $pageCompanyId;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    #[Url(as: 'customer')]
    public ?int $customerFilter = null;

    public function mount(CompanyContext $context): void
    {
        $this->pageCompanyId = (int) $context->company()->id;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedCustomerFilter(): void
    {
        $this->resetPage();
    }

    public function render(SalesActorGuard $guard): View
    {
        $user = auth()->user();
        $company = $guard->authorizeReadOnly($this->pageCompanyId, $user, 'sales.quote.view');
        $canViewCustomer = $user->hasPermissionTo('customers.view');

        $query = Quotation::with('customer:id,public_id,name_ar,name_en')
            ->where('company_id', $company->id);

        if (trim($this->search) !== '') {
            $term = trim($this->search);
            $query->where(function (Builder $q) use ($term) {
                $q->where('quotation_number', 'like', "%{$term}%")
                    ->orWhereHas('customer', function (Builder $cQ) use ($term) {
                        $cQ->where('name_ar', 'like', "%{$term}%")
                            ->orWhere('name_en', 'like', "%{$term}%")
                            ->orWhere('code', 'like', "%{$term}%");
                    });
            });
        }

        if ($this->statusFilter !== 'all') {
            $query->where('status', $this->statusFilter);
        }

        if ($this->customerFilter !== null) {
            $query->where('customer_id', $this->customerFilter);
        }

        $quotations = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($this->tablePageSize());
        $customers = Customer::where('company_id', $company->id)
            ->when(! $canViewCustomer, fn (Builder $query) => $query->whereHas('quotations'))
            ->orderBy(app()->isLocale('ar') ? 'name_ar' : 'name_en')
            ->get(['id', 'name_ar', 'name_en']);

        return view('livewire.pages.sales.quotation-index', [
            'quotations' => $quotations,
            'customers' => $customers,
            'canCreate' => $user->hasPermissionTo('sales.quote.create'),
            'canEdit' => $user->hasPermissionTo('sales.quote.edit'),
            'canPrint' => $user->hasPermissionTo('sales.document.pdf'),
            'canViewCustomer' => $canViewCustomer,
        ]);
    }
}
