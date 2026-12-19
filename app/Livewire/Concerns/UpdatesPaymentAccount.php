<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Models\MoneyAccount;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait UpdatesPaymentAccount
{
    #[Locked]
    public bool $amountClearedForCurrency = false;

    /** Return true when the existing draft rows still apply to this account. */
    private function applyPaymentAccount(MoneyAccount $account, string $field, ?int $source): bool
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

            // A blank manual row never reaches the posting service's allocation
            // checks. Do not turn a closed document into an accidental advance.
            $applied = trim((string) $row['allocated_amount']);
            if ($row['document_currency_code'] !== $this->currency_code
                && ($refreshManual || $applied === '' || ! BigDecimal::of($applied)->isPositive())) {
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
