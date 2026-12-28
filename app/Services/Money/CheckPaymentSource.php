<?php

declare(strict_types=1);

namespace App\Services\Money;

use App\Exceptions\IdempotencyConflictException;
use App\Models\Check;
use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Phase7\Phase7History;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class CheckPaymentSource
{
    /** @param 'expense'|'employee_advance'|'salary_payment' $sourceType */
    public function assertDirectPaymentKeyAvailable(int $companyId, string $sourceType, string $key): void
    {
        // The check holds the caller's key. Its linked source has a derived key.
        $source = Phase7History::SOURCES[$sourceType];
        $table = (new $source)->getTable();
        $issued = Check::query()
            ->join($table, $table.'.check_id', '=', 'checks.id')
            ->where('checks.company_id', $companyId)
            ->where($table.'.company_id', $companyId)
            ->where('checks.idempotency_key', $key)
            ->lockForUpdate()
            ->first(['checks.id']);
        if ($issued !== null) {
            throw new IdempotencyConflictException('Payment key already used with a different payment method.');
        }
    }

    /** @param array<string, mixed> $data */
    public function instrument(int $companyId, User $actor, array $data, string $direction): Check
    {
        $check = app(MoneyEventScope::class)->checkForPayment((int) $data['check_id'], $companyId, $actor, $direction);
        $partyKey = $direction === 'incoming' ? 'customer_id' : 'vendor_id';
        if ((int) $check->getAttribute($partyKey) !== (int) $data[$partyKey]
            || $check->received_issued_date->toDateString() !== $data['payment_date']
            || ! BigDecimal::of($check->amount)->isEqualTo($data['amount'])
            || ! BigDecimal::of($check->exchange_rate)->isEqualTo($data['exchange_rate'])) {
            throw new InvalidArgumentException('Check settlement does not match its immutable instrument.');
        }

        return $check;
    }

    /** @param array<string, mixed> $data */
    public function instrumentForExpense(int $companyId, User $actor, array $data): Check
    {
        $check = app(MoneyEventScope::class)->checkForPayment((int) $data['check_id'], $companyId, $actor, 'outgoing');
        $vendorId = ! empty($data['vendor_id']) ? (int) $data['vendor_id'] : null;
        if (($vendorId !== null && (int) $check->vendor_id !== $vendorId)
            || ($vendorId === null && $check->vendor_id !== null)
            || $check->customer_id !== null
            || $check->received_issued_date->toDateString() !== $data['expense_date']
            || ! BigDecimal::of($check->amount)->isEqualTo($data['amount'])
            || ! BigDecimal::of($check->exchange_rate)->isEqualTo($data['exchange_rate'])) {
            throw new InvalidArgumentException('Check settlement does not match its immutable instrument.');
        }

        return $check;
    }

    /** @param array<string, mixed> $data */
    public function instrumentForAdvance(int $companyId, User $actor, array $data): Check
    {
        $check = app(MoneyEventScope::class)->checkForPayment((int) $data['check_id'], $companyId, $actor, 'outgoing');
        if ($check->customer_id !== null || $check->vendor_id !== null
            || $check->received_issued_date->toDateString() !== $data['advance_date']
            || ! BigDecimal::of($check->amount)->isEqualTo($data['amount'])
            || ! BigDecimal::of($check->exchange_rate)->isEqualTo($data['exchange_rate'])) {
            throw new InvalidArgumentException('Check settlement does not match its immutable instrument.');
        }

        return $check;
    }

    /** @param array<string, mixed> $data */
    public function instrumentForSalaryPayment(int $companyId, User $actor, array $data): Check
    {
        $check = app(MoneyEventScope::class)->checkForPayment((int) $data['check_id'], $companyId, $actor, 'outgoing');
        if ($check->customer_id !== null || $check->vendor_id !== null
            || $check->received_issued_date->toDateString() !== $data['payment_date']
            || ! BigDecimal::of($check->amount)->isEqualTo($data['amount'])
            || ! BigDecimal::of($check->exchange_rate)->isEqualTo($data['exchange_rate'])) {
            throw new InvalidArgumentException('Check settlement does not match its immutable instrument.');
        }

        return $check;
    }

    public function ledger(Check $check, bool $active = true): LedgerAccount
    {
        $key = $check->direction === 'incoming' ? 'checks_in_hand' : 'checks_issued';
        $account = LedgerAccount::where('company_id', $check->company_id)->where('system_key', $key)->firstOrFail();
        if (! $account->is_control || ($active && ! $account->active)
            || $account->account_type !== ($check->direction === 'incoming' ? 'asset' : 'liability')
            || $account->normal_balance !== ($check->direction === 'incoming' ? 'debit' : 'credit')) {
            throw new InvalidArgumentException('Check control account configuration is invalid.');
        }

        return $account;
    }
}
