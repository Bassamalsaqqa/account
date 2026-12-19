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

    /** Return true when the existing draft rows still apply to this account. */
    private function applyPaymentAccount(MoneyAccount $account): bool
    {
        $sameCurrency = $this->currency_code === $account->currency_code;
        if (! $sameCurrency) {
            $this->amountClearedForCurrency = ! in_array(trim($this->amount), ['', '0.00'], true);
            $this->amount = '';
        }
        $this->currency_code = $account->currency_code;
        $this->payment_method = $account->account_type === MoneyAccount::TYPE_BANK ? 'bank_transfer' : 'cash';
        // An account switch always requires a fresh foreign rate, even within one currency.
        $this->exchange_rate = $this->currency_code === app(CompanyContext::class)->company()->base_currency_code ? '1.0000000000' : '';

        if (! $sameCurrency || $this->allocations === []) {
            return false;
        }

        // Reloading every document would silently discard a merchant's partial
        // allocations. Reprice only the preview. Posting rechecks the live debt.
        $this->reapplySourceAllocation();
        $this->recalculateAllocations();

        return true;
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
