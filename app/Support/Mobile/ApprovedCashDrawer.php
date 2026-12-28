<?php

declare(strict_types=1);

namespace App\Support\Mobile;

use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;

final class ApprovedCashDrawer
{
    public static function resolve(Company $company): ?MoneyAccount
    {
        $accountId = CompanyMobileSetting::whereKey($company->id)->value('approved_cash_account_id');
        if ($accountId === null) {
            return null;
        }

        $drawer = MoneyAccount::whereKey($accountId)
            ->where('company_id', $company->id)
            ->where('account_type', MoneyAccount::TYPE_CASH)
            ->where('currency_code', $company->base_currency_code)
            ->where('is_active', true)
            ->with('ledgerAccount')
            ->first();
        $ledger = $drawer?->ledgerAccount;
        if ($ledger === null || (int) $ledger->company_id !== (int) $company->id || ! $ledger->active || empty(trim((string) $ledger->code))) {
            return null;
        }

        return $drawer;
    }

    /** @param  list<array<string, mixed>>  $rows  Authorized MoneyBalanceQuery rows for this company. */
    public static function balance(MoneyAccount $drawer, array $rows): ?BigDecimal
    {
        foreach ($rows as $row) {
            if ($row['public_id'] !== $drawer->public_id) {
                continue;
            }

            if (! ($row['is_active'] ?? false) || ($row['currency_code'] ?? null) !== $drawer->currency_code
                || ! ($row['currency_balance_available'] ?? false) || ! isset($row['balance_currency'])) {
                return null;
            }

            return BigDecimal::of((string) $row['balance_currency']);
        }

        return null;
    }
}
