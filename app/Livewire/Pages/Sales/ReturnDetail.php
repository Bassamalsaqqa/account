<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\PostSalesReturnAction;
use App\Actions\Sales\VoidSalesReturnAction;
use App\Domain\Inventory\Exceptions\InsufficientStockException;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Livewire\Concerns\CorrectsTradeDocument;
use App\Models\PublicShare;
use App\Models\SalesReturn;
use App\Services\Sales\PublicShareService;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class ReturnDetail extends Component
{
    use CorrectsTradeDocument {
        previewCorrection as private previewTradeCorrection;
    }

    public function previewCorrection(): void
    {
        $this->resetValidation();
        $this->correctionPreview = null;
        $this->correctionReason = trim($this->correctionReason);
        if (mb_strlen($this->correctionReason) < 3 || mb_strlen($this->correctionReason) > 500
            || ! preg_match('/[\p{L}\p{N}]/u', $this->correctionReason)) {
            $this->addError('reason', __('return_workflow.specific_reason'));

            return;
        }

        $this->previewTradeCorrection();
    }

    public SalesReturn $return;

    public function boot(): void
    {
        if (isset($this->return)) {
            app(SalesActorGuard::class)->authorizeReadOnly((int) $this->return->company_id, auth()->user(), 'sales.return.view');
        }
    }

    protected function correctionPublicId(): string
    {
        return $this->return->public_id;
    }

    protected function correctionFamily(): string
    {
        return 'sales_return';
    }

    public ?string $shareUrl = null;

    public bool $showShareModal = false;

    public int $shareExpiryDays = 30;

    public ?string $sharePassword = null;

    public bool $showVoidModal = false;

    public string $voidReason = '';

    public function mount(string $publicId, CompanyContext $context): void
    {
        $company = $context->company();
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.return.view')) {
            abort(403, 'Unauthorized.');
        }

        $this->return = SalesReturn::with(['lines', 'customer', 'salesInvoice'])
            ->where('company_id', $company->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
        if (in_array(request()->query('correction'), ['edit', 'delete'], true)) {
            $this->openCorrection(request()->query('correction'));
        }
    }

    public function postReturn(PostSalesReturnAction $postAction): void
    {
        $user = auth()->user();
        if (! $user->hasPermissionTo('sales.return.post')) {
            abort(403, 'Unauthorized.');
        }

        $this->resetErrorBag('post');
        try {
            $this->return = $postAction->execute($this->return, $user);
            session()->flash('success', __('return_workflow.confirmed'));
        } catch (\InvalidArgumentException|\DomainException|ModelNotFoundException|InvalidInventoryMovementException|InvalidQuantityException|InvalidUnitConversionException $e) {
            $this->addError('post', __('return_workflow.confirm_failed'));
        }
    }

    public function voidReturn(VoidSalesReturnAction $voidAction): void
    {
        $user = auth()->user();
        if (! $user->hasPermissionTo('sales.return.void')) {
            abort(403, 'Unauthorized.');
        }

        $this->voidReason = trim($this->voidReason);
        $this->validate([
            'voidReason' => ['required', 'string', 'min:3', 'max:255', 'regex:/[\p{L}\p{N}]/u'],
        ], [], ['voidReason' => __('sales.void_reason')]);

        try {
            $this->return = $voidAction->execute($this->return, $user, $this->voidReason);
        } catch (\InvalidArgumentException|\DomainException|InvalidInventoryMovementException|InsufficientStockException $e) {
            $this->addError('voidReason', __('return_workflow.void_failed'));

            return;
        }
        $this->showVoidModal = false;
        session()->flash('success', __('sales.voided_successfully'));
    }

    public function createShareLink(PublicShareService $shareService, CompanyContext $context): void
    {
        $company = $context->company();
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.document.share')) {
            abort(403, 'Unauthorized.');
        }

        $this->validate(['shareExpiryDays' => ['integer', 'min:0', 'max:3650'], 'sharePassword' => ['nullable', 'string', 'max:255']]);
        $result = $shareService->createShare(
            company: $company,
            user: $user,
            subjectType: PublicShare::SUBJECT_SALES_RETURN,
            subjectId: $this->return->id,
            expiresAt: $this->shareExpiryDays > 0 ? Carbon::now()->addDays($this->shareExpiryDays) : null,
            password: $this->sharePassword
        );

        $this->shareUrl = $result['url'];
        $this->showShareModal = false;
        session()->flash('success', __('sales.created_successfully'));
    }

    public function revokeShareLink(PublicShareService $service): void
    {
        $company = app(CompanyContext::class)->company();
        abort_unless(auth()->user()->hasPermissionTo('sales.document.share'), 403);
        foreach (PublicShare::where('company_id', $company->id)->where('subject_type', PublicShare::SUBJECT_SALES_RETURN)->where('subject_id', $this->return->id)->where('is_active', true)->get() as $share) {
            $service->revokeShare($share, auth()->user());
        }
        $this->shareUrl = null;
        session()->flash('success', __('sales.share_revoked'));
    }

    public function render(): View
    {
        $user = auth()->user();
        $this->return->loadMissing([
            'customer', 'salesInvoice',
            'lines.invoiceLine' => fn ($query) => $query->where('company_id', $this->return->company_id)
                ->where('sales_invoice_id', $this->return->sales_invoice_id)->select(['id', 'line_number']),
        ]);
        $canPost = $user->hasPermissionTo('sales.return.post') && $this->return->status === SalesReturn::STATUS_DRAFT;
        $canVoid = $user->hasPermissionTo('sales.return.void') && $this->return->status === SalesReturn::STATUS_POSTED;
        $canShare = $user->hasPermissionTo('sales.document.share') && $this->return->status === SalesReturn::STATUS_POSTED;

        return view('livewire.pages.sales.return-detail', [
            'canPost' => $canPost,
            'canEdit' => $this->return->isDraft() && $user->can('sales.return.manage') && $user->can('sales.return.create') && $user->can('sales.invoice.view'),
            'canDiscard' => $this->return->isDraft() && $user->can('sales.return.manage'),
            'canVoid' => $canVoid,
            'canShare' => $canShare,
        ]);
    }
}
