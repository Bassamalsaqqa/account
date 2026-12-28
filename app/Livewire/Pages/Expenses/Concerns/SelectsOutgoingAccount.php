<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Expenses\Concerns;

use App\Models\MoneyAccount;
use App\Services\Phase7\Phase7SettlementAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Locked;

trait SelectsOutgoingAccount
{
    private ?string $priorCurrency = null;

    private ?int $priorCheckBank = null;

    #[Locked]
    public string $initialDueDate = '';

    #[Locked]
    public bool $checkReviewRequired = false;

    public bool $checkBankConfirmed = false;

    private bool $suggestedAccount = false;

    private bool $choseAccount = false;

    private bool $choseCheckBank = false;

    public function updatingMoneyAccountId(): void
    {
        $this->choseAccount = true;
    }

    public function updatingDrawnMoneyAccountId(): void
    {
        $this->choseCheckBank = true;
    }

    public function mountSelectsOutgoingAccount(): void
    {
        $this->initialDueDate = $this->dueDate;
    }

    public function hydrateSelectsOutgoingAccount(): void
    {
        $this->priorCurrency = $this->currencyCode;
        $this->priorCheckBank = $this->paymentMethod === 'check' ? $this->drawnMoneyAccountId : null;
    }

    /** @return Builder<MoneyAccount> */
    private function settlementAccounts(): Builder
    {
        $type = $this->paymentMethod === 'check' ? 'bank' : $this->paymentMethod;

        return app(Phase7SettlementAccounts::class)->query($this->pageCompanyId, $type)
            ->where('currency_code', $this->currencyCode);
    }

    public function updatedPaymentMethod(): void
    {
        $check = $this->paymentMethod === 'check';
        if ($check) {
            $this->authorizeMoney('money.check.outgoing.manage');
        }

        // All the batch's inputs are present before updated* callbacks run.
        // Explicit choices, even an empty one, take priority over a previous method's bank.
        $explicit = $check ? $this->choseCheckBank : $this->choseAccount;
        $selected = $check ? $this->drawnMoneyAccountId : $this->moneyAccountId;
        if (! $explicit && $selected === null) {
            $selected = $check ? $this->moneyAccountId : $this->drawnMoneyAccountId;
        }
        $eligible = $this->settlementAccounts()->pluck('id');
        $accountId = $eligible->containsStrict($selected) ? $selected : null;
        if ($accountId === null && ! $explicit && ($this->paymentMethod === 'cash' || $eligible->count() === 1)) {
            $accountId = $eligible->first();
            $this->suggestedAccount = $accountId !== null;
        }
        $this->moneyAccountId = $check ? null : $accountId;
        $this->drawnMoneyAccountId = $check ? $accountId : null;
        $this->updatedDrawnMoneyAccountId();
        $this->resetValidation(['moneyAccountId', 'drawnMoneyAccountId', 'checkNumber', 'bankName', 'dueDate', 'paymentMethod']);
    }

    public function updatedDrawnMoneyAccountId(): void
    {
        $bank = $this->paymentMethod === 'check' ? $this->drawnMoneyAccountId : null;
        if ($bank !== null && $bank === $this->priorCheckBank) {
            return;
        }

        // All deferred fields, including a previous confirmation, may arrive with the change.
        // Keep the instrument editable but only accept confirmation in a subsequent request.
        $this->checkBankConfirmed = false;
        $this->checkReviewRequired = $bank !== null && (
            $this->checkNumber !== '' || $this->bankName !== '' || $this->dueDate !== $this->initialDueDate
        );
        $this->resetValidation(['drawnMoneyAccountId', 'checkBankConfirmed']);
    }

    private function requireReviewedAccount(): void
    {
        // Report review and field errors together, before validation can release the form for posting.
        $this->withValidator(fn (Validator $validator) => $validator->after($this->validateAccountReview(...)));
    }

    private function validateAccountReview(Validator $validator): void
    {
        $check = $this->paymentMethod === 'check';
        $errors = $validator->errors();

        // A suggestion in this request has not been displayed yet, even if confirmation was submitted.
        if ($this->suggestedAccount) {
            $errors->add($check ? 'drawnMoneyAccountId' : 'moneyAccountId', __('expenses.review_payment'));
        }

        if ($check && $this->checkReviewRequired && ! $this->checkBankConfirmed) {
            $errors->add('checkBankConfirmed', __('expenses.review_check_bank'));
            if (! $errors->has('drawnMoneyAccountId')) {
                $errors->add('drawnMoneyAccountId', __('expenses.review_check_bank'));
            }
        }
    }

    /** @return array<string, mixed> */
    private function outgoingPaymentRules(): array
    {
        $account = ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $this->pageCompanyId)];

        if ($this->paymentMethod !== 'check') {
            return ['moneyAccountId' => $account];
        }

        return [
            'checkNumber' => 'required|string|max:64',
            'bankName' => 'nullable|string|max:200',
            'dueDate' => 'required|date_format:Y-m-d',
            'drawnMoneyAccountId' => $account,
        ];
    }

    /** @return array<string, string> */
    private function paymentAttributes(): array
    {
        return [
            'currencyCode' => __('expenses.currency'),
            'exchangeRate' => __('validation.attributes.exchange_rate'),
            'paymentMethod' => __('expenses.payment_method'),
            'moneyAccountId' => __('expenses.account'),
            'drawnMoneyAccountId' => __('money.drawn_bank'),
            'checkNumber' => __('money.check_number'),
            'bankName' => __('money.bank_name'),
            'dueDate' => __('money.due_date'),
        ];
    }
}
