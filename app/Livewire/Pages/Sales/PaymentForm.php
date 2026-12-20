<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Domain\Sales\Queries\CustomerBalanceQuery;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Concerns\UpdatesPaymentAccount;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Customer;
use App\Models\OpeningTradeItem;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Money\LinkedPaymentSource;
use App\Services\Money\MoneyActorGuard;
use App\Services\Money\PaymentAllocationPreview;
use App\Services\Sales\SalesInvoiceFinancialSummaryBatch;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class PaymentForm extends Component
{
    use HandlesSearchableSelectors;
    use UpdatesPaymentAccount;

    public ?int $customer_id = null;

    public ?int $money_account_id = null;

    public string $payment_method = 'cash';

    public string $payment_date = '';

    public string $document_locale = 'ar';

    public string $amount = '0.00';

    #[Locked]
    public string $currency_code = 'ILS';

    public string $exchange_rate = '1.0000000000';

    public ?string $reference_number = null;

    public ?string $notes = null;

    /**
     * @var list<array{
     *     sales_invoice_id: ?int,
     *     opening_trade_item_id?: ?int,
     *     is_opening?: bool,
     *     invoice_number: string,
     *     invoice_date: string,
     *     grand_total: string,
     *     outstanding: string,
     *     allocated_amount: string,
     *     document_currency_code: string,
     *     payment_currency_amount?: string,
     *     invoice_exchange_rate: string,
     *     preview_fx: ?string,
     * }>
     */
    public array $allocations = [];

    public string $allocatedTotal = '0.00';

    public string $unallocatedAmount = '0.00';

    #[Locked]
    public string $idempotency_key = '';

    #[Locked]
    public ?int $sourceInvoiceId = null;

    #[Locked]
    public ?string $sourceInvoicePublicId = null;

    #[Locked]
    public ?string $sourceInvoiceNumber = null;

    public bool $isModal = false;

    #[Locked]
    public int $pageCompanyId;

    public function boot(CompanyContext $context): void
    {
        if (isset($this->pageCompanyId)) {
            $user = app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');
            if ($this->sourceInvoiceId !== null || $this->allocations !== []) {
                abort_unless($user->hasPermissionTo('money.receipt.allocate'), 403);
            }
        }
    }

    public function mount(CompanyContext $context, ?int $customer_id = null, ?int $invoice_id = null): void
    {
        $customer_id ??= $this->paymentLinkId('customer_id');
        $invoice_id ??= $this->paymentLinkId('invoice_id');
        $this->idempotency_key = (string) Str::ulid();
        $company = $context->company();
        $this->pageCompanyId = (int) $company->id;
        $user = app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');

        $this->customer_id = $customer_id;
        $this->document_locale = $company->isLanguageEnabled(app()->getLocale()) ? app()->getLocale() : $company->default_locale;
        $this->payment_date = Carbon::now($company->timezone)->toDateString();
        $this->currency_code = $company->base_currency_code;

        $defaultAccount = app(EligibleMoneyAccounts::class)->query((int) $company->id)
            ->reorder()
            ->orderByRaw('currency_code = ? desc', [$company->base_currency_code])
            ->orderBy('sort_order')->orderBy('id')
            ->first();

        if ($defaultAccount !== null) {
            $this->money_account_id = $defaultAccount->id;
            $this->currency_code = $defaultAccount->currency_code;
            $this->payment_method = $defaultAccount->account_type === 'bank' ? 'bank_transfer' : 'cash';
        }

        if ($invoice_id !== null) {
            abort_unless($user->hasPermissionTo('money.receipt.allocate'), 403);
            $inv = SalesInvoice::where('company_id', $company->id)
                ->where('status', SalesInvoice::STATUS_POSTED)
                ->when($customer_id !== null, fn ($query) => $query->where('customer_id', $customer_id))
                ->find($invoice_id);
            if ($inv !== null && ($due = $inv->calculateOutstanding())->isPositive()) {
                $this->sourceInvoiceId = (int) $inv->id;
                if ($user->hasPermissionTo('sales.invoice.view')) {
                    $this->sourceInvoicePublicId = $inv->public_id;
                    $this->sourceInvoiceNumber = $inv->invoice_number ?? __('sales.draft');
                }
                $this->customer_id = $inv->customer_id;
                $accWithCurr = app(EligibleMoneyAccounts::class)->query((int) $company->id)
                    ->where('currency_code', $inv->currency_code)
                    ->where('is_active', true)
                    ->first();
                $this->money_account_id = $accWithCurr?->id;
                $this->currency_code = $inv->currency_code;
                if ($accWithCurr !== null) {
                    $this->money_account_id = $accWithCurr->id;
                    $this->currency_code = $accWithCurr->currency_code;
                    $this->payment_method = $accWithCurr->account_type === 'bank' ? 'bank_transfer' : 'cash';
                }
                $this->amount = SalesMoneyFormatter::formatMoneyInput($due);
            }
        }

        if ($invoice_id !== null && $this->sourceInvoiceId === null) {
            $this->invalidPaymentSource = true;
            $this->customer_id = null;

            return;
        }

        // A foreign settlement needs today's explicit rate, not the invoice's historical rate.
        $this->exchange_rate = $this->currency_code === $company->base_currency_code ? '1.0000000000' : '';
        $this->loadOpenInvoices();
    }

    public function updatingCustomerId(mixed $value): void
    {
        $this->changingPaymentParty($value, $this->customer_id, $this->sourceInvoiceId);
    }

    public function updatedCustomerId(): void
    {
        if ($this->partyChanged) {
            $this->showPartyBalance = false;
            $this->loadOpenInvoices();
        }
    }

    public function updatedMoneyAccountId(): void
    {
        if ($this->money_account_id !== null) {
            $account = app(EligibleMoneyAccounts::class)->query((int) app(CompanyContext::class)->companyId())->find($this->money_account_id);
            if ($account === null) {
                $this->money_account_id = null;
            } elseif ($this->applyPaymentAccount($account, 'sales_invoice_id', $this->sourceInvoiceId)) {
                return;
            }
        }
        // A temporarily unavailable channel must not turn manual allocations
        // into an advance. A party change still clears its own document rows.
        if ($this->money_account_id === null && ! $this->partyChanged) {
            return;
        }
        $this->loadOpenInvoices();
        if ($this->money_account_id !== null) {
            $this->requireLinkedDocument('sales_invoice_id', $this->sourceInvoiceId);
        }
    }

    private function reapplySourceAllocation(): void
    {
        $this->allocateLinkedAmount('sales_invoice_id', $this->sourceInvoiceId);
    }

    /** @return Builder<SalesInvoice> */
    private function allocationDocuments(): Builder
    {
        return SalesInvoice::where('company_id', $this->pageCompanyId)
            ->where('customer_id', $this->customer_id)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $this->pageCompanyId)->where('enabled', true)->select('currency_code'))
            ->where('status', SalesInvoice::STATUS_POSTED);
    }

    public function updatingAllocations(): void
    {
        abort_unless(auth()->user()->hasPermissionTo('money.receipt.allocate'), 403);
    }

    public function loadOpenInvoices(): void
    {
        if ($this->customer_id === null || $this->money_account_id === null
            || ! auth()->user()->hasPermissionTo('money.receipt.allocate')) {
            $this->allocations = [];
            $this->recalculateAllocations();

            return;
        }

        $company = app(CompanyContext::class)->company();

        $invoices = $this->allocationDocuments()
            ->orderBy('issue_date')
            ->get();

        $invoiceSummaries = app(SalesInvoiceFinancialSummaryBatch::class)
            ->summarize($invoices, (int) $company->id);

        $this->allocations = [];

        foreach ($invoices as $inv) {
            $outstanding = $invoiceSummaries[(int) $inv->id]['outstanding'];
            if ($outstanding->isPositive()) {
                $this->allocations[] = [
                    'sales_invoice_id' => $inv->id,
                    'opening_trade_item_id' => null,
                    'is_opening' => false,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date' => $inv->issue_date->toDateString(),
                    'grand_total' => (string) $inv->grand_total,
                    'outstanding' => (string) $outstanding,
                    'allocated_amount' => '0.00',
                    'document_currency_code' => $inv->currency_code,
                    'invoice_exchange_rate' => (string) $inv->exchange_rate,
                    'preview_fx' => '0.00',
                ];
            }
        }

        $openingItems = OpeningTradeItem::where('company_id', $company->id)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->where('customer_id', $this->customer_id)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $company->id)->where('enabled', true)->select('currency_code'))
            ->where('status', OpeningTradeItem::STATUS_POSTED)
            ->orderBy('opening_date')
            ->get();

        foreach ($openingItems as $item) {
            $outstanding = $item->calculateOutstanding();
            if ($outstanding->isPositive()) {
                $this->allocations[] = [
                    'sales_invoice_id' => null,
                    'opening_trade_item_id' => $item->id,
                    'is_opening' => true,
                    'invoice_number' => $item->original_reference ?: ('OPENING-'.$item->public_id),
                    'invoice_date' => $item->opening_date->toDateString(),
                    'grand_total' => (string) $item->amount_currency,
                    'outstanding' => (string) $outstanding,
                    'allocated_amount' => '0.00',
                    'document_currency_code' => $item->currency_code,
                    'invoice_exchange_rate' => (string) $item->exchange_rate,
                    'preview_fx' => '0.00',
                ];
            }
        }

        if ($this->sourceInvoiceId !== null) {
            $this->reapplySourceAllocation();
        }

        $this->recalculateAllocations();
    }

    public function autoAllocate(): void
    {
        $this->authorizePaymentAction();
        if ($this->sourceInvoiceId !== null) {
            $this->reapplySourceAllocation();
            $this->recalculateAllocations();

            return;
        }

        $this->validate(['amount' => ['required', 'string', 'regex:/^\d+(?:\.\d{1,6})?$/D']]);
        $remaining = BigDecimal::of($this->amount);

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
     * Authorize fresh company and actor context for payment operations.
     */
    protected function authorizePaymentAction(): Company
    {
        abort_unless(auth()->check(), 403, 'Unauthorized.');
        $context = app(CompanyContext::class);
        abort_unless($context->hasCompany(), 403, 'No active company context.');
        if (isset($this->pageCompanyId)) {
            abort_unless((int) $context->companyId() === $this->pageCompanyId, 403, 'Company context mismatch.');
        }
        $company = $context->company();
        /** @var User $user */
        $user = auth()->user();
        abort_unless($user->belongsToCompany($company->id), 403, 'User does not belong to active company.');
        abort_unless(Company::whereKey($company->id)->where('status', 'active')->exists(), 403, 'Inactive company.');
        $user = app(MoneyActorGuard::class)->authorize((int) $company->id, 'money.receipt.create');
        abort_unless($user->hasPermissionTo('money.receipt.allocate'), 403);

        return $company;
    }

    /** Copy a fresh same-currency document balance into one draft allocation. */
    public function payRemaining(int $index): void
    {
        $company = $this->authorizePaymentAction();
        if (! isset($this->allocations[$index])) {
            return;
        }
        $alloc = $this->allocations[$index];
        if (! empty($alloc['is_opening'])) {
            $openingItem = OpeningTradeItem::where('company_id', $this->pageCompanyId)
                ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
                ->where('customer_id', $this->customer_id)
                ->where('status', OpeningTradeItem::STATUS_POSTED)
                ->find($alloc['opening_trade_item_id']);
            if ($openingItem === null) {
                $this->addError('allocations', __('refinement.source_line_not_found'));

                return;
            }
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

        $document = $this->quickBalanceDocuments()->whereKey((int) $this->allocations[$index]['sales_invoice_id'])->first();
        if ($document === null) {
            $this->addError('allocations', __('refinement.source_line_not_found'));

            return;
        }
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate(['amount' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,6})?$/D'],
            'exchange_rate' => ['nullable', 'string', 'regex:/^(?:\s*|\d{1,12}(?:\.\d{1,10})?)$/D'], ...$this->allocationRules()]);
        $remaining = $document->calculateOutstanding();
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
        $company = $this->authorizePaymentAction();
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate(['exchange_rate' => ['nullable', 'string', 'regex:/^(?:\s*|\d{1,12}(?:\.\d{1,10})?)$/D'], ...$this->allocationRules()]);

        if ($this->sourceInvoiceId !== null) {
            $document = $this->quickBalanceDocuments()->whereKey($this->sourceInvoiceId)->first();
            if ($document !== null) {
                $remaining = app(SalesInvoiceFinancialSummaryBatch::class)
                    ->summarize([$document], $this->pageCompanyId)[(int) $document->id]['outstanding'];
                if ($remaining->isPositive()) {
                    $this->fillLinkedBalance('sales_invoice_id', $this->sourceInvoiceId, $remaining, $this->loadOpenInvoices(...));

                    return;
                }
            }
            $this->addError('amount', __('money.source_balance_unavailable'));

            return;
        }

        $documents = $this->quickBalanceDocuments()->get();
        $documentSummaries = app(SalesInvoiceFinancialSummaryBatch::class)
            ->summarize($documents, $this->pageCompanyId);
        $total = BigDecimal::zero();
        foreach ($documents as $document) {
            $remaining = $documentSummaries[(int) $document->id]['outstanding'];
            if ($remaining->isPositive()) {
                $total = $total->plus($remaining);
            }
        }
        $openingItems = OpeningTradeItem::where('company_id', $this->pageCompanyId)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->where('customer_id', $this->customer_id)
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

    /** @return Builder<SalesInvoice> */
    private function quickBalanceDocuments(): Builder
    {
        $company = $this->authorizePaymentAction();
        $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId)->find($this->money_account_id);
        abort_unless($account !== null && $account->currency_code === $this->currency_code, 403);
        abort_unless(Customer::where('company_id', $this->pageCompanyId)->where('status', 'active')->whereKey($this->customer_id)->exists(), 403);

        return SalesInvoice::where('company_id', $this->pageCompanyId)
            ->where('customer_id', $this->customer_id)
            ->where('currency_code', $account->currency_code)
            ->where('status', SalesInvoice::STATUS_POSTED);
    }

    public function recalculateAllocations(): void
    {
        $preview = PaymentAllocationPreview::Receipt->calculate(
            $this->previewAmount(),
            trim($this->exchange_rate),
            $this->allocations,
            $this->currency_code
        );
        $this->allocations = $preview['allocations'];
        $this->allocatedTotal = $preview['allocated'];
        $this->unallocatedAmount = $preview['unallocated'];
    }

    public function save(PostCustomerPaymentAction $postAction): mixed
    {
        $company = app(CompanyContext::class)->company();
        $user = app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');
        $this->ensureValidPaymentSource();

        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'money_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)],
            'payment_method' => ['required', 'string', 'in:cash,bank_transfer'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'regex:/^\d+(?:\.\d{1,6})?$/D', 'numeric', 'gt:0'],
            'exchange_rate' => ['required', 'regex:/^\d+(?:\.\d{1,10})?$/D', 'numeric', 'gt:0'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
            ...$this->allocationRules(),
        ]);

        $pmtAmount = BigDecimal::of($this->amount);
        $allocList = [];
        $allocatedSum = BigDecimal::zero();

        foreach ($this->allocations as $alloc) {
            [$amt, $paymentAmount] = $this->allocationAmounts($alloc);
            if ($amt->isPositive()) {
                $maxDue = BigDecimal::of($alloc['outstanding']);
                if ($amt->isGreaterThan($maxDue)) {
                    $this->addError('allocations', __('money.allocation_above_due'));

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
                        'kind' => 'sales_invoice',
                        'sales_invoice_id' => (int) $alloc['sales_invoice_id'],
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
            $this->addError('amount', __('money.allocation_above_payment'));

            return null;
        }

        $payload = [
            'customer_id' => (int) $this->customer_id,
            'money_account_id' => (int) $this->money_account_id,
            'payment_date' => $this->payment_date,
            'document_locale' => $this->document_locale,
            'payment_method' => $this->payment_method,
            'amount' => (string) $pmtAmount,
            'exchange_rate' => $this->exchange_rate,
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'idempotency_key' => $this->idempotency_key,
            'allocations' => $allocList,
        ];

        if (! empty($allocList) && ! $user->hasPermissionTo('money.receipt.allocate')) {
            abort(403, 'Unauthorized to allocate receipts.');
        }

        try {
            $payment = $postAction->execute($company, $user, $payload,
                advanceSource: LinkedPaymentSource::forAdvance($this->sourceInvoiceId, 'sales_invoice_id', $this->allocations, $allocList),
            );
        } catch (IdempotencyConflictException) {
            $this->addError('amount', __('money.payment_retry_conflict'));

            return null;
        } catch (\InvalidArgumentException|RoundingNecessaryException) {
            $this->addError('amount', __('money.invalid_request'));

            return null;
        }

        session()->flash('success', __('sales.posted_successfully'));

        if ($this->isModal) {
            $this->dispatch('payment-recorded');
            $this->dispatch('close-payment-modal');

            return null;
        }

        return $user->hasPermissionTo('money.receipt.view')
            ? redirect()->route('payments.show', $payment->public_id)
            : redirect()->route('dashboard');
    }

    public function render(CompanyContext $context): View
    {
        $user = app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');
        $company = $context->company();
        $customersQuery = Customer::where('company_id', $company->id)->where('status', 'active');
        $customers = (clone $customersQuery)->orderBy('name_ar')->orderBy('id')->limit(25)->get();
        if ($this->customer_id && ! $customers->contains('id', $this->customer_id)) {
            $selected = Customer::where('company_id', $company->id)->where('id', $this->customer_id)->first();
            if ($selected) {
                $customers->prepend($selected);
            }
        }
        $accounts = app(EligibleMoneyAccounts::class)->query((int) $company->id)->reorder('sort_order')->orderBy('id')->get();

        $this->redactFxPreview();
        if (! $user->hasPermissionTo('sales.invoice.view')) {
            $this->sourceInvoicePublicId = null;
            $this->sourceInvoiceNumber = null;
        }
        $canViewBalance = $this->customer_id !== null && $customers->contains('id', $this->customer_id)
            && $user->hasPermissionTo('customers.view');
        $partyBalances = [];
        if ($canViewBalance && $this->showPartyBalance) {
            $balances = app(CustomerBalanceQuery::class)->execute([$this->customer_id]);
            $partyBalances = array_map(fn ($row) => $row['outstanding'], $balances[$this->customer_id] ?? []);
        }

        return view('livewire.pages.sales.payment-form', [
            'company' => $company,
            'customers' => $customers,
            'accounts' => $accounts,
            'canViewBalance' => $canViewBalance,
            'canAllocate' => $user->hasPermissionTo('money.receipt.allocate'),
            'paymentAmountMinimum' => $this->paymentAmountMinimum(),
            'paymentBackRoute' => $user->hasPermissionTo('money.receipt.view') ? 'payments.index' : 'dashboard',
            'partyBalances' => $partyBalances,
        ]);
    }
}
