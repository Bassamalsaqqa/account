<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Actions\Purchasing\AllocateLandedCostAction;
use App\Actions\Purchasing\DeletePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\RemoveLandedCostAllocationAction;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Exceptions\NoActiveCompanyException;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Expense;
use App\Models\LandedCostAllocation;
use App\Models\Purchase;
use App\Services\Corrections\CorrectionPresentationAccess;
use App\Services\Corrections\PurchaseCorrection;
use App\Services\Purchasing\DuplicateVendorInvoice;
use App\Services\Purchasing\PurchaseReadModel;
use App\Support\Tenancy\CompanyContext;
use App\Support\TradeRegisterReturn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class PurchaseDetail extends Component
{
    use AuthorizesPurchasingPages;

    #[Locked]
    public string $publicId;

    #[Locked]
    public ?string $reviewedDraftRevision = null;

    public ?int $selectedExpenseId = null;

    public string $allocationMethod = 'value';

    /** @var array<int, string> */
    public array $manualAllocations = [];

    public ?string $landedError = null;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $correctionPreview = null;

    public string $correctionMode = 'delete';

    public string $correctionReason = '';

    public string $correctionDate = '';

    public bool $correctionOpen = false;

    public function deleteDraft(?string $publicId = null): void
    {
        if ($publicId !== null && $publicId !== $this->publicId) {
            abort(403);
        }
        $company = $this->authorizePurchasing('purchasing.purchase.edit_draft');
        $this->authorizePurchasing('purchasing.cost.view');
        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        try {
            app(DeletePurchaseDraftAction::class)->execute($purchase, auth()->user());
            session()->flash('success', __('purchase_draft_delete.deleted'));
            $this->redirectRoute('purchases.index', navigate: true);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());
        }
    }

    public function openCorrection(string $mode): void
    {
        $this->authorizePurchasing('purchasing.purchase.void');
        $this->authorizePurchasing('purchasing.cost.view');
        abort_unless(in_array($mode, ['edit', 'delete'], true), 422);
        $this->correctionMode = $mode;
        $this->correctionDate = now($this->authorizePurchasing('purchasing.purchase.view')->timezone)->toDateString();
        $this->correctionPreview = null;
        $this->correctionOpen = true;
        $this->resetValidation();
    }

    public function closeCorrection(): void
    {
        $this->correctionOpen = false;
        $this->correctionPreview = null;
    }

    public function previewCorrection(): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        $this->correctionPreview = app(PurchaseCorrection::class)->preview(
            $purchase, auth()->user(), $this->correctionMode, $this->correctionReason, $this->correctionDate
        );
    }

    public function executeCorrection(): void
    {
        $this->authorizePurchasing('purchasing.purchase.view');
        $token = $this->correctionPreview['token'] ?? '';
        try {
            $result = app(PurchaseCorrection::class)->execute($token, auth()->user());
            $this->closeCorrection();
            $this->redirectRoute($result->isDraft() ? 'purchases.edit' : 'purchases.show', ['publicId' => $result->public_id], navigate: true);
        } catch (ValidationException $e) {
            $this->correctionPreview = null;
            throw $e;
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->correctionPreview = null;
            $this->addError('correction', __('corrections.failed'));
        }
    }

    public bool $showPaymentModal = false;

    #[On('close-payment-modal')]
    public function closePaymentModal(): void
    {
        $this->showPaymentModal = false;
    }

    #[Locked]
    public string $registerBack;

    public function mount(string $publicId, CompanyContext $context): void
    {
        $this->registerBack = TradeRegisterReturn::purchases($publicId);
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        Purchase::where('company_id', $company->id)->where('public_id', $publicId)->firstOrFail();
        $this->publicId = $publicId;
        if (in_array(request()->query('correction'), ['edit', 'delete'], true)) {
            $this->openCorrection(request()->query('correction'));
        }
    }

    public function render(): View
    {
        // Keep the visible vendor, landed costs and line revision in one authorized read.
        return DB::transaction(fn () => $this->detailView());
    }

    private function detailView(): View
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        $withCost = auth()->user()->hasPermissionTo('purchasing.cost.view');
        if (! $withCost || (! empty($this->correctionPreview['payments']) && ! $this->canReadVendorFinancials())) {
            $this->closeCorrection();
        }
        if ($this->correctionPreview !== null) {
            try {
                CorrectionPresentationAccess::authorize((int) $company->id, $this->correctionPreview['presentation_permissions'] ?? null);
            } catch (AuthorizationException) {
                $this->closeCorrection();
            }
        }
        $payablePosition = ($this->canReadVendorFinancials() && $purchase->isPosted()) ? $purchase->payablePosition() : null;

        $canPayVendor = $payablePosition !== null && $payablePosition->hasOutstanding() && auth()->user()->hasPermissionTo('money.vendor_payment.create');
        $this->showPaymentModal = $this->showPaymentModal && $canPayVendor;

        $canReadLanded = $withCost && auth()->user()->hasPermissionTo('money.expense.view');
        $canManageLanded = $canReadLanded && $purchase->isDraft() && auth()->user()->hasPermissionTo('purchasing.landed_cost.manage');

        $landedAllocations = collect();
        $availableExpenses = collect();

        if ($canReadLanded) {
            $landedAllocations = LandedCostAllocation::where('company_id', $company->id)
                ->where('purchase_id', $purchase->id)
                ->with(['expense', 'purchaseLine'])
                ->get()
                ->groupBy('expense_id');

            if ($canManageLanded) {
                $alreadyAllocatedExpenseIds = LandedCostAllocation::where('company_id', $company->id)
                    ->whereIn('status', [LandedCostAllocation::STATUS_DRAFT, LandedCostAllocation::STATUS_LOCKED])
                    ->pluck('expense_id');

                $purchaseDate = $purchase->purchase_date->toDateString();

                $availableExpenses = Expense::where('company_id', $company->id)
                    ->where('status', Expense::STATUS_POSTED)
                    ->whereNull('reversed_at')
                    ->where('classification', Expense::CLASSIFICATION_LANDED_COST)
                    ->where('expense_date', '<=', $purchaseDate)
                    ->whereNotIn('id', $alreadyAllocatedExpenseIds)
                    ->orderByDesc('expense_date')
                    ->get();
            }
        }

        $document = app(PurchaseReadModel::class)->detail($purchase, $withCost, includePostingRevision: true);
        $this->reviewedDraftRevision = $document['posting_revision'] ?? null;
        unset($document['posting_revision']);

        return view('livewire.pages.purchasing.purchase-detail', [
            'correctionHistory' => DB::table('purchase_correction_receipts')->where('company_id', $company->id)->where(fn ($q) => $q->where('purchase_id', $purchase->id)->orWhere('replacement_id', $purchase->id))->first(),
            'document' => $document,
            'withCost' => $withCost,
            'purchase' => $purchase,
            'payablePosition' => $payablePosition,
            'canPayVendor' => $canPayVendor,
            'canEdit' => $purchase->isDraft() && auth()->user()->hasPermissionTo('purchasing.purchase.edit_draft'),
            'canPost' => $this->reviewedDraftRevision !== null,
            'canCreateReturn' => $purchase->isPosted() && $withCost && auth()->user()->hasPermissionTo('purchasing.return.manage'),
            'canCreatePurchase' => $withCost && auth()->user()->hasPermissionTo('purchasing.purchase.create'),
            'duplicateWarning' => app(DuplicateVendorInvoice::class)->exists($company->id, $purchase->vendor_id, $purchase->vendor_invoice_number, $purchase->id),
            'canManageLanded' => $canManageLanded,
            'landedAllocations' => $landedAllocations,
            'availableExpenses' => $availableExpenses,
        ]);
    }

    public function attachLandedCost(): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        $this->authorizePurchasing('purchasing.landed_cost.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        if (! $purchase->isDraft()) {
            $this->landedError = __('purchasing.draft_effects_forbidden');

            return;
        }

        $this->validate([
            'selectedExpenseId' => 'required|integer',
            'allocationMethod' => 'required|in:value,quantity,manual',
            'manualAllocations' => 'array',
            'manualAllocations.*' => 'nullable|numeric|gte:0',
        ]);

        $expense = Expense::where('company_id', $company->id)->findOrFail($this->selectedExpenseId);

        try {
            app(AllocateLandedCostAction::class)->execute(
                $purchase,
                $expense,
                $this->allocationMethod,
                auth()->user(),
                $this->manualAllocations
            );
            $this->selectedExpenseId = null;
            $this->allocationMethod = 'value';
            $this->manualAllocations = [];
            $this->landedError = null;
            session()->flash('success', __('purchasing.landed_cost_attached'));
        } catch (\Throwable $e) {
            $this->landedError = __('purchasing.landed_cost_failed');
        }
    }

    public function removeLandedCost(int $expenseId): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        $this->authorizePurchasing('purchasing.landed_cost.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        if (! $purchase->isDraft()) {
            return;
        }

        $expense = Expense::where('company_id', $company->id)->findOrFail($expenseId);

        try {
            app(RemoveLandedCostAllocationAction::class)->execute($purchase, $expense, auth()->user());
            $this->landedError = null;
            session()->flash('success', __('purchasing.landed_cost_removed'));
        } catch (\Throwable $e) {
            $this->landedError = __('purchasing.landed_cost_failed');
        }
    }

    public function post(): void
    {
        $company = $this->authorizePurchasing('purchasing.purchase.post');
        $this->authorizePurchasing('purchasing.cost.view');
        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail();
        $this->resetErrorBag('post');
        if ($this->reviewedDraftRevision === null || ! $purchase->isDraft()) {
            $this->addError('post', __('workflow.review_changed_draft'));

            return;
        }

        try {
            app(PostPurchaseAction::class)->execute($purchase, auth()->user(), $this->reviewedDraftRevision);
            session()->flash('success', __('purchasing.purchase_posted'));
        } catch (ConflictHttpException) {
            $this->addError('post', __('workflow.review_changed_draft'));
        } catch (\Throwable $exception) {
            $this->addError('post', $this->resolveUserErrorMessage($exception));
        }
    }

    protected function resolveUserErrorMessage(\Throwable $e): string
    {
        if ($e instanceof AuthorizationException
            || $e instanceof NoActiveCompanyException
            || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
            throw $e;
        }

        if ($e instanceof \InvalidArgumentException) {
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'positive_post_total_required') || str_contains($msg, 'positive')) {
                return __('purchasing.positive_post_total_required');
            }
            if (str_contains($msg, 'lots') || str_contains($msg, 'lot') || str_contains($msg, 'expiry')) {
                return __('purchasing.lots_must_be_complete');
            }
        }

        if ($e instanceof InvalidUnitConversionException || $e instanceof InvalidQuantityException) {
            return __('mobile.invalid_unit');
        }

        report($e);

        return __('purchasing.post_integrity_failed');
    }
}
