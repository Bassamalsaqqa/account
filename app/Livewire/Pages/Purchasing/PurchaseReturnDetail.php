<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Domain\Inventory\Exceptions\InsufficientStockException;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Livewire\Concerns\CorrectsTradeDocument;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\PurchaseReturn;
use App\Services\Purchasing\PurchaseReturnReadModel;
use App\Services\Purchasing\PurchaseReturnValidationException;
use App\Support\Tenancy\CompanyContext;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class PurchaseReturnDetail extends Component
{
    use AuthorizesPurchasingPages;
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

    protected function correctionPublicId(): string
    {
        return $this->publicId;
    }

    protected function correctionFamily(): string
    {
        return 'purchase_return';
    }

    #[Locked]
    public string $publicId;

    public function mount(string $publicId, CompanyContext $context): void
    {
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        PurchaseReturn::where('company_id', $company->id)->where('public_id', $publicId)->firstOrFail();
        $this->publicId = $publicId;
        if (in_array(request()->query('correction'), ['edit', 'delete'], true)) {
            $this->openCorrection(request()->query('correction'));
        }
    }

    public function boot(): void
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizePurchasing('purchasing.purchase.view');
        }
    }

    public function render(): View
    {
        $company = $this->authorizePurchasing('purchasing.purchase.view');
        $return = PurchaseReturn::where('company_id', $company->id)
            ->where('public_id', $this->publicId)
            ->firstOrFail();

        $withCost = auth()->user()->hasPermissionTo('purchasing.cost.view');
        if (! $withCost) {
            $this->closeCorrection();
        }
        $canManage = auth()->user()->hasPermissionTo('purchasing.return.manage');

        $canEdit = $return->isDraft() && $withCost && $canManage;
        $needsTransfer = $canEdit && $return->origin_goods_receipt_note_id !== null
            && ! auth()->user()->hasPermissionTo('inventory.stock.transfer');

        return view('livewire.pages.purchasing.purchase-return-detail', [
            'document' => app(PurchaseReturnReadModel::class)->detail($return, $withCost),
            'sourceLines' => DB::table('purchase_return_lines as r')
                ->join('purchase_lines as p', 'p.id', '=', 'r.purchase_line_id')
                ->where('r.company_id', $company->id)->where('r.purchase_return_id', $return->id)
                ->where('p.company_id', $company->id)->where('p.purchase_id', $return->purchase_id)
                ->pluck('p.line_number', 'r.public_id'),
            'canVoid' => $withCost && $return->isPosted() && auth()->user()->can('purchasing.return.void'),
            'canDiscard' => $canEdit,
            'withCost' => $withCost,
            'canEdit' => $canEdit,
            'needsTransfer' => $needsTransfer,
            'canPost' => $canEdit && ! $needsTransfer,
        ]);
    }

    public function post(): void
    {
        $company = $this->authorizePurchasing('purchasing.return.manage');
        $this->authorizePurchasing('purchasing.cost.view');

        $return = PurchaseReturn::where('company_id', $company->id)
            ->where('public_id', $this->publicId)
            ->firstOrFail();

        $this->resetErrorBag('post');
        try {
            app(PostPurchaseReturnAction::class)->execute($return, auth()->user());
        } catch (InvalidArgumentException|DomainException|ModelNotFoundException|InvalidInventoryMovementException|InvalidUnitConversionException|InvalidQuantityException|InsufficientStockException $exception) {
            $this->addError('post', match (true) {
                $exception instanceof PurchaseReturnValidationException => __($exception->translationKey, $exception->translationParams),
                $exception instanceof InsufficientStockException => __('return_workflow.stock_changed'),
                default => __('return_workflow.confirm_failed'),
            });

            return;
        }

        session()->flash('success', __('return_workflow.confirmed'));
    }
}
