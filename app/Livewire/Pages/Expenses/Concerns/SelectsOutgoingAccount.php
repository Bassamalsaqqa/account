<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Expenses\Concerns;

use App\Models\MoneyAccount;
use App\Services\Phase7\Phase7SettlementAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

trait SelectsOutgoingAccount
{
    private ?string $priorCurrency = null;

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

    public function hydrateSelectsOutgoingAccount(): void
    {
        $this->priorCurrency = $this->currencyCode;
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
        $this->resetValidation(['moneyAccountId', 'drawnMoneyAccountId', 'checkNumber', 'dueDate', 'paymentMethod']);
    }

    // A suggestion made in this very request has not been displayed yet.
    private function requireReviewedAccount(): void
    {
        if ($this->suggestedAccount) {
            $field = $this->paymentMethod === 'check' ? 'drawnMoneyAccountId' : 'moneyAccountId';
            throw ValidationException::withMessages([$field => __('expenses.review_payment')]);
        }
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
            'dueDate' => __('money.due_date'),
        ];
    }
}
