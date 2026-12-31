<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Records\StockCorrectionForm;
use Brick\Math\BigDecimal;

final class FrozenStatement
{
    /** @param array<string,mixed> $groups
     * @return list<array<string,mixed>> */
    public static function currencies(array $groups, string $from, string $to): array
    {
        if (! $groups || count($groups) > 8) {
            throw AssistantFault::denied();
        }
        ksort($groups, SORT_STRING);
        $result = [];
        $count = 0;
        foreach ($groups as $currency => $group) {
            if ($group['currency'] !== $currency) {
                throw AssistantFault::denied();
            }
            $balance = self::amount($group['opening_balance']);
            $sumDebit = $sumCredit = BigDecimal::zero();
            $date = $from;
            $rows = [];
            foreach ($group['entries'] as $item) {
                if (++$count > 100 || ! StatementPolicy::staffReference($item['number'], 120)
                    || ! StockCorrectionForm::validDate($item['date'])
                    || $item['date'] < $date || $item['date'] > $to) {
                    throw AssistantFault::denied();
                }
                $date = $item['date'];
                $debit = self::amount($item['debit']);
                $credit = self::amount($item['credit']);
                $balance = $balance->plus($debit)->minus($credit);
                if ($debit->isNegative() || $credit->isNegative() || ! $balance->isEqualTo(self::amount($item['balance']))) {
                    throw AssistantFault::denied();
                }
                $sumDebit = $sumDebit->plus($debit);
                $sumCredit = $sumCredit->plus($credit);
                $rows[] = array_intersect_key($item, array_flip(['date', 'number', 'debit', 'credit', 'balance']));
            }
            if (! $balance->isEqualTo(self::amount($group['closing_balance']))
                || ! $sumDebit->isEqualTo(self::amount($group['total_debits']))
                || ! $sumCredit->isEqualTo(self::amount($group['total_credits']))) {
                throw AssistantFault::denied();
            }
            $result[] = ['currency' => $currency, 'opening' => $group['opening_balance'], 'debits' => $group['total_debits'],
                'credits' => $group['total_credits'], 'closing' => $group['closing_balance'], 'rows' => $rows];
        }

        return $result;
    }

    private static function amount(mixed $value): BigDecimal
    {
        if (! is_string($value) || $value === '-0.00' || ! preg_match('/^-?(0|[1-9][0-9]{0,17})\.[0-9]{2}$/D', $value)) {
            throw AssistantFault::denied();
        }

        return BigDecimal::of($value);
    }
}
