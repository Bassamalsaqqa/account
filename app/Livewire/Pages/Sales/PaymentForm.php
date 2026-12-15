<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Customer;
use App\Models\OpeningTradeItem;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Money\MoneyActorGuard;
use App\Services\Sales\ReceiptPreview;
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

    public ?int $customer_id = null;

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
     *     preview_fx: string,
     * }>
     */
    public array $allocations = [];

    public string $allocatedTotal = '0.00';

    public string $unallocatedAmount = '0.00';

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
            app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');
        }
    }

    public function mount(CompanyContext $context, ?int $customer_id = null, ?int $invoice_id = null): void
    {
        $customer_id ??= request()->integer('customer_id') ?: null;
        $invoice_id ??= request()->integer('invoice_id') ?: null;
        $this->idempotency_key = (string) Str::ulid();
        $company = $context->company();
        $this->pageCompanyId = (int) $company->id;
        $user = auth()->user();

        if (! $user->hasPermissionTo('money.receipt.create')) {
            abort(403, 'Unauthorized.');
        }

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
            $inv = SalesInvoice::where('company_id', $company->id)->where('status', SalesInvoice::STATUS_POSTED)->find($invoice_id);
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

        // A foreign settlement needs today's explicit rate, not the invoice's historical rate.
        $this->exchange_rate = $this->currency_code === $company->base_currency_code ? '1.0000000000' : '';
        $this->loadOpenInvoices();
    }

    public function updatedCustomerId(): void
    {
        $this->sourceInvoiceId = null;
        $this->sourceInvoicePublicId = null;
        $this->sourceInvoiceNumber = null;
        $this->loadOpenInvoices();
    }

    public function updatedMoneyAccountId(): void
    {
        if ($this->money_account_id !== null) {
            $account = app(EligibleMoneyAccounts::class)->query((int) app(CompanyContext::class)->companyId())->find($this->money_account_id);
            if ($account === null) {
                $this->money_account_id = null;
            } else {
                if ($this->currency_code !== $account->currency_code) {
                    $this->amount = '';
                }
                $this->currency_code = $account->currency_code;
                $this->payment_method = $account->account_type === 'bank' ? 'bank_transfer' : 'cash';
                $company = app(CompanyContext::class)->company();
                $this->exchange_rate = $this->currency_code === $company->base_currency_code ? '1.0000000000' : '';
            }
        }
        $this->loadOpenInvoices();
    }

    public function updatedAmount(): void
    {
        $this->reapplySourceAllocation();
        $this->recalculateAllocations();
    }

    private function reapplySourceAllocation(): void
    {
        if ($this->sourceInvoiceId === null) {
            return;
        }

        $cleanAmount = trim((string) $this->amount);
        $isValidAmount = preg_match('/^\d+(?:\.\d{1,6})?$/D', $cleanAmount) === 1 && BigDecimal::of($cleanAmount)->isPositive();
        $currentAmount = $isValidAmount ? BigDecimal::of($cleanAmount) : BigDecimal::zero();

        foreach ($this->allocations as $idx => $alloc) {
            if ($alloc['sales_invoice_id'] === $this->sourceInvoiceId) {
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

    public function loadOpenInvoices(): void
    {
        if ($this->customer_id === null || $this->money_account_id === null) {
            $this->allocations = [];
            $this->recalculateAllocations();

            return;
        }

        $company = app(CompanyContext::class)->company();

        $invoices = SalesInvoice::where('company_id', $company->id)
            ->where('customer_id', $this->customer_id)
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $company->id)->where('enabled', true)->select('currency_code'))
            ->where('status', SalesInvoice::STATUS_POSTED)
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
        if ($this->sourceInvoiceId !== null) {
            $this->reapplySourceAllocation();
            $this->recalculateAllocations();

            return;
        }

        $remaining = BigDecimal::of($this->amount ?: '0');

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
        app(MoneyActorGuard::class)->authorize((int) $company->id, 'money.receipt.create');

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
                    $this->amount = SalesMoneyFormatter::formatMoneyInput($remaining);
                    foreach ($this->allocations as $idx => $alloc) {
                        if ($alloc['sales_invoice_id'] === $this->sourceInvoiceId) {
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
        $this->validate($this->allocationRules());
        $cleanAmount = trim((string) $this->amount);
        $isValidAmount = preg_match('/^\d+(?:\.\d{1,6})?$/D', $cleanAmount) === 1 && BigDecimal::of($cleanAmount)->isPositive();
        $safeAmount = $isValidAmount ? $cleanAmount : '0.00';
        $preview = app(ReceiptPreview::class)->calculate($safeAmount, $this->exchange_rate, $this->allocations, $this->currency_code);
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

    public function save(PostCustomerPaymentAction $postAction): mixed
    {
        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        if (! $user->hasPermissionTo('money.receipt.create')) {
            abort(403, 'Unauthorized.');
        }

        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'money_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)],
            'payment_method' => ['required', 'string', 'in:cash,bank_transfer'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'exchange_rate' => ['required', 'numeric', 'gt:0'],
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
                    $this->addError('allocations', "Allocation for invoice {$alloc['invoice_number']} cannot exceed outstanding balance ({$maxDue}).");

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
            $this->addError('amount', "Total allocations ({$allocatedSum}) cannot exceed receipt amount ({$pmtAmount}).");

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
            $payment = $postAction->execute($company, $user, $payload);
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

        return redirect()->route('payments.show', $payment->public_id);
    }

    public function render(CompanyContext $context): View
    {
        app(MoneyActorGuard::class)->authorize($this->pageCompanyId, 'money.receipt.create');
        $company = $context->company();
        $customersQuery = Customer::where('company_id', $company->id)->where('status', 'active');
        $customers = (clone $customersQuery)->orderBy('name_ar')->orderBy('id')->limit(25)->get();
        if ($this->customer_id && ! $customers->contains('id', $this->customer_id)) {
            $selected = Customer::where('company_id', $company->id)->where('id', $this->customer_id)->first();
            if ($selected) {
                $customers->prepend($selected);
            }
        }
        $accounts = app(EligibleMoneyAccounts::class)->query((int) $company->id)->orderBy('sort_order')->get();

        return view('livewire.pages.sales.payment-form', [
            'company' => $company,
            'customers' => $customers,
            'accounts' => $accounts,
        ]);
    }
}
