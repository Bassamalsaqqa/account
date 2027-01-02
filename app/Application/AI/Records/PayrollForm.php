<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class PayrollForm
{
    private const FIELDS = [
        'employee.advance' => ['employee_code', 'account', 'amount'],
        'salary.entry' => ['employee_code', 'period_start', 'period_end', 'base_salary', 'bonus', 'deduction', 'advance_number', 'advance_amount'],
        'salary.payment' => ['employee_code', 'account', 'salary_number', 'amount'],
    ];

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,string|null>
     */
    public static function normalize(string $action, array $form): array
    {
        $fields = self::FIELDS[$action] ?? throw new InvalidArgumentException;
        if (count($form) !== count($fields) || array_diff($fields, array_keys($form))) {
            throw new InvalidArgumentException;
        }
        $result = [];
        foreach ($fields as $field) {
            $value = $form[$field];
            $result[$field] = match ($field) {
                'employee_code' => self::text($value, 32),
                'account', 'salary_number' => self::text($value, 120),
                'advance_number' => $value === null ? null : self::text($value, 120),
                'advance_amount' => $value === null ? null : self::money($value),
                'period_start', 'period_end' => self::date($value),
                'bonus', 'deduction' => self::money($value, true),
                default => self::money($value),
            };
        }
        if ($action === 'salary.entry') {
            if ($result['period_start'] > $result['period_end'] || ($result['advance_number'] === null) !== ($result['advance_amount'] === null)) {
                throw new InvalidArgumentException;
            }
            self::totals($result);
        }

        return $result;
    }

    /** @param array<string,mixed> $form
     * @return array{string,string} */
    public static function totals(array $form): array
    {
        $earned = BigDecimal::of($form['base_salary'])->plus($form['bonus'])->minus($form['deduction']);
        $net = $earned->minus($form['advance_amount'] ?? '0.00');

        return [self::money((string) $earned), self::money((string) $net, true)];
    }

    public static function money(mixed $value, bool $zero = false): string
    {
        if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]{0,11})\.[0-9]{2}\z/', $value) || (! $zero && $value === '0.00')) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    public static function text(mixed $value, int $limit): string
    {
        $value = StockTransferForm::text($value, $limit);
        if (preg_match('/[\p{Cf}\p{Zl}\p{Zp}]/u', $value)) {
            throw new InvalidArgumentException;
        }

        return $value;
    }

    private static function date(mixed $value): string
    {
        if (! is_string($value) || ! StockCorrectionForm::validDate($value) || $value < '1000-01-01') {
            throw new InvalidArgumentException;
        }

        return $value;
    }
}
