<?php

declare(strict_types=1);

namespace App\Domain\Money\Queries;

use App\Models\Company;
use App\Models\MoneyAccount;
use App\Services\Money\MoneyLedgerMetadata;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

trait ReadsMoneyAccounts
{
    /**
     * @param  list<string>  $types
     * @return Collection<int, MoneyAccount>
     */
    private function accountsForTypes(Company $company, array $types): Collection
    {
        $accounts = MoneyAccount::withTrashed()->where('company_id', $company->id)->whereIn('account_type', $types)
            ->with('ledgerAccount.parent')->orderBy('sort_order')->orderBy('id')->get();
        $this->assertLedgerProvenance($company, $accounts);

        return $accounts;
    }

    /** @param Collection<int, MoneyAccount> $accounts */
    private function assertLedgerProvenance(Company $company, Collection $accounts): void
    {
        foreach ($accounts as $account) {
            $ledger = $account->ledgerAccount;
            $parent = $ledger?->parent;
            $expectedParent = $account->account_type === 'cash' ? 'cash_control' : 'bank_control';
            if ($ledger === null || (int) $ledger->company_id !== (int) $company->id || $ledger->is_control
                || $ledger->account_type !== 'asset' || $ledger->normal_balance !== 'debit'
                || $parent === null || (int) $parent->company_id !== (int) $company->id
                || ! $parent->is_control || $parent->system_key !== $expectedParent || $parent->account_type !== 'asset' || $parent->normal_balance !== 'debit') {
                throw new InvalidArgumentException('Invalid money account ledger provenance.');
            }
        }
    }

    /**
     * @param  Collection<int, MoneyAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function balanceRows(Company $company, Collection $accounts, ?string $asOf = null): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }
        $query = DB::table('posting_lines as l')->join('posting_batches as b', 'b.id', '=', 'l.posting_batch_id')
            ->join('money_accounts as m', 'm.ledger_account_id', '=', 'l.ledger_account_id')->where('m.company_id', $company->id)
            ->where('l.company_id', $company->id)->where('b.company_id', $company->id)
            ->whereIn('l.ledger_account_id', $accounts->pluck('ledger_account_id'));
        if ($asOf !== null) {
            $query->where('b.posting_date', '<=', $asOf);
        }
        // Keep foreign and missing metadata separate, including same-batch base residuals.
        $currencyTotals = $query
            ->selectRaw('l.ledger_account_id, l.transaction_currency_code, SUM(l.debit_base-l.credit_base) AS base_balance')
            ->selectRaw('SUM('.str_replace('?', 'm.currency_code', MoneyLedgerMetadata::unknownExpression()).') AS unknown_count')
            ->selectRaw('SUM(CASE WHEN l.debit_base > 0 THEN l.transaction_amount ELSE -l.transaction_amount END) AS currency_balance')
            ->groupBy('l.ledger_account_id', 'l.transaction_currency_code')->get()->groupBy('ledger_account_id');
        $rows = [];
        // Keep the cash-first order for current balances and the book order for the day.
        foreach ($accounts->sortBy(fn (MoneyAccount $account) => $account->account_type === 'cash' ? 0 : 1) as $account) {
            $base = BigDecimal::zero()->toScale(6);
            $known = true;
            $currency = BigDecimal::zero();
            $hasForeignMetadata = false;
            foreach ($currencyTotals->get($account->ledger_account_id, collect()) as $group) {
                $base = $base->plus((string) $group->base_balance);
                $known = $known && (int) $group->unknown_count === 0;
                if ($group->transaction_currency_code !== $account->currency_code) {
                    $hasForeignMetadata = $hasForeignMetadata || $group->transaction_currency_code !== null;
                } elseif ($group->currency_balance !== null) {
                    $currency = $currency->plus((string) $group->currency_balance);
                }
            }
            $available = $known && ! $hasForeignMetadata;
            // A base-currency account's base ledger balance is its native balance even for old base-only opening entries.
            if ($account->currency_code === $company->base_currency_code && ! $hasForeignMetadata) {
                $currency = $base;
                $available = true;
            }
            $rows[] = [
                'public_id' => $account->public_id, 'name' => $account->displayName(), 'account_type' => $account->account_type,
                'currency_code' => $account->currency_code, 'base_currency_code' => $company->base_currency_code,
                'balance_base' => (string) $base, 'balance_currency' => $available ? (string) $currency->toScale(6) : null,
                'currency_balance_available' => $available,
                'is_active' => $account->is_active && ! $account->trashed(),
                'bank_name' => $account->bank_name,
            ];
        }

        return $rows;
    }
}
