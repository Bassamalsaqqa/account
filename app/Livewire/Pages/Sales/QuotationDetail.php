<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\ConvertQuotationToInvoiceAction;
use App\Models\Quotation;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class QuotationDetail extends Component
{
    public Quotation $quotation;

    public function mount(string $publicId, CompanyContext $context, SalesActorGuard $guard): void
    {
        $company = $guard->authorizeReadOnly((int) $context->company()->id, auth()->user(), 'sales.quote.view');
        $this->quotation = Quotation::with(['lines', 'customer'])
            ->where('company_id', $company->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }

    public function hydrate(SalesActorGuard $guard): void
    {
        $guard->authorizeReadOnly((int) $this->quotation->company_id, auth()->user(), 'sales.quote.view');
    }

    public function markAsSent(): void
    {
        $user = auth()->user();
        if (! $user->hasPermissionTo('sales.quote.send')) {
            abort(403, 'Unauthorized.');
        }

        if ($this->quotation->status === Quotation::STATUS_DRAFT) {
            $this->quotation->transition(Quotation::STATUS_SENT, $user);
            session()->flash('success', __('sales.updated_successfully'));
        }
    }

    public function returnToDraft(): void
    {
        $this->quotation->transition(Quotation::STATUS_DRAFT, auth()->user());
        session()->flash('success', __('sales.updated_successfully'));
    }

    public function markAsAccepted(): void
    {
        $user = auth()->user();
        if (! $user->hasPermissionTo('sales.quote.edit')) {
            abort(403, 'Unauthorized.');
        }

        if ($this->quotation->isSent()) {
            $this->quotation->transition(Quotation::STATUS_ACCEPTED, $user);
            session()->flash('success', __('sales.updated_successfully'));
        }
    }

    public function markAsRejected(): void
    {
        $user = auth()->user();
        if (! $user->hasPermissionTo('sales.quote.edit')) {
            abort(403, 'Unauthorized.');
        }

        if ($this->quotation->isSent()) {
            $this->quotation->transition(Quotation::STATUS_REJECTED, $user);
            session()->flash('success', __('sales.updated_successfully'));
        }
    }

    public function convertToInvoice(ConvertQuotationToInvoiceAction $convertAction): mixed
    {
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.quote.convert')) {
            abort(403, 'Unauthorized.');
        }

        $invoice = $convertAction->execute($this->quotation, $user);
        session()->flash('success', __('sales.status_converted'));

        if ($invoice->isDraft() && $user->hasPermissionTo('sales.invoice.edit_draft')) {
            return redirect()->route('invoices.edit', $invoice->public_id);
        }

        if ($user->hasPermissionTo('sales.invoice.view')) {
            return redirect()->route('invoices.show', $invoice->public_id);
        }

        return redirect()->route('quotations.show', $this->quotation->public_id);
    }

    public function render(CompanyContext $context): View
    {
        $user = auth()->user();
        $canEdit = $user->hasPermissionTo('sales.quote.edit');
        $canViewInvoice = $user->hasPermissionTo('sales.invoice.view');

        return view('livewire.pages.sales.quotation-detail', [
            'company' => $context->company(),
            'canEdit' => $canEdit && $this->quotation->isDraft(),
            'canReturnToDraft' => $canEdit && $this->quotation->isSent(),
            'canSend' => $user->hasPermissionTo('sales.quote.send') && $this->quotation->isDraft(),
            'canConvert' => $user->hasPermissionTo('sales.quote.convert') && $this->quotation->isAccepted(),
            'canShare' => $user->hasPermissionTo('sales.document.share') && ! $this->quotation->isDraft(),
            'canViewCustomer' => $user->hasPermissionTo('customers.view'),
            'invoice' => $this->quotation->isConverted() && $canViewInvoice ? $this->quotation->convertedInvoice : null,
            'canEditInvoiceDraft' => $user->hasPermissionTo('sales.invoice.edit_draft'),
        ]);
    }
}
