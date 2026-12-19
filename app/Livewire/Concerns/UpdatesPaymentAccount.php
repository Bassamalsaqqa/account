<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Models\MoneyAccount;
use App\Support\Tenancy\CompanyContext;
use Livewire\Attributes\Locked;

trait UpdatesPaymentAccount
{
    #[Locked]
    public bool $amountClearedForCurrency = false;

    private function applyPaymentAccount(MoneyAccount $account): void
    {
        if ($this->currency_code !== $account->currency_code) {
            $this->amountClearedForCurrency = ! in_array(trim($this->amount), ['', '0.00'], true);
            $this->amount = '';
        }
        $this->currency_code = $account->currency_code;
        $this->payment_method = $account->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
        // An account switch always requires a fresh foreign rate, even within one currency.
        $this->exchange_rate = $this->currency_code === app(CompanyContext::class)->company()->base_currency_code ? '1.0000000000' : '';
    }

    public function updatedExchangeRate(): void
    {
        $this->recalculateAllocations();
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
