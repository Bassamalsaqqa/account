<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Models\CompanyCurrency;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\OpeningTradeItem;
use App\Models\VendorPayment;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Money\MoneyValues;
use App\Services\Money\PaymentAllocationPreview;
use App\Services\Money\PaymentBookPreview;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

trait UpdatesPaymentAccount
{
    #[Locked]
    public bool $amountClearedForCurrency = false;

    #[Locked]
    public bool $invalidPaymentSource = false;

    public bool $showPartyBalance = false;

    /** @var list<array{string, string}> Exact editable values behind the last rendered linked preview. */
    #[Locked]
    public array $paymentPreviewInputs = [];

    private bool $paymentSourceRead = false;

    private bool $resumingPayment = false;

    private bool $accountSelected = false;

    private bool $unsupportedMethod = false;

    private bool $partyChanged = false;

    public function hydrateUpdatesPaymentAccount(): void
    {
        $this->resumingPayment = true;
    }

    /** Resolve a lost reply before a refreshed balance can change the original split. */
    private function recordedPayment(): ?View
    {
        if (! $this->resumingPayment || $this->idempotency_key === '') {
            return null;
        }

        $receipt = self::ALLOCATION_PREVIEW === PaymentAllocationPreview::Receipt;
        $model = $receipt ? CustomerPayment::class : VendorPayment::class;
        $publicId = $model::where('company_id', $this->pageCompanyId)
            ->where('created_by', auth()->id())
            ->where('idempotency_key', $this->idempotency_key)
            ->value('public_id');
        if ($publicId === null) {
            return null;
        }

        // Both forms have reauthorized the actor for this company before this lookup.
        $canView = ! $receipt || auth()->user()->hasPermissionTo('money.receipt.view');

        return view('livewire.pages.money.payment-recorded', [
            'message' => $this->getErrorBag()->first('amount') === __('money.payment_retry_conflict')
                ? 'money.payment_retry_conflict' : 'payment_entry.already_recorded',
            'recordUrl' => $canView ? route($receipt ? 'payments.show' : 'vendor-payments.show', $publicId) : route('dashboard'),
            'createLabel' => $canView ? __('payment_entry.view_recorded') : __('payment_entry.return_home'),
            'closeEvent' => $this->isModal ? ($receipt ? 'payment-recorded' : 'vendor-payment-recorded') : null,
        ]);
    }

    private function paymentAmountMinimum(): string
    {
        $scale = app(CurrencyMinorUnitsResolver::class)->resolve($this->currency_code);

        return (string) BigDecimal::one()->dividedBy(BigDecimal::of(10)->power($scale), $scale);
    }

    private function paymentLinkId(string $key): ?int
    {
        // Keep a malformed document link distinct from a standalone entry.
        return request()->has($key) ? (int) filter_var(request($key), FILTER_VALIDATE_INT) : null;
    }

    private function changingPaymentParty(mixed $value, ?int $current, ?int $source): void
    {
        $this->partyChanged = (string) $value !== (string) $current;
        // A document entry has a read-only party. It must never become a standalone advance.
        abort_if($source !== null && $this->partyChanged, 403);
    }

    public function updatingMoneyAccountId(): void
    {
        // Livewire assigns the entire batch before running any updated* hook.
        $this->accountSelected = true;
    }

    public function updatingPaymentMethod(mixed $value): void
    {
        $this->unsupportedMethod = ! in_array($value, ['cash', 'bank_transfer'], true);
    }

