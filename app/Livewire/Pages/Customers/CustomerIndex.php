<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Customers;

use App\Domain\Sales\Queries\CustomerBalanceQuery;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\Customer;
use App\Services\Sales\SalesActorGuard;
use App\Services\Search\ArabicSearchNormalizer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class CustomerIndex extends Component
{
    use HasTablePageSize;
    use WithPagination;

    #[Locked]
    public int $pageCompanyId;

    public function mount(CompanyContext $context): void
    {
        $this->pageCompanyId = (int) $context->companyId();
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
        $user = auth()->user() ?? abort(403);
        $company = app(SalesActorGuard::class)->authorizeReadOnly($this->pageCompanyId, $user, 'customers.view');

        $canManage = $user->hasPermissionTo('customers.manage');
        $canCreateInvoice = $user->hasPermissionTo('sales.invoice.create');
        $canRecordPayment = $user->hasPermissionTo('money.receipt.create');

        $query = Customer::where('company_id', $company->id);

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

        $customers = $query->orderBy(app()->getLocale() === 'en' ? 'name_en' : 'name_ar')
            ->orderBy('id')->paginate($this->tablePageSize());

        $currencyBalances = app(CustomerBalanceQuery::class)->execute($customers->pluck('id')->all());
        foreach ($customers as $customer) {
            $currency = $customer->default_currency_code ?? $company->base_currency_code;
            $currencyBalances[$customer->id] ??= [$currency => ['outstanding' => '0.000000', 'invoiced' => '0.000000']];
        }

        return view('livewire.pages.customers.customer-index', [
            'customers' => $customers,
            'currencyBalances' => $currencyBalances,
            'canManage' => $canManage,
            'canCreateInvoice' => $canCreateInvoice,
            'canRecordPayment' => $canRecordPayment,
            'company' => $company,
        ]);
    }
}
