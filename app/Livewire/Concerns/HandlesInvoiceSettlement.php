<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Sales\ImmediateSettlementPreview;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait HandlesInvoiceSettlement
{
    #[Locked]
    public bool $automaticPaymentAmount = false;

    public string $cashExcess = '';

    /** @var array<string, mixed> */
    public array $settlement = ['mode' => 'unpaid', 'payment_method' => 'cash', 'money_account_id' => '',
        'amount' => '', 'exchange_rate' => '', 'invoice_amount' => '', 'payment_currency_amount' => '',
        'payment_date' => '', 'currency_code' => '', 'check_number' => '', 'bank_name' => '', 'drawer' => '', 'due_date' => ''];

    #[Locked]
    public bool $settlementPreview = false;

    #[Locked]
    public ?string $prospectiveRemainingBalance = null;

    #[Locked]
    public ?string $prospectiveRemainingExact = null;

    #[Locked]
    public ?string $prospectiveBalanceError = null;

    #[Locked]
    public ?string $prospectiveBalanceErrorField = null;

    private bool $editingPaymentAmount = false;

    private bool $editingPaymentAccount = false;

    private bool $editingCheckCurrency = false;

    public function updatingSettlement(mixed $value, ?string $key = null): void
    {
        // Livewire assigns the whole batch before any updated* callbacks. A
        // customer or mode callback must not replace cash entered in that batch.
        if ($key === 'money_account_id' || $key === null) {
            $this->editingPaymentAccount = true;
            $this->defaultSettlementAccountId = null;
        }
        if ($key === 'currency_code' || $key === null) {
            $this->editingCheckCurrency = true;
        }
        if ($key === 'amount' || $key === null) {
            $this->editingPaymentAmount = true;
            $this->automaticPaymentAmount = false;
        }
    }

    private function settlementChanged(string $property): void
    {
        $this->cashExcess = '';
        $this->resetErrorBag('cashExcess');
        $this->syncSettlementDefaults($property);
        $this->recalculateSettlementPreview();
    }

    private function syncPaymentToTotal(string $previous): void
    {
        if ($previous !== $this->previewGrandTotal) {
            $this->cashExcess = '';
            $this->resetErrorBag('cashExcess');
        }
        if ($this->automaticPaymentAmount && ($this->settlement['mode'] ?? null) === 'full'
            && $this->settlementPaymentCurrency() === $this->currency_code) {
            $this->settlement['amount'] = $this->previewGrandTotal;
        }
    }

    private function recalculateSettlementPreview(): void
    {
        if (! $this->documentTotalsValid || ($this->settlement['mode'] ?? 'unpaid') !== 'partial') {
            $this->prospectiveRemainingBalance = null;
            $this->prospectiveRemainingExact = null;
            $this->prospectiveBalanceError = null;
            $this->prospectiveBalanceErrorField = null;

            return;
        }

        $company = app(CompanyContext::class)->company();
        $paymentCurrency = $this->settlementPaymentCurrency();
        $preview = app(ImmediateSettlementPreview::class)->calculate(
            grandTotal: $this->previewGrandTotal,
            documentCurrency: $this->currency_code ?: $company->base_currency_code,
            settlement: $this->settlement,
            paymentCurrency: $paymentCurrency,
            baseCurrency: $company->base_currency_code,
        );

        $this->prospectiveRemainingBalance = $preview['remaining_balance'];
        $this->prospectiveRemainingExact = $preview['remaining_exact'];
        $this->prospectiveBalanceError = $preview['error'];
        $this->prospectiveBalanceErrorField = $preview['error_field'];

        // Typing advice stays inline. The form error bag moves focus on submission.
        $this->resetErrorBag(['settlement.amount', 'settlement.invoice_amount', 'settlement.payment_currency_amount', 'settlement.exchange_rate']);
    }

    #[Locked]
    public ?int $defaultSettlementAccountId = null;

    #[Locked]
    public string $previousSettlementCurrency = '';

    public function settlementPaymentCurrency(): string
    {
        $company = app(CompanyContext::class)->company();
        if (($this->settlement['payment_method'] ?? null) === 'check') {
            return ! empty($this->settlement['currency_code'])
                ? $this->settlement['currency_code']
                : ($this->currency_code ?: $company->base_currency_code);
        }

        $accountId = $this->settlement['money_account_id'] ?? null;
        if (! empty($accountId)) {
            $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId)->find($accountId);
            if ($account !== null && ! empty($account->currency_code)) {
                return $account->currency_code;
            }
        }

        return $this->currency_code ?: $company->base_currency_code;
    }

    private function syncSettlementDefaults(?string $changedProperty = null): void
    {
        foreach (['sales.invoice.post', 'money.receipt.create', 'money.receipt.allocate'] as $permission) {
            if (! auth()->user()->hasPermissionTo($permission)) {
                return;
            }
        }
        $company = app(CompanyContext::class)->company();
        $initial = $this->previousSettlementCurrency === '';
        if ($initial) {
            $this->settlement['payment_date'] = Carbon::now($company->timezone)->toDateString();
            $this->settlement['due_date'] = $this->settlement['payment_date'];
        }
        $preferredCurrency = $this->currency_code ?: $company->base_currency_code;
        $method = $this->settlement['payment_method'] ?? 'cash';
        if ($method === 'check') {
            $this->settlement['money_account_id'] = '';
            if (! $this->editingCheckCurrency && ($initial || $changedProperty === 'settlement.payment_method' || $changedProperty === 'currency_code')) {
                $this->settlement['currency_code'] = $preferredCurrency;
            }
        } else {
            $automatic = (int) ($this->settlement['money_account_id'] ?? 0) === ($this->defaultSettlementAccountId ?? 0);
            if (! $this->editingPaymentAccount && ($initial || $changedProperty === 'settlement.payment_method' || ($changedProperty === 'currency_code' && $automatic))) {
                $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, $method === 'bank_transfer' ? 'bank' : 'cash')
                    ->reorder()->orderByRaw('currency_code = ? desc', [$preferredCurrency])
                    ->orderByRaw('currency_code = ? desc', [$company->base_currency_code])
                    ->orderBy('sort_order')->orderBy('id')->first();
                $this->settlement['money_account_id'] = $account === null ? '' : (string) $account->id;
                $this->defaultSettlementAccountId = $account?->id;
            } elseif ($changedProperty === 'settlement.money_account_id') {
                $this->defaultSettlementAccountId = null;
            }
        }
        $currency = $this->settlementPaymentCurrency();
        if ($changedProperty === 'currency_code') {
            $this->settlement['invoice_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($changedProperty === 'settlement.mode' && $this->automaticPaymentAmount && ($this->settlement['mode'] ?? null) !== 'full') {
            $this->settlement['amount'] = '';
            $this->automaticPaymentAmount = false;
        }
        if ($currency === $company->base_currency_code) {
            $this->settlement['exchange_rate'] = '1.0000000000';
        } elseif ($currency !== $this->previousSettlementCurrency) {
            $this->settlement['exchange_rate'] = '';
        }
        if (! $initial && $currency !== $this->previousSettlementCurrency) {
            // Never reinterpret a previously entered amount in another currency.
            $this->automaticPaymentAmount = false;
            $this->settlement['amount'] = '';
            $this->settlement['invoice_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($currency === $this->currency_code) {
            $this->settlement['payment_currency_amount'] = '';
            if (! $this->editingPaymentAmount && ($this->settlement['mode'] ?? 'unpaid') === 'full' && $this->settlement['amount'] === '' && ($initial || in_array($changedProperty, ['currency_code', 'settlement.mode', 'settlement.payment_method'], true) || ($changedProperty === 'settlement.money_account_id' && $this->settlement['money_account_id'] !== ''))) {
                $this->automaticPaymentAmount = true;
                $this->settlement['amount'] = $this->documentTotalsValid ? $this->previewGrandTotal : '';
            }
        }
        $this->previousSettlementCurrency = $currency;
    }

    private function settlementDigest(): string
    {
        $intent = $this->cashExcess === '' ? $this->settlement : [$this->settlement, $this->cashExcess];

        return hash('sha256', $this->computePayloadDigest().'|'.json_encode($intent, JSON_THROW_ON_ERROR));
    }

    /** Normalize UI references only; monetary strings are validated by the canonical command.
     * @return array<string, mixed>
     */
    private function settlementChoice(string $savedTotal, string $savedCurrency): array
    {
        $this->validate(['settlement.mode' => ['required', 'in:unpaid,full,partial']]);
        if ($this->settlement['mode'] === 'unpaid') {
            return ['mode' => 'unpaid'];
        }

        $company = app(CompanyContext::class)->company();
        $paymentCurrency = $this->settlementPaymentCurrency();
        if ($paymentCurrency === $company->base_currency_code) {
            $this->settlement['exchange_rate'] = '1.0000000000';
        }

        $check = ($this->settlement['payment_method'] ?? null) === 'check';
        $rules = [
            'settlement.payment_method' => ['required', 'in:cash,bank_transfer,check'],
            'settlement.payment_date' => ['required', 'string', 'date'],
            'settlement.amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/D'],
            'settlement.exchange_rate' => ['required', 'string', 'regex:/^\d+(\.\d{1,10})?$/'],
        ];

        if ($this->settlement['mode'] === 'partial' && $paymentCurrency === $savedCurrency) {
            $this->settlement['invoice_amount'] = $this->settlement['amount'];
        }
        if ($this->settlement['mode'] === 'partial') {
            $rules['settlement.invoice_amount'] = ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'];
        }

        $isCrossCurrency = $paymentCurrency !== $savedCurrency;
        if ($isCrossCurrency) {
            $rules['settlement.payment_currency_amount'] = ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'];
        } else {
            $this->settlement['payment_currency_amount'] = '';
        }

        if ($check) {
            $rules += [
                'settlement.currency_code' => ['required', 'string', 'size:3'],
                'settlement.check_number' => ['required', 'string', 'max:100'],
                'settlement.bank_name' => ['required', 'string', 'max:200'],
                'settlement.drawer' => ['nullable', 'string', 'max:200'],
                'settlement.due_date' => ['required', 'date'],
            ];
        } else {
            $rules['settlement.money_account_id'] = ['required', 'integer', 'min:1'];
        }

        $this->validate($rules, [], collect(array_keys($rules))->mapWithKeys(fn ($key) => [$key => __('fin1.'.str_replace('settlement.', '', $key))])->all());

        if (! $isCrossCurrency && $this->settlement['mode'] === 'full'
            && BigDecimal::of($this->settlement['amount'])->isLessThan($savedTotal)) {
            throw ValidationException::withMessages(['settlement.amount' => __('fin1.full_payment_short')]);
        }

        $choice = array_intersect_key($this->settlement, array_flip(['mode', 'payment_method', 'amount', 'exchange_rate']));
        // The canonical receipt records only money kept. A cash decision is
        // meaningful only for the just-saved invoice and the current account.
        if (app(ImmediateSettlementPreview::class)->cashExcess($savedTotal, $savedCurrency, $this->settlement, $paymentCurrency) !== null) {
            $this->validate(['cashExcess' => ['required', 'in:change,credit']], [
                'cashExcess.required' => __('sales.choose_excess'),
                'cashExcess.in' => __('sales.choose_excess'),
            ]);
            if ($this->cashExcess === 'change') {
                $choice['amount'] = $savedTotal;
            }
        }
        $choice['payment_date'] = ($this->settlement['payment_date'] ?? '') ?: Carbon::now($company->timezone)->toDateString();
        if ($this->settlement['mode'] === 'partial') {
            $choice['invoice_amount'] = $this->settlement['invoice_amount'];
        }
        if ($isCrossCurrency && ($this->settlement['payment_currency_amount'] ?? '') !== '') {
            $choice['payment_currency_amount'] = $this->settlement['payment_currency_amount'];
        }
        if ($check) {
            $choice += array_intersect_key($this->settlement, array_flip(['currency_code', 'check_number', 'bank_name', 'drawer', 'due_date']));
        } else {
            $choice['money_account_id'] = (int) $this->settlement['money_account_id'];
        }

        return $choice;
    }

    public function legacySettlementDigest(): ?string
    {
        $legacyPayload = $this->computeLegacyPayloadDigest();
        if ($legacyPayload === null || $this->cashExcess !== '') {
            return null;
        }

        return hash('sha256', $legacyPayload.'|'.json_encode($this->settlement, JSON_THROW_ON_ERROR));
    }
}