    public function updatedPaymentMethod(): void
    {
        if ($this->accountSelected || $this->unsupportedMethod) {
            return;
        }

        $type = $this->payment_method === 'bank_transfer' ? MoneyAccount::TYPE_BANK : MoneyAccount::TYPE_CASH;
        $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, $type)
            ->reorder()
            ->orderByRaw('id = ? desc', [$this->money_account_id])
            ->orderByRaw('currency_code = ? desc', [$this->currency_code])
            ->orderByRaw('currency_code = ? desc', [app(CompanyContext::class)->company()->base_currency_code])
            ->orderBy('sort_order')->orderBy('id')->first();
        if ($account?->id !== $this->money_account_id) {
            $this->money_account_id = $account?->id;
            $this->updatedMoneyAccountId();
        }
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'amount.*' => __('payment_entry.amount_error'),
            'exchange_rate.*' => __('payment_entry.rate_error'),
            'money_account_id.*' => __('payment_entry.account_error'),
            'payment_method.in' => __('payment_entry.check_error'),
            'allocations.*.allocated_amount.regex' => __('payment_entry.allocation_error'),
            'allocations.*.payment_currency_amount.regex' => __('payment_entry.allocation_error'),
        ];
    }

    private function ensureValidPaymentSource(): void
    {
        if ($this->invalidPaymentSource) {
            throw ValidationException::withMessages(['allocations' => __('payment_entry.invalid_source')]);
        }
    }

    private function redactFxPreview(): void
    {
        if (! auth()->user()->hasPermissionTo('reports.financial.view')) {
            foreach ($this->allocations as $index => $row) {
                $this->allocations[$index]['preview_fx'] = null;
            }
        }
    }

    public function dehydrateUpdatesPaymentAccount(): void
    {
        // A renderless party search can also carry pending amount or rate edits.
        $this->redactFxPreview();
    }

    /** @return array<string, list<string>> */
    private function allocationRules(): array
    {
        // Blank edits are zero. Preserve the original decimal strings for posting.
        $decimal = ['nullable', 'string', 'regex:/^(?:\s*|-?\d+(?:\.\d{1,6})?)$/D'];

        return [
            'allocations.*.allocated_amount' => $decimal,
            'allocations.*.payment_currency_amount' => $decimal,
        ];
    }

    /** @param array<string, mixed> $row
     * @return array{BigDecimal, BigDecimal}
     */
    private function allocationAmounts(array $row): array
    {
        $document = trim((string) ($row['allocated_amount'] ?? ''));
        $paid = trim((string) ($row['payment_currency_amount'] ?? ''));
        $applied = BigDecimal::of($document === '' ? '0' : $document);
        $consumed = $row['document_currency_code'] === $this->currency_code
            ? $applied : BigDecimal::of($paid === '' ? '0' : $paid);

        if ($applied->isNegative() || $consumed->isNegative() || ($applied->isZero() && $consumed->isPositive())) {
            throw ValidationException::withMessages(['allocations' => __('payment_entry.allocation_error')]);
        }
        if ($applied->isPositive() && $consumed->isZero()) {
            throw ValidationException::withMessages(['allocations' => __('money.payment_amount_required')]);
        }

        return [$applied, $consumed];
    }

    /** An empty payment can be filled by the shortcut. A mistyped amount must remain editable. */
    private function applyRemaining(int $index, ?string $currency, ?BigDecimal $remaining, string $baseCurrency): void
    {
        if ($currency !== $this->currency_code || $remaining === null || ! $remaining->isPositive()) {
            $this->addError('allocations', __('refinement.source_line_not_found'));

            return;
        }
        if ($currency === $baseCurrency) {
            $this->exchange_rate = '1.0000000000';
        }
        $this->validate([
            'amount' => ['nullable', 'string', 'regex:/^\d{1,12}(?:\.\d{1,6})?$/D'],
            'exchange_rate' => ['nullable', 'string', 'regex:/^\d{1,12}(?:\.\d{1,10})?$/D'],
            ...$this->allocationRules(),
        ]);
        $this->allocations[$index]['outstanding'] = (string) $remaining;
        $this->allocations[$index]['allocated_amount'] = (string) $remaining;
        $this->allocations[$index]['document_currency_code'] = $currency;
        $this->recalculateAllocations();
        if (trim($this->amount) === '' || BigDecimal::of($this->amount)->isLessThan($this->allocatedTotal)) {
            $this->amount = $this->allocatedTotal;
            $this->amountClearedForCurrency = false;
            $this->recalculateAllocations();
        }
    }

    public function recalculateAllocations(): void
    {
        $this->validate([
            'exchange_rate' => ['nullable', 'string', 'regex:/^\d+(?:\.\d{1,10})?$/D'],
            ...$this->allocationRules(),
        ]);
        $this->calculatePaymentPreview();
    }

    private function calculatePaymentPreview(): void
    {
        $amount = trim($this->amount);
        $preview = self::ALLOCATION_PREVIEW->calculate(
            preg_match('/^\d+(?:\.\d{1,6})?$/D', $amount) && BigDecimal::of($amount)->isPositive() ? $amount : '0.00',
            trim($this->exchange_rate),
            $this->allocations,
            $this->currency_code
        );
        $this->allocations = $preview['allocations'];
        $this->allocatedTotal = $preview['allocated'];
        $this->unallocatedAmount = $preview['unallocated'];
    }

    /** @return Builder<OpeningTradeItem> */
    private function openingDocuments(): Builder
    {
        $receipt = self::ALLOCATION_PREVIEW === PaymentAllocationPreview::Receipt;

        return OpeningTradeItem::where('company_id', $this->pageCompanyId)
            ->where('side', $receipt ? OpeningTradeItem::SIDE_CUSTOMER : OpeningTradeItem::SIDE_VENDOR)
            ->where($receipt ? 'customer_id' : 'vendor_id', $this->paymentPartyId())
            ->whereIn('currency_code', CompanyCurrency::where('company_id', $this->pageCompanyId)->where('enabled', true)->select('currency_code'))
            ->where('status', OpeningTradeItem::STATUS_POSTED);
    }

    /** @return list<int> Stable control indexes in fresh settlement order. */
    private function reloadStandaloneRows(string $field, ?PaymentBookPreview $book = null): array
    {
        $this->authorizeBalanceShortcut();
        $previous = $this->allocations;
        $key = static fn (array $row): string => isset($row['opening_trade_item_id'])
            ? 'opening:'.$row['opening_trade_item_id'] : 'document:'.$row[$field];
        $positions = [];
        foreach ($previous as $index => $row) {
            $positions[$key($row)] = $index;
            $previous[$index]['outstanding'] = '0';
        }

        $this->readOpenRows($book);
        $order = [];
        foreach ($this->allocations as $fresh) {
            // A reversed payment can reopen an older bill. Keep the typed split in its
            // existing control, but let Auto allocate use the same priority as a new form.
            $index = $positions[$key($fresh)] ?? count($previous);
            $previous[$index] = array_replace($fresh, array_intersect_key(
                $previous[$index] ?? [], ['allocated_amount' => true, 'payment_currency_amount' => true]
            ));
            $order[] = $index;
        }
        $this->allocations = $previous;
        $this->paymentSourceRead = true;

        return $order;
    }

    private function availableBalance(string $field): BigDecimal
    {
        $this->reloadStandaloneRows($field);
        $total = BigDecimal::zero();
        foreach ($this->allocations as $row) {
            if ($row['document_currency_code'] === $this->currency_code) {
                $total = $total->plus($row['outstanding']);
            }
        }

        return $total;
    }

    private function allocatePayment(string $field, ?int $source): void
    {
        if ($source !== null) {
            $this->reapplySourceAllocation();
            $this->recalculateAllocations();

            return;
        }

        $this->validate([
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'regex:/^\d{1,14}(?:\.\d{1,6})?$/D'],
            'exchange_rate' => ['required', 'string', 'regex:/^\d{1,10}(?:\.\d{1,10})?$/D'],
            ...$this->allocationRules(),
        ]);
        try {
            $rate = MoneyValues::rate($this->exchange_rate, $this->currency_code, app(CompanyContext::class)->company()->base_currency_code);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['exchange_rate' => __('payment_entry.rate_error')]);
        }
        try {
            $amount = MoneyValues::amount($this->amount, $this->currency_code);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => __('payment_entry.amount_error')]);
        }

        $book = new PaymentBookPreview($this->pageCompanyId, self::ALLOCATION_PREVIEW);
        $order = $this->reloadStandaloneRows($field, $book);
        // The refreshed documents reset FX. Keep the manual split accurate if Auto is rejected.
        $this->calculatePaymentPreview();
        $next = $this->allocations;
        $remaining = $amount;
        $sameCurrencyTotal = BigDecimal::zero();
        foreach ($next as $index => $row) {
            [$applied, $paid] = $this->allocationAmounts($row);
            if ($applied->isGreaterThan($row['outstanding'])) {
                throw ValidationException::withMessages(['allocations' => __('money.allocation_above_due')]);
            }
            $sameCurrency = $row['document_currency_code'] === $this->currency_code;
            if ($applied->isPositive()) {
                try {
                    MoneyValues::amount($applied, $row['document_currency_code']);
                    if (! $sameCurrency) {
                        MoneyValues::amount($paid, $this->currency_code);
                    }
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages(['allocations' => __('payment_entry.allocation_error')]);
                }
            }
            if ($sameCurrency) {
                $sameCurrencyTotal = $sameCurrencyTotal->plus($applied);
                $next[$index]['allocated_amount'] = '0.00';
            } else {
                // The user chose both parts of this conversion. Only the remaining cash can be assigned.
                $remaining = $remaining->minus($paid);
            }
        }
        if ($sameCurrencyTotal->isGreaterThan($remaining)) {
            throw ValidationException::withMessages(['allocations' => __('money.allocation_above_payment')]);
        }
        foreach ($order as $index) {
            $row = $next[$index];
            if ($row['document_currency_code'] === $this->currency_code && $remaining->isPositive()) {
                $applied = BigDecimal::min($remaining, $row['outstanding']);
                $next[$index]['allocated_amount'] = (string) $applied;
                $remaining = $remaining->minus($applied);
            }
        }
        [$allocations] = $this->paymentSplit($next, $field);
        if (! self::ALLOCATION_PREVIEW->canSettle($allocations, $remaining, $rate)) {
            throw ValidationException::withMessages(['exchange_rate' => __('payment_entry.rate_too_small')]);
        }
        if (! $book->canApply($next)) {
            throw ValidationException::withMessages(['allocations' => __('payment_entry.relief_too_small')]);
        }
        $this->allocations = $next;
        $this->calculatePaymentPreview();
    }

    /**
     * Construct the same typed request for automatic allocation and saving.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{list<array<string, mixed>>, BigDecimal}
     */
    private function paymentSplit(array $rows, string $field): array
    {
        $allocations = [];
        $total = BigDecimal::zero();
        $mixed = false;
        foreach ($rows as $index => $row) {
            [$amount, $paid] = $this->allocationAmounts($row);
            if (! $amount->isPositive()) {
                continue;
            }
            if ($amount->isGreaterThan($row['outstanding'])) {
                $key = $field === 'purchase_id' ? 'purchasing.application_exceeds_available' : 'money.allocation_above_due';
                // A closed document invalidates the split. An open one can be corrected in its row.
                $target = BigDecimal::of($row['outstanding'])->isPositive() ? "allocations.$index.allocated_amount" : 'allocations';
                throw ValidationException::withMessages([$target => __($key)]);
            }
            if ($issue = $this->laterDocumentIssue($row)) {
                throw ValidationException::withMessages(['payment_date' => $issue]);
            }
            $opening = ! empty($row['is_opening']);
            $target = $opening ? 'opening_trade_item_id' : $field;
            $entry = [
                'kind' => $opening ? 'opening_trade_item' : ($field === 'purchase_id' ? 'purchase' : 'sales_invoice'),
                $target => (int) $row[$target],
                'allocated_amount' => (string) $amount,
            ];
            if ($row['document_currency_code'] !== $this->currency_code) {
                $mixed = true;
                $entry['payment_currency_amount'] = (string) $paid;
            }
            $allocations[] = $entry;
            $total = $total->plus($paid);
        }
        if ($mixed) {
            foreach ($allocations as &$allocation) {
                $allocation['payment_currency_amount'] ??= $allocation['allocated_amount'];
            }
            unset($allocation);
        }

        return [$allocations, $total];
    }

    /** Recheck every visible due together. Keep both editable amounts even when a row has closed. */
    private function refreshManualBalances(string $field): void
    {
        $ids = array_filter(array_column($this->allocations, $field));
        $openingIds = array_filter(array_column($this->allocations, 'opening_trade_item_id'));
        $documents = $this->allocationBalances($this->allocationDocuments()->whereKey($ids)->get());
        $opening = $openingIds === [] ? [] : OpeningTradeItem::calculateOutstandingBatch(
            $this->openingDocuments()->whereKey($openingIds)->get()
        );

        foreach ($this->allocations as $index => $row) {
            $due = $row['is_opening']
                ? ($opening[$row['opening_trade_item_id']] ?? null)
                : ($documents[$row[$field]] ?? null);
            // A posted return can leave a signed credit. No more cash can be applied to that bill.
            $this->allocations[$index]['outstanding'] = $due?->isPositive() ? (string) $due : '0';
        }
        $this->paymentSourceRead = true;
    }

    /**
     * Run after render authorization, never before the posting action resolves a retry.
     * Reuse a fresh load. Automatic previews need just one document, manual previews can span many.
     */
    private function preparePaymentPreview(string $field, ?int $source): bool
    {
        if ($source === null) {
            // Keep the entered split intact after a rejected shortcut, without displaying stale dues.
            if ($this->getErrorBag()->has('allocations')) {
                return false;
            }
            if (! $this->paymentSourceRead && $this->money_account_id !== null && $this->allocations !== []) {
                $this->refreshManualBalances($field);
            }

            return true;
        }

        $this->paymentPreviewInputs = [
            ['amount', $this->amount],
            ['money_account_id', (string) $this->money_account_id],
            ['exchange_rate', $this->exchange_rate],
            ['payment_date', $this->payment_date],
        ];
        $index = collect($this->allocations)->search(fn ($row) => ($row[$field] ?? null) === $source);
        if ($index === false) {
            return false;
        }

        $automatic = $this->allocations[$index]['document_currency_code'] === $this->currency_code;
        if (! $automatic) {
            foreach ($this->allocations as $i => $row) {
                $this->paymentPreviewInputs[] = ["allocations.$i.allocated_amount", (string) $row['allocated_amount']];
                if ($row['document_currency_code'] !== $this->currency_code) {
                    $this->paymentPreviewInputs[] = ["allocations.$i.payment_currency_amount", (string) ($row['payment_currency_amount'] ?? '')];
                }
            }
        }

        if (! $automatic && ! $this->paymentSourceRead) {
            $this->refreshManualBalances($field);
        }
        $previous = BigDecimal::of($this->allocations[$index]['outstanding']);
        if ($this->paymentSourceRead) {
            return $previous->isPositive();
        }
        $due = $this->allocationDocuments()->find($source)?->calculateOutstanding();
        if ($due === null || ! $due->isPositive()) {
            // Do not turn a closed source into an advance, or erase a retry payload.
            return false;
        }
        if (! $due->isEqualTo($previous)) {
            $this->allocations[$index]['outstanding'] = (string) $due;
            if ($automatic) {
                $this->reapplySourceAllocation();
                if (preg_match('/^(?:\s*|\d+(?:\.\d{1,10})?)$/D', $this->exchange_rate)) {
                    $this->calculatePaymentPreview();
                }
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $row */
    private function laterDocumentIssue(array $row): ?string
    {
        $date = $row['invoice_date'] ?? $row['purchase_date'];

        return $this->payment_date < $date ? __('payment_entry.later_document', ['date' => $date]) : null;
    }

    /** @return array{previewValid: bool, paymentDateIssue: ?string} */
    private function previewState(bool $open, ?int $source, bool $accountEligible): array
    {
        $unavailable = ['previewValid' => false, 'paymentDateIssue' => null];
        if (! $open || ($source !== null && ! $accountEligible)) {
            return $unavailable;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $this->payment_date, $day)
            || ! checkdate((int) $day[2], (int) $day[3], (int) $day[1])) {
            return ['previewValid' => false, 'paymentDateIssue' => __('payment_entry.check_date')];
        }
        if ($source !== null && ($this->getErrorBag()->hasAny(['amount', 'allocations', 'allocations.*', 'exchange_rate', 'money_account_id'])
            || ! preg_match('/^\d+(?:\.\d{1,6})?$/D', $this->amount) || ! BigDecimal::of($this->amount)->isPositive()
            || ! preg_match('/^\d+(?:\.\d{1,10})?$/D', $this->exchange_rate) || ! BigDecimal::of($this->exchange_rate)->isPositive()
            || BigDecimal::of($this->unallocatedAmount)->isNegative())) {
            return $unavailable;
        }

        try {
            foreach ($this->allocations as $row) {
                [$applied] = $this->allocationAmounts($row);
                if ($applied->isGreaterThan($row['outstanding'])) {
                    return $unavailable;
                }
                if ($applied->isPositive() && ($issue = $this->laterDocumentIssue($row))) {
                    return ['previewValid' => false, 'paymentDateIssue' => $issue];
                }
            }
        } catch (NumberFormatException|ValidationException) {
            // A half-entered pair is editable, but cannot support a settlement preview.
            return $unavailable;
        }

        return ['previewValid' => true, 'paymentDateIssue' => null];
    }

    /** Return true when the existing draft rows still apply to this account. */
    private function applyPaymentAccount(MoneyAccount $account, string $field, ?int $source): bool
    {
        $sameCurrency = $this->currency_code === $account->currency_code;
        if (! $sameCurrency) {
            $this->amountClearedForCurrency = $this->amountClearedForCurrency || ! in_array(trim($this->amount), ['', '0.00'], true);
            $this->amount = '';
        }
        $this->currency_code = $account->currency_code;
        if (! $this->unsupportedMethod) {
            $this->payment_method = $account->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
        }
        // An account switch always requires a fresh foreign rate, even within one currency.
        $this->exchange_rate = $this->currency_code === app(CompanyContext::class)->company()->base_currency_code ? '1.0000000000' : '';

        if (! $sameCurrency || $this->allocations === []) {
            return false;
        }

        // Automatic allocations must use today's open amount, including payments
        // or reversals made elsewhere. Reloading manual rows would lose both inputs.
        if ($source !== null) {
            $document = collect($this->allocations)->firstWhere($field, '===', $source);
            if ($document === null || $document['document_currency_code'] === $this->currency_code) {
                return false;
            }
        }

        $this->recalculateAllocations();
        $this->requireLinkedDocument($field, $source, refreshManual: true);

        return true;
    }

    private function requireLinkedDocument(string $field, ?int $source, bool $refreshManual = false): void
    {
        if ($source === null) {
            return;
        }

        foreach ($this->allocations as $index => $row) {
            if (($row[$field] ?? null) !== $source) {
                continue;
            }

            // Refresh the preview only. The posting action checks a newly
            // submitted advance under lock, after resolving any previous result.
            if ($refreshManual && $row['document_currency_code'] !== $this->currency_code) {
                $this->refreshManualBalances($field);
                if (! BigDecimal::of($this->allocations[$index]['outstanding'])->isPositive()) {
                    break;
                }
            }

            return;
        }

        throw ValidationException::withMessages(['allocations' => __('money.payment_source_closed')]);
    }

    private function fillLinkedBalance(string $field, int $source, BigDecimal $remaining, Closure $reload): void
    {
        // Settlement can remove the row and a later reversal can reopen it.
        if (! in_array($source, array_column($this->allocations, $field), true)) {
            $reload();
            $this->requireLinkedDocument($field, $source);
        }

        $this->amount = SalesMoneyFormatter::formatMoneyInput($remaining);
        $this->paymentSourceRead = true;
        foreach ($this->allocations as $index => $row) {
            if ($row[$field] === $source) {
                $this->allocations[$index]['outstanding'] = (string) $remaining;
                $this->allocations[$index]['allocated_amount'] = (string) $remaining;
            } else {
                $this->allocations[$index]['allocated_amount'] = '0.00';
            }
        }
        $this->resetValidation('allocations');
        $this->recalculateAllocations();
    }

    public function updatedPaymentDate(): void
    {
        $this->resetValidation('payment_date');
    }

    public function updatedExchangeRate(): void
    {
        $this->recalculateAllocations();
    }

    public function updatedAllocations(): void
    {
        // A linked draft edit can reach the server with another action before blur.
        if ($this->paymentPreviewInputs !== []) {
            $this->recalculateAllocations();
        }
    }

    /** Only a linked payment in the document's currency has an automatic allocation. */
    private function allocateLinkedAmount(string $field, ?int $source): void
    {
        if ($source === null) {
            return;
        }
        $document = collect($this->allocations)->firstWhere($field, '===', $source);
        if (($document['document_currency_code'] ?? null) !== $this->currency_code) {
            // In two currencies the merchant supplies both parts of every
            // allocation. Recalculating the preview must not erase those edits.
            return;
        }

        $amount = trim($this->amount);
        $valid = preg_match('/^\d+(?:\.\d{1,6})?$/D', $amount) === 1 && BigDecimal::of($amount)->isPositive();
        foreach ($this->allocations as $index => $row) {
            $this->allocations[$index]['allocated_amount'] = $valid && $row[$field] === $source
                ? (string) BigDecimal::min($amount, $row['outstanding'])
                : '0.00';
        }
    }

    public function updatedAmount(): void
    {
        if ($this->amount !== '') {
            $this->amountClearedForCurrency = false;
        }
        $this->reapplySourceAllocation();
        $this->recalculateAllocations();
    }
}
