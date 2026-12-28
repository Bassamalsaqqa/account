<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Customers;

use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Sales\Queries\CustomerBalanceQuery;
use App\Domain\Sales\Queries\CustomerCreditLimitQuery;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Services\Sales\SalesInvoiceFinancialSummaryBatch;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class CustomerDetail extends Component
{
    use HasTablePageSize;
    use WithPagination;

    public Customer $customer;

    #[Locked]
    public int $pageCompanyId;

    #[Locked]
    public string $customerPublicId;

    #[Url(as: 'tab')]
    public string $activeTab = 'overview';

    // Statement filters
    public ?string $statementFrom = null;

    public ?string $statementTo = null;

    public function updatedActiveTab(): void
    {
        $this->resetPage();
    }

    public function mount(string $publicId, CompanyContext $context): void
    {
        $company = $context->company();
        app(ReportingGuard::class)->authorize($company, auth()->user(), 'customers.view');
        $this->pageCompanyId = (int) $company->id;
        $this->customerPublicId = $publicId;

        $this->customer = Customer::where('company_id', $company->id)
            ->where('public_id', $publicId)
            ->firstOrFail();

        $this->statementFrom = Carbon::now($company->timezone)->startOfYear()->toDateString();
        $this->statementTo = Carbon::now($company->timezone)->toDateString();
    }

    public function render(CompanyContext $context, CustomerStatementQuery $statementQuery): View
    {
        abort_unless($context->hasCompany() && (int) $context->companyId() === $this->pageCompanyId, 403);
        $company = $context->company();
        $permissions = app(ReportingGuard::class)->readPermissions($company, auth()->user(), 'customers.view');
        $this->customer = Customer::where('company_id', $this->pageCompanyId)
            ->where('public_id', $this->customerPublicId)->firstOrFail();

        $canManage = in_array('customers.manage', $permissions, true);
        $canInvoice = in_array('sales.invoice.create', $permissions, true);
        $canQuote = in_array('sales.quote.create', $permissions, true);
        $canPayment = in_array('money.receipt.create', $permissions, true);
        $canStatement = in_array('sales.statement.view', $permissions, true);

        // Use the same fresh grants for tab labels, direct URLs and subsequent requests.
        $tabs = array_filter([
            'overview' => __('sales.tab_overview'),
            'invoices' => in_array('sales.invoice.view', $permissions, true) ? __('sales.tab_invoices') : null,
            'quotations' => in_array('sales.quote.view', $permissions, true) ? __('sales.tab_quotations') : null,
            'payments' => in_array('money.receipt.view', $permissions, true) ? __('sales.tab_payments') : null,
            'returns' => in_array('sales.return.view', $permissions, true) ? __('sales.tab_returns') : null,
            'statement' => $canStatement ? __('sales.tab_statement') : null,
            'notes' => __('sales.tab_notes'),
        ]);
        if (! isset($tabs[$this->activeTab])) {
            $this->activeTab = 'overview';
        }

        $defaultCurr = $this->customer->default_currency_code ?? $company->base_currency_code;
        $currencyBalances = app(CustomerBalanceQuery::class)->execute([$this->customer->id])[$this->customer->id] ?? [];
        $currencyBalances[$defaultCurr] ??= ['invoiced' => '0.000000', 'outstanding' => '0.000000'];
        foreach ($currencyBalances as &$balance) {
            $balance['invoiced'] = BigDecimal::of($balance['invoiced']);
            $balance['outstanding'] = BigDecimal::of($balance['outstanding']);
        }
        unset($balance);

        $defaultOutstanding = $currencyBalances[$defaultCurr]['outstanding'];
        $defaultInvoiced = $currencyBalances[$defaultCurr]['invoiced'];

        $isOverCreditLimit = app(CustomerCreditLimitQuery::class)->exceeds($this->customer, BigDecimal::zero());

        $formattedBalances = [];
        foreach ($currencyBalances as $curr => $b) {
            $formattedBalances[$curr] = [
                'invoiced' => (string) $b['invoiced'],
                'outstanding' => (string) $b['outstanding'],
            ];
        }

        // Tab data
        $tabInvoices = [];
        $tabInvoiceSummaries = [];
        $tabQuotations = [];
        $tabPayments = [];
        $tabReturns = [];
        $statementData = null;

        if ($this->activeTab === 'invoices') {
            $tabInvoices = SalesInvoice::where('company_id', $company->id)
                ->where('customer_id', $this->customer->id)
                ->orderByDesc('issue_date')
                ->orderByDesc('id')
                ->paginate($this->tablePageSize());
            $tabInvoiceSummaries = app(SalesInvoiceFinancialSummaryBatch::class)
                ->summarize($tabInvoices->getCollection(), (int) $company->id);
        } elseif ($this->activeTab === 'quotations') {
            $tabQuotations = Quotation::where('company_id', $company->id)
                ->where('customer_id', $this->customer->id)
                ->orderByDesc('issue_date')
                ->orderByDesc('id')
                ->paginate($this->tablePageSize());
        } elseif ($this->activeTab === 'payments') {
            $tabPayments = CustomerPayment::with('moneyAccount')
                ->where('company_id', $company->id)
                ->where('customer_id', $this->customer->id)
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->paginate($this->tablePageSize());
        } elseif ($this->activeTab === 'returns') {
            $tabReturns = SalesReturn::with([
                'salesInvoice' => fn ($q) => $q->where('company_id', $company->id),
            ])
                ->where('company_id', $company->id)
                ->where('customer_id', $this->customer->id)
                ->orderByDesc('issue_date')
                ->orderByDesc('id')
                ->paginate($this->tablePageSize());
        } elseif ($this->activeTab === 'statement' && $canStatement) {
            $this->resetErrorBag('statementDates');
            $range = validator(['from' => $this->statementFrom, 'to' => $this->statementTo], [
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => array_filter(['nullable', 'date_format:Y-m-d', filled($this->statementFrom) ? 'after_or_equal:from' : null]),
            ]);
            if ($range->fails()) {
                $this->addError('statementDates', __('sales.statement_dates_invalid'));
            } else {
                $statementData = $statementQuery->execute($this->customer, $this->statementFrom ?: null, $this->statementTo ?: null);
            }
        }

        return view('livewire.pages.customers.customer-detail', [
            'defaultCurr' => $defaultCurr,
            'baseCurrency' => $company->base_currency_code,
            'canManage' => $canManage,
            'canOpenBalance' => $this->customer->active && $canManage && in_array('settings.accounting.manage', $permissions, true),
            'canInvoice' => $canInvoice,
            'canQuote' => $canQuote,
            'canPayment' => $canPayment,
            'canStatement' => $canStatement,
            'totalInvoiced' => (string) $defaultInvoiced,
            'totalOutstanding' => (string) $defaultOutstanding,
            'currencyBalances' => $formattedBalances,
            'isOverCreditLimit' => $isOverCreditLimit,
            'tabs' => $tabs,
            'tabInvoices' => $tabInvoices,
            'tabInvoiceSummaries' => $tabInvoiceSummaries,
            'tabQuotations' => $tabQuotations,
            'tabPayments' => $tabPayments,
            'tabReturns' => $tabReturns,
            'statementData' => $statementData,
        ]);
    }
}
