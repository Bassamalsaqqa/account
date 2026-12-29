<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\DeleteSalesInvoiceDraftAction;
use App\Application\Commands\SalesInvoiceCommands;
use App\Exceptions\NoActiveCompanyException;
use App\Livewire\Concerns\HasTablePageSize;
use App\Livewire\Concerns\ReviewsTradeDrafts;
use App\Models\Customer;
use App\Models\CustomerPaymentAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Services\Sales\SalesInvoiceFinancialSummaryBatch;
use App\Support\InvoiceConfirmation;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class InvoiceIndex extends Component
{
    use HasTablePageSize;
    use ReviewsTradeDrafts;
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    #[Url(as: 'customer')]
    public ?int $customerFilter = null;

    #[Url(as: 'date')]
    public string $dateFilter = '';

    #[Locked]
    public ?int $payingInvoiceId = null;

    #[On('close-payment-modal')]
    #[On('payment-recorded')]
    public function closePaymentModal(): void
    {
        $this->payingInvoiceId = null;
    }

    public function openPaymentModal(int $invoiceId): void
    {
        abort_unless(auth()->user()?->can('money.receipt.create') && auth()->user()->can('money.receipt.allocate'), 403);
        SalesInvoice::where('company_id', app(CompanyContext::class)->companyId())
            ->where('status', SalesInvoice::STATUS_POSTED)->findOrFail($invoiceId);
        $this->payingInvoiceId = $invoiceId;
    }

    public function postInvoice(string $publicId, ?string $revision = null): void
    {
        $user = auth()->user();
        if (! $user || ! $user->hasPermissionTo('sales.invoice.post') || ! $user->hasPermissionTo('sales.invoice.edit_draft')) {
            abort(403, 'Unauthorized.');
        }

        $invoice = SalesInvoice::where('company_id', app(CompanyContext::class)->companyId())->where('public_id', $publicId)->first();
        if (! $invoice?->isDraft() || ! $this->reviewedDraftMatches($publicId, $revision)) {
            session()->flash('error', __('workflow.review_changed_draft'));

            return;
        }

        try {
            $commands = app(SalesInvoiceCommands::class);
            $preview = $commands->preview($invoice, $user, $revision);
            if (! empty($preview['blockers']) || ($preview['can_execute'] ?? true) === false) {
                session()->flash('error', __('commands.cannot_confirm_blockers'));

                return;
            }
            if (! InvoiceConfirmation::canConfirmDirectly($preview)) {
                $this->redirect(route('invoices.show', $invoice->public_id));

                return;
            }
            $commands->execute($invoice, $user, $preview['confirmation_token'] ?? '', (string) Str::uuid());
            session()->flash('success', __('sales.invoice_posted'));
        } catch (AuthorizationException|NoActiveCompanyException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            if ($exception instanceof HttpException && $exception->getStatusCode() === 403) {
                throw $exception;
            }
            if ($exception instanceof HttpException && $exception->getStatusCode() === 409) {
                session()->flash('error', __('workflow.review_changed_draft'));

                return;
            }
            report($exception);
            session()->flash('error', __('commands.generic_error'));
        }
    }

    public function deleteDraft(string $publicId, CompanyContext $context, DeleteSalesInvoiceDraftAction $action): void
    {
        $invoice = SalesInvoice::where('company_id', $context->companyId())->where('public_id', $publicId)->firstOrFail();
        try {
            $action->execute($invoice, auth()->user());
        } catch (\InvalidArgumentException $exception) {
            $this->addError('deleteDraft', $exception->getMessage());

            return;
        }
        $this->resetPage();
        session()->flash('success', __('sales.draft_deleted'));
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

    public function updatedDateFilter(): void
    {
        $this->resetPage();
    }

    public function render(CompanyContext $context): View
    {
        $company = $context->company();
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.invoice.view')) {
            abort(403, 'Unauthorized.');
        }

        $canCreate = $user->hasPermissionTo('sales.invoice.create');

        $query = SalesInvoice::where('company_id', $company->id)
            ->select(['id', 'company_id', 'public_id', 'customer_id', 'quotation_id', 'invoice_number',
                'issue_date', 'status', 'grand_total_currency', 'currency_code', 'currency_minor_units'])
            ->with(['customer' => fn ($q) => $q->where('company_id', $company->id)
                ->select(['id', 'public_id', 'name_ar', 'name_en'])]);

        $term = trim($this->search);
        if ($term !== '') {
            $query->where(fn ($q) => $q->where('invoice_number', 'like', "%{$term}%")
                ->orWhereHas('customer', fn ($customer) => $customer->where('company_id', $company->id)
                    ->where(fn ($names) => $names->where('name_ar', 'like', "%{$term}%")
                        ->orWhere('name_en', 'like', "%{$term}%")
                        ->orWhere('code', 'like', "%{$term}%"))));
        }

        if (in_array($this->statusFilter, ['outstanding', 'partial'], true)) {
            $this->onlyOutstanding($query, $this->statusFilter === 'partial');
        } elseif ($this->statusFilter !== 'all') {
            $query->where('status', $this->statusFilter);
        }

        if ($this->customerFilter !== null) {
            $query->where('customer_id', $this->customerFilter);
        }

        $invalidDate = false;
        if ($this->dateFilter !== '') {
            $invalidDate = validator(['date' => $this->dateFilter], ['date' => 'date_format:Y-m-d'])->fails();
            if ($invalidDate) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('issue_date', $this->dateFilter);
            }
        }

        $canPostDraft = $user->can('sales.invoice.edit_draft') && $user->can('sales.invoice.post');
        [$invoices, $requestedPage] = $this->reviewedTradeRegister(
            $query->orderByDesc('created_at')->orderByDesc('id'), $canPostDraft
        );
        $summaries = app(SalesInvoiceFinancialSummaryBatch::class)->summarize($invoices, (int) $company->id);
        $customers = Customer::where('company_id', $company->id)->orderBy('name_ar')->get(['id', 'name_ar', 'name_en']);

        return view('livewire.pages.sales.invoice-index', [
            'invoices' => $invoices,
            'invalidDate' => $invalidDate,
            'requestedPage' => $requestedPage,
            'customers' => $customers,
            'canCreate' => $canCreate,
            'canViewCustomer' => $user->can('customers.view'),
            'canCollect' => $user->can('money.receipt.create') && $user->can('money.receipt.allocate'),
            'canEditDraft' => $user->can('sales.invoice.edit_draft'),
            'canPostDraft' => $canPostDraft,
            'canPrint' => $user->can('sales.document.pdf'),
            'company' => $company,
            'summaries' => $summaries,
        ]);
    }

    /** @param Builder<SalesInvoice> $query */
    private function onlyOutstanding(Builder $query, bool $partial): void
    {
        // Apply the same exact relief as the batch projection before pagination.
        $paid = CustomerPaymentAllocation::query()->active()
            ->whereColumn('company_id', 'sales_invoices.company_id')
            ->whereColumn('sales_invoice_id', 'sales_invoices.id')
            ->selectRaw('COALESCE(SUM(allocated_amount), 0)')->toBase();
        $returned = SalesReturn::query()->where('status', SalesReturn::STATUS_POSTED)
            ->whereColumn('company_id', 'sales_invoices.company_id')
            ->whereColumn('sales_invoice_id', 'sales_invoices.id')
            ->selectRaw('COALESCE(SUM(grand_total_currency), 0)')->toBase();
        $query->where('status', SalesInvoice::STATUS_POSTED);
        if ($partial) {
            // Match InvoiceSettlementLabel. A return has its own visible status.
            $query->whereRaw("({$paid->toSql()}) > 0", $paid->getBindings())
                ->whereRaw("({$returned->toSql()}) = 0", $returned->getBindings())
                ->whereRaw("sales_invoices.grand_total_currency > ({$paid->toSql()})", $paid->getBindings());

            return;
        }

        $query->whereRaw("sales_invoices.grand_total_currency > ({$paid->toSql()}) + ({$returned->toSql()})",
            [...$paid->getBindings(), ...$returned->getBindings()]);
    }
}
