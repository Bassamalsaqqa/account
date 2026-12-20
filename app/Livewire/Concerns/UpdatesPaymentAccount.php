<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Models\MoneyAccount;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait UpdatesPaymentAccount
{
    #[Locked]
    public bool $amountClearedForCurrency = false;

    #[Locked]
    public bool $invalidPaymentSource = false;

    public bool $showPartyBalance = false;

    private bool $accountSelected = false;

    private bool $unsupportedMethod = false;

    private bool $partyChanged = false;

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

    private function previewAmount(): string
    {
        $this->validate([
            'exchange_rate' => ['nullable', 'string', 'regex:/^\d+(?:\.\d{1,10})?$/D'],
            ...$this->allocationRules(),
        ]);
        $amount = trim($this->amount);

        return preg_match('/^\d+(?:\.\d{1,6})?$/D', $amount) && BigDecimal::of($amount)->isPositive()
            ? $amount : '0.00';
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
                $due = $this->allocationDocuments()->find($source)?->calculateOutstanding();
                if ($due === null) {
                    break;
                }
                $this->allocations[$index]['outstanding'] = (string) $due;
                if (! $due->isPositive()) {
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

    public function updatedExchangeRate(): void
    {
        $this->recalculateAllocations();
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
