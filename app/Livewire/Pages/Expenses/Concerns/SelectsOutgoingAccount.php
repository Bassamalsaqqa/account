<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Expenses\Concerns;

use App\Models\MoneyAccount;
use App\Services\Phase7\Phase7SettlementAccounts;
use Illuminate\Database\Eloquent\Builder;

trait SelectsOutgoingAccount
{
    private ?string $priorCurrency = null;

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

        // A transfer and an outgoing check can use the same eligible bank.
        $selected = $this->moneyAccountId ?? $this->drawnMoneyAccountId;
        $eligible = $this->settlementAccounts()->pluck('id');
        $accountId = $eligible->containsStrict($selected) ? $selected : $eligible->first();
        $this->moneyAccountId = $check ? null : $accountId;
        $this->drawnMoneyAccountId = $check ? $accountId : null;
        $this->resetValidation(['moneyAccountId', 'drawnMoneyAccountId', 'checkNumber', 'dueDate', 'paymentMethod']);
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
