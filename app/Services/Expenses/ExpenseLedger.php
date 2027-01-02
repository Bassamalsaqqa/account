<?php

declare(strict_types=1);

namespace App\Services\Expenses;

use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class ExpenseLedger
{
    /** @return Builder<LedgerAccount> */
    public function eligibleAccounts(int $companyId): Builder
    {
        $parent = LedgerAccount::where('company_id', $companyId)
            ->where('system_key', 'operating_expense_parent')->where('active', true);

        return LedgerAccount::where('company_id', $companyId)
            ->where('account_type', 'expense')
            ->where('normal_balance', 'debit')->where('is_control', false)->where('active', true)
            ->whereIn('parent_id', $parent->select('id'));
    }

    public function validate(LedgerAccount $ledger, bool $new = false): void
    {
        $parent = LedgerAccount::where('company_id', $ledger->company_id)->where('system_key', 'operating_expense_parent')->firstOrFail();
        if ($ledger->account_type !== 'expense' || $ledger->normal_balance !== 'debit' || $ledger->is_control
            || (int) $ledger->parent_id !== (int) $parent->id || ($new && (! $ledger->active || ! $parent->active))) {
            throw new InvalidArgumentException('Category requires a debit-normal operating Expense child ledger.');
        }
    }
}
