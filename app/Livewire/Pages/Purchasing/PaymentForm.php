<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Currency;
use App\Models\MoneyAccount;
use App\Models\OpeningTradeItem;
use App\Models\Purchase;
use App\Models\Vendor;
use App\Services\Purchasing\PurchasePayablePosition;
use App\Services\Purchasing\VendorPaymentPreview;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class PaymentForm extends Component
{
    use AuthorizesPurchasingPages;
    use HandlesSearchableSelectors;

    public ?int $vendor_id = null;

    public ?int $money_account_id = null;

    public string $payment_method = 'cash';

    public string $payment_date = '';

    public string $document_locale = 'ar';

    public string $amount = '0.00';

    public string $currency_code = 'ILS';

    public string $exchange_rate = '1.0000000000';

    public ?string $reference_number = null;

    public ?string $notes = null;

    /**
     * @var list<array{
     *     purchase_id: ?int,
     *     opening_trade_item_id?: ?int,
     *     is_opening?: bool,
     *     purchase_number: string,
     *     purchase_date: string,
     *     due_date: ?string,
     *     grand_total: string,
     *     outstanding: string,
     *     allocated_amount: string,
     *     document_currency_code: string,
     *     payment_currency_amount?: string,
     *     purchase_exchange_rate: string,
     *     preview_fx: ?string,
     * }>
     */
    public array $allocations = [];

    public string $allocatedTotal = '0.00';

    public string $unallocatedAmount = '0.00';

    public string $idempotency_key = '';

    #[Locked]
    public ?int $sourcePurchaseId = null;

    #[Locked]
    public ?string $sourcePurchasePublicId = null;

    #[Locked]
    public ?string $sourcePurchaseNumber = null;

    public bool $isModal = false;

    public function boot(CompanyContext $context): void
    {
        if (isset($this->pageCompanyId)) {
            if (! $context->hasCompany() || (int) $context->companyId() !== $this->pageCompanyId) {
                abort(403);
            }
            $this->authorizePurchasingReadOnly(['purchasing.cost.view', 'money.vendor_payment.create']);
        }
    }

    public function mount(CompanyContext $context, ?int $vendor_id = null, ?int $purchase_id = null): void
    {
        $this->pageCompanyId = (int) $context->companyId();
        $company = $this->authorizePurchasingReadOnly(['purchasing.cost.view', 'money.vendor_payment.create']);

        $vendor_id ??= request()->integer('vendor_id') ?: null;
        $purchase_id ??= request()->integer('purchase_id') ?: null;

        $this->idempotency_key = (string) Str::ulid();

        $this->vendor_id = $vendor_id;
        $this->document_locale = $company->default_locale;
        $this->payment_date = Carbon::now($company->timezone)->toDateString();
        $this->currency_code = $company->base_currency_code;

        $defaultAccount = $this->eligibleMoneyAccounts()
            ->reorder()
            ->orderByRaw('currency_code = ? desc', [$company->base_currency_code])
            ->orderBy('sort_order')->orderBy('id')
            ->first();

        if ($defaultAccount !== null) {
            $this->money_account_id = $defaultAccount->id;
            $this->currency_code = $defaultAccount->currency_code;
            $this->payment_method = $defaultAccount->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
            if ($this->currency_code === $company->base_currency_code) {
                $this->exchange_rate = '1.0000000000';
            }
        }

        if ($purchase_id !== null) {
            $purchase = Purchase::where('company_id', $company->id)
                ->where('status', Purchase::STATUS_POSTED)
                ->find($purchase_id);

            if ($purchase !== null && ($position = $purchase->payablePosition())->hasOutstanding()) {
                $this->sourcePurchaseId = (int) $purchase->id;
                if (auth()->user()->hasPermissionTo('purchasing.purchase.view')) {
                    $this->sourcePurchasePublicId = $purchase->public_id;
                    $this->sourcePurchaseNumber = $purchase->purchase_number ?? __('purchasing.purchase_draft');
                }
                $this->vendor_id = $purchase->vendor_id;
                $matchingAccount = $this->eligibleMoneyAccounts()
                    ->where('currency_code', $purchase->currency_code)
                    ->first();

                $this->money_account_id = $matchingAccount?->id;
                $this->currency_code = $purchase->currency_code;
                if ($matchingAccount !== null) {
                    $this->money_account_id = $matchingAccount->id;
                    $this->currency_code = $matchingAccount->currency_code;
                    $this->payment_method = $matchingAccount->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
                    if ($this->currency_code === $company->base_currency_code) {
                        $this->exchange_rate = '1.0000000000';
                    }
                }
                $this->amount = SalesMoneyFormatter::formatMoneyInput($position->outstanding);
            }
        }

        // Foreign settlement FX is explicit operator intent, never a stale default.
        $this->exchange_rate = $this->currency_code === $company->base_currency_code ? '1.0000000000' : '';
        $this->refreshDocumentLocale();
        $this->loadOpenPurchases();

        // If purchase_id was given and pre-allocated, set it
        if ($purchase_id !== null) {
            foreach ($this->allocations as $idx => $alloc) {
                if ($alloc['purchase_id'] === $purchase_id) {
                    $this->allocations[$idx]['allocated_amount'] = $alloc['outstanding'];
                    break;
                }
            }
            $this->recalculateAllocations();
        }
    }

    public function updatedVendorId(): void
    {
        $this->sourcePurchaseId = null;
        $this->sourcePurchasePublicId = null;
        $this->sourcePurchaseNumber = null;
        $this->refreshDocumentLocale();
        $this->loadOpenPurchases();
    }

    private function refreshDocumentLocale(): void
    {
        $company = app(CompanyContext::class)->company();
        $this->document_locale = $company->isLanguageEnabled(app()->getLocale()) ? app()->getLocale() : $company->default_locale;
    }

    public function updatedMoneyAccountId(): void
    {
        if ($this->money_account_id !== null) {
            $account = $this->eligibleMoneyAccounts()->find($this->money_account_id);
            if ($account === null) {
                $this->money_account_id = null;
            } else {
                if ($this->currency_code !== $account->currency_code) {
                    $this->amount = '';
                }
                $this->currency_code = $account->currency_code;
                $this->payment_method = $account->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
                $company = app(CompanyContext::class)->company();
                $this->exchange_rate = $this->currency_code === $company->base_currency_code ? '1.0000000000' : '';
            }
        }
        $this->loadOpenPurchases();
    }

    public function updatedAmount(): void
    {
        $this->reapplySourceAllocation();
        $this->recalculateAllocations();
    }

    private function reapplySourceAllocation(): void
    {
        if ($this->sourcePurchaseId === null) {
            return;
        }

        $cleanAmount = trim((string) $this->amount);
        $isValidAmount = preg_match('/^\d+(?:\.\d{1,6})?$/D', $cleanAmount) === 1 && BigDecimal::of($cleanAmount)->isPositive();
        $currentAmount = $isValidAmount ? BigDecimal::of($cleanAmount) : BigDecimal::zero();

        foreach ($this->allocations as $idx => $alloc) {
            if ($alloc['purchase_id'] === $this->sourcePurchaseId) {
                if ($alloc['document_currency_code'] === $this->currency_code && $isValidAmount) {
                    $due = BigDecimal::of($alloc['outstanding']);
                    $allocAmount = $currentAmount->isGreaterThan($due) ? $due : $currentAmount;
                    $this->allocations[$idx]['allocated_amount'] = (string) $allocAmount;
                } else {
                    $this->allocations[$idx]['allocated_amount'] = '0.00';
                }
            } else {
                $this->allocations[$idx]['allocated_amount'] = '0.00';
            }
        }
    }

    public function updatedExchangeRate(): void
    {
        $this->recalculateAllocations();
    }

    public function loadOpenPurchases(): void
    {
        if ($this->vendor_id === null || $this->money_account_id === null) {
            $this->allocations = [];
            $this->recalculateAllocations();

            return;
        }

        $company = app(CompanyContext::class)->company();

        $purchases = Purchase::with(['returns', 'paymentAllocations.vendorPayment'])
            ->where('company_id', $company->id)
            ->where('vendor_id', $this->vendor_id)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $company->id)->where('enabled', true)->select('currency_code'))
            ->where('status', Purchase::STATUS_POSTED)
            ->orderByRaw('CASE WHEN due_date IS NOT NULL THEN 0 ELSE 1 END, due_date ASC, purchase_date ASC, id ASC')
            ->get();

        $positions = PurchasePayablePosition::forPurchases($purchases);
        $this->allocations = [];

        foreach ($purchases as $purchase) {
            $position = $positions[$purchase->id] ?? null;
            if ($position !== null && $position->hasOutstanding()) {
                $this->allocations[] = [
                    'purchase_id' => $purchase->id,
                    'opening_trade_item_id' => null,
                    'is_opening' => false,
                    'purchase_number' => $purchase->purchase_number ?? (string) $purchase->id,
                    'purchase_date' => $purchase->purchase_date->toDateString(),
                    'due_date' => $purchase->due_date?->toDateString(),
                    'grand_total' => (string) $purchase->grand_total_currency,
                    'outstanding' => (string) $position->outstanding,
                    'allocated_amount' => '0.00',
                    'document_currency_code' => $purchase->currency_code,
                    'purchase_exchange_rate' => (string) $purchase->exchange_rate,
                    'preview_fx' => '0.00',
                ];
            }
        }

        $openingItems = OpeningTradeItem::where('company_id', $company->id)
            ->where('side', OpeningTradeItem::SIDE_VENDOR)
            ->where('vendor_id', $this->vendor_id)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $company->id)->where('enabled', true)->select('currency_code'))
            ->where('status', OpeningTradeItem::STATUS_POSTED)
            ->orderBy('opening_date')
            ->get();

        foreach ($openingItems as $item) {
            $outstanding = $item->calculateOutstanding();
            if ($outstanding->isPositive()) {
                $this->allocations[] = [
                    'purchase_id' => null,
                    'opening_trade_item_id' => $item->id,
                    'is_opening' => true,
                    'purchase_number' => $item->original_reference ?: ('OPENING-'.$item->public_id),
                    'purchase_date' => $item->opening_date->toDateString(),
                    'due_date' => $item->due_date?->toDateString(),
                    'grand_total' => (string) $item->amount_currency,
                    'outstanding' => (string) $outstanding,
                    'allocated_amount' => '0.00',
                    'document_currency_code' => $item->currency_code,
                    'purchase_exchange_rate' => (string) $item->exchange_rate,
                    'preview_fx' => '0.00',
                ];
            }
        }

        if ($this->sourcePurchaseId !== null) {
            $this->reapplySourceAllocation();
        }

        $this->recalculateAllocations();
    }

    public function autoAllocate(): void
    {
        if ($this->sourcePurchaseId !== null) {
            $this->reapplySourceAllocation();
            $this->recalculateAllocations();

            return;
        }

        $remaining = BigDecimal::of($this->amount !== '' ? $this->amount : '0');

        foreach ($this->allocations as $idx => $alloc) {
            if ($alloc['document_currency_code'] !== $this->currency_code) {
                continue;
            }
            $due = BigDecimal::of($alloc['outstanding']);
            if ($remaining->isPositive()) {
                $allocAmount = $remaining->isGreaterThanOrEqualTo($due) ? $due : $remaining;
                $this->allocations[$idx]['allocated_amount'] = (string) $allocAmount;
                $remaining = $remaining->minus($allocAmount);
            } else {
                $this->allocations[$idx]['allocated_amount'] = '0.00';
            }
        }

        $this->recalculateAllocations();
    }

    /**
     * Authorize fresh company and actor context for vendor payment operations.
     */
    protected function authorizeVendorPaymentAction(): Company
    {
        $this->authorizePurchasing('purchasing.cost.view');

        return $this->authorizePurchasing('money.vendor_payment.create');
    }

    /** Copy a fresh same-currency document balance into one draft allocation. */
    public function payRemaining(int $index): void
    {
        $company = $this->authorizeVendorPaymentAction();
        if (! isset($this->allocations[$index])) {
            return;
        }
        $alloc = $this->allocations[$index];
        if (! empty($alloc['is_opening'])) {
            $openingItem = OpeningTradeItem::where('company_id', $this->pageCompanyId)
                ->where('side', OpeningTradeItem::SIDE_VENDOR)
                ->where('vendor_id', $this->vendor_id)
                ->where('status', OpeningTradeItem::STATUS_POSTED)
                ->find($alloc['opening_trade_item_id']);
            if ($openingItem === null) {
                $this->addError('allocations', __('refinement.source_line_not_found'));

                return;
            }
            $this->rejectWhitespaceShortcutRate();
            if ($this->currency_code === $company->base_currency_code) {
                $this->exchange_rate = '1.0000000000';
            }

            $this->validate(['amount' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,6})?$/D'],
                'exchange_rate' => ['nullable', 'string', 'regex:/^(?:\s*|\d{1,12}(?:\.\d{1,10})?)$/D'], ...$this->allocationRules()]);
            $remaining = $openingItem->calculateOutstanding();
            if (! $remaining->isPositive()) {
                $this->addError('allocations', __('refinement.source_line_not_found'));

                return;
            }
            $this->allocations[$index]['outstanding'] = (string) $remaining;
            $this->allocations[$index]['allocated_amount'] = (string) $remaining;
            $this->allocations[$index]['document_currency_code'] = $openingItem->currency_code;
            $this->recalculateAllocations();
            if (preg_match('/^\d+(?:\.\d+)?$/D', $this->amount) === 1
                && BigDecimal::of($this->amount)->isLessThan(BigDecimal::of($this->allocatedTotal))) {
                $this->amount = $this->allocatedTotal;
                $this->recalculateAllocations();
            }

            return;
        }

        $document = $this->quickBalanceDocuments()->whereKey((int) $this->allocations[$index]['purchase_id'])->first();
        if ($document === null) {
            $this->addError('allocations', __('refinement.source_line_not_found'));

            return;
        }
        $this->rejectWhitespaceShortcutRate();
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate(['amount' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,6})?$/D'],
            'exchange_rate' => ['nullable', 'string', 'regex:/^(?:\s*|\d{1,12}(?:\.\d{1,10})?)$/D'], ...$this->allocationRules()]);
        $remaining = $document->payablePosition()->outstanding;
        if (! $remaining->isPositive()) {
            $this->addError('allocations', __('refinement.source_line_not_found'));

            return;
        }
        $this->allocations[$index]['outstanding'] = (string) $remaining;
        $this->allocations[$index]['allocated_amount'] = (string) $remaining;
        $this->allocations[$index]['document_currency_code'] = $document->currency_code;
        // Existing preview knows payment-currency consumption for mixed currency rows.
        $this->recalculateAllocations();
        if (preg_match('/^\d+(?:\.\d+)?$/D', $this->amount) === 1
            && BigDecimal::of($this->amount)->isLessThan(BigDecimal::of($this->allocatedTotal))) {
            $this->amount = $this->allocatedTotal;
            $this->recalculateAllocations();
        }
    }

    /** Fill payment amount only; allocation edits remain deliberate operator choices. */
    public function useFullBalance(): void
    {
        $company = $this->authorizeVendorPaymentAction();
        $this->rejectWhitespaceShortcutRate();
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate(['exchange_rate' => ['nullable', 'string', 'regex:/^(?:\s*|\d{1,12}(?:\.\d{1,10})?)$/D'], ...$this->allocationRules()]);

        if ($this->sourcePurchaseId !== null) {
            $document = $this->quickBalanceDocuments()->whereKey($this->sourcePurchaseId)->first();
            if ($document !== null) {
                $remaining = $document->payablePosition()->outstanding;
                if ($remaining->isPositive()) {
                    $this->amount = SalesMoneyFormatter::formatMoneyInput($remaining);
                    foreach ($this->allocations as $idx => $alloc) {
                        if ($alloc['purchase_id'] === $this->sourcePurchaseId) {
                            $this->allocations[$idx]['allocated_amount'] = (string) $remaining;
                        } else {
                            $this->allocations[$idx]['allocated_amount'] = '0.00';
                        }
                    }
                    $this->recalculateAllocations();

                    return;
                }
            }
            $this->addError('amount', __('money.source_balance_unavailable'));

            return;
        }

        $total = BigDecimal::zero();
        foreach ($this->quickBalanceDocuments()->get() as $document) {
            $remaining = $document->payablePosition()->outstanding;
            if ($remaining->isPositive()) {
                $total = $total->plus($remaining);
            }
        }
        $openingItems = OpeningTradeItem::where('company_id', $this->pageCompanyId)
            ->where('side', OpeningTradeItem::SIDE_VENDOR)
            ->where('vendor_id', $this->vendor_id)
            ->where('currency_code', $this->currency_code)
            ->where('status', OpeningTradeItem::STATUS_POSTED)
            ->get();
        foreach ($openingItems as $item) {
            $remaining = $item->calculateOutstanding();
            if ($remaining->isPositive()) {
                $total = $total->plus($remaining);
            }
        }
        $this->amount = SalesMoneyFormatter::formatMoneyInput($total);
        $this->recalculateAllocations();
    }

    private function rejectWhitespaceShortcutRate(): void
    {
        if ($this->exchange_rate !== '' && trim($this->exchange_rate) === '') {
            throw ValidationException::withMessages([
                'exchange_rate' => __('validation.numeric', ['attribute' => __('purchasing.exchange_rate')]),
            ]);
        }
    }

    /** @return Builder<Purchase> */
    private function quickBalanceDocuments(): Builder
    {
        $this->authorizeVendorPaymentAction();
        $account = $this->eligibleMoneyAccounts()->find($this->money_account_id);
        abort_unless($account !== null && $account->currency_code === $this->currency_code, 403);
        abort_unless(Vendor::where('company_id', $this->pageCompanyId)->where('status', 'active')->whereKey($this->vendor_id)->exists(), 403);

        return Purchase::where('company_id', $this->pageCompanyId)
            ->where('vendor_id', $this->vendor_id)
            ->where('currency_code', $account->currency_code)
            ->where('status', Purchase::STATUS_POSTED);
    }

    public function recalculateAllocations(): void
    {
        $this->validate($this->allocationRules());
        $cleanAmount = trim((string) $this->amount);
        $isValidAmount = preg_match('/^\d+(?:\.\d{1,6})?$/D', $cleanAmount) === 1 && BigDecimal::of($cleanAmount)->isPositive();
        $safeAmount = $isValidAmount ? $cleanAmount : '0.00';
        $preview = app(VendorPaymentPreview::class)->calculate(
            $safeAmount,
            $this->exchange_rate,
            $this->allocations,
            $this->currency_code
        );

        $this->allocations = $preview['allocations'];
        $this->allocatedTotal = $preview['allocated'];
        $this->unallocatedAmount = $preview['unallocated'];
    }

    /** @return array<string, list<string>> */
    private function allocationRules(): array
    {
        // Blank edits are zero; nonblank input must be an exact decimal before preview or posting.
        $decimal = ['nullable', 'string', 'regex:/^(?:\s*|-?\d+(?:\.\d{1,6})?)$/D'];

        return [
            'allocations.*.allocated_amount' => $decimal,
            'allocations.*.payment_currency_amount' => $decimal,
        ];
    }

    public function save(PostVendorPaymentAction $postAction, CompanyContext $context): mixed
    {
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizePurchasing('purchasing.cost.view');
        $this->authorizePurchasing('money.vendor_payment.create');
        $user = auth()->user();

        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate([
            'vendor_id' => ['required', 'integer', Rule::exists('vendors', 'id')->where('company_id', $company->id)],
            'money_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)],
            'payment_method' => ['required', 'string', 'in:cash,bank_transfer'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'exchange_rate' => ['required', 'numeric', 'gt:0'],
            'document_locale' => ['required', 'string', 'in:ar,en'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
            ...$this->allocationRules(),
        ]);

        $pmtAmount = BigDecimal::of($this->amount);
        $allocList = [];
        $allocatedSum = BigDecimal::zero();

        foreach ($this->allocations as $alloc) {
            $amt = BigDecimal::of(trim((string) $alloc['allocated_amount']) === '' ? '0' : $alloc['allocated_amount']);
            if ($amt->isPositive()) {
                $maxDue = BigDecimal::of($alloc['outstanding']);
                if ($amt->isGreaterThan($maxDue)) {
                    $this->addError('allocations', __('purchasing.application_exceeds_available'));

                    return null;
                }

                $paymentAmount = $alloc['document_currency_code'] === $this->currency_code ? $amt
                    : BigDecimal::of(trim($alloc['payment_currency_amount'] ?? '') === '' ? '0' : $alloc['payment_currency_amount']);
                if (! $paymentAmount->isPositive()) {
                    $this->addError('allocations', __('money.payment_amount_required'));

                    return null;
                }
                $allocatedSum = $allocatedSum->plus($paymentAmount);
                if (! empty($alloc['is_opening'])) {
                    $allocList[] = [
                        'kind' => 'opening_trade_item',
                        'opening_trade_item_id' => (int) $alloc['opening_trade_item_id'],
                        'allocated_amount' => (string) $amt,
                        ...($alloc['document_currency_code'] !== $this->currency_code ? ['payment_currency_amount' => (string) $paymentAmount] : []),
                    ];
                } else {
                    $allocList[] = [
                        'kind' => 'purchase',
                        'purchase_id' => (int) $alloc['purchase_id'],
                        'allocated_amount' => (string) $amt,
                        ...($alloc['document_currency_code'] !== $this->currency_code ? ['payment_currency_amount' => (string) $paymentAmount] : []),
                    ];
                }
            }
        }

        if (collect($allocList)->contains(fn ($row) => isset($row['payment_currency_amount']))) {
            foreach ($allocList as &$row) {
                $row['payment_currency_amount'] ??= $row['allocated_amount'];
            }
            unset($row);
        }

        if ($allocatedSum->isGreaterThan($pmtAmount)) {
            $this->addError('amount', __('purchasing.application_exceeds_available'));

            return null;
        }

        $payload = [
            'vendor_id' => (int) $this->vendor_id,
            'money_account_id' => (int) $this->money_account_id,
            'payment_date' => $this->payment_date,
            'payment_method' => $this->payment_method,
            'amount' => (string) $pmtAmount,
            'exchange_rate' => $this->exchange_rate,
            'document_locale' => $this->document_locale,
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'idempotency_key' => $this->idempotency_key,
            'allocations' => $allocList,
        ];

        try {
            $payment = $postAction->execute($company, $user, $payload);
        } catch (IdempotencyConflictException) {
            $this->addError('amount', __('money.payment_retry_conflict'));

            return null;
        } catch (\InvalidArgumentException $e) {
            $message = __('purchasing.payment_request_invalid');
            if (preg_match('/Payment amount precision exceeds (\d+) decimals\./', $e->getMessage(), $m)) {
                $message = __('purchasing.payment_precision_exceeded', ['decimals' => $m[1]]);
            }
            $this->addError('amount', $message);

            return null;
        }

        session()->flash('success', __('purchasing.payment_posted_successfully'));

        if ($this->isModal) {
            $this->dispatch('vendor-payment-recorded');
            $this->dispatch('close-payment-modal');

            return null;
        }

        return redirect()->route('vendor-payments.show', $payment->public_id);
    }

    /** @return Builder<MoneyAccount> */
    private function eligibleMoneyAccounts(): Builder
    {
        return MoneyAccount::where('company_id', $this->pageCompanyId)
            ->where('is_active', true)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $this->pageCompanyId)
                ->where('enabled', true)->select('currency_code'));
    }

    public function render(CompanyContext $context): View
    {
        $this->authorizePurchasingReadOnly(['purchasing.cost.view', 'money.vendor_payment.create']);

        $company = $context->company();
        $vendorsQuery = Vendor::withTrashed()->where('company_id', $this->pageCompanyId)
            ->where(function ($query): void {
                $query->where(fn ($active) => $active->where('status', 'active')->whereNull('deleted_at'))
                    ->orWhereHas('purchases', fn ($purchase) => $purchase->where('status', Purchase::STATUS_POSTED));
            });
        $vendors = (clone $vendorsQuery)->orderBy('name_ar')->orderBy('id')->limit(25)->get();
        if ($this->vendor_id && ! $vendors->contains('id', $this->vendor_id)) {
            $selected = Vendor::withTrashed()->where('company_id', $this->pageCompanyId)->where('id', $this->vendor_id)->first();
            if ($selected) {
                $vendors->prepend($selected);
            }
        }
        $accounts = $this->eligibleMoneyAccounts()->orderBy('sort_order')->get();

        $minorUnits = (int) Currency::findOrFail($this->currency_code)->getAttribute('minor_units');
        $paymentAmountMinimum = (string) BigDecimal::one()->dividedBy(BigDecimal::of(10)->power($minorUnits), $minorUnits);

        return view('livewire.pages.purchasing.payment-form', [
            'company' => $company,
            'vendors' => $vendors,
            'accounts' => $accounts,
            'paymentAmountMinimum' => $paymentAmountMinimum,
        ]);
    }
}
