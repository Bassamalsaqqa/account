<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Records\StockCorrectionForm;
use App\Application\Reporting\DTO\ReportResult;
use InvalidArgumentException;

final class StaffStatementPage
{
    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function project(ReportResult $report, array $input, int $id, string $timezone): array
    {
        $header = StatementPage::header($report, $input, 'employee_id', $id, $timezone);
        $currency = $input['currency'];
        if ($report->reportType !== StatementPolicy::STAFF_KEY || ($report->filters['employee_id'] ?? null) !== $id
            || ($report->filters['currency_code'] ?? null) !== $currency || ($report->meta['as_of_date'] ?? null) !== $input['to']
            || ($report->totals['events_count'] ?? null) !== $header['total']) {
            throw new InvalidArgumentException;
        }
        $summary = [
            'salary_outstanding' => self::outstanding($report->totals['outstanding_salary_by_currency'] ?? null, $currency),
            'advance_outstanding' => self::outstanding($report->totals['outstanding_advance_by_currency'] ?? null, $currency),
        ];

        $rows = [];
        $date = $input['from'];
        foreach ($report->rows as $index => $item) {
            $source = $item['source_type'] ?? null;
            $reversal = $item['is_reversal'] ?? null;
            if ($index !== count($rows) || ($item['currency_code'] ?? null) !== $currency
                || ! in_array($source, ['employee_advance', 'salary_entry', 'salary_payment'], true)
                || ! is_bool($reversal) || ($item['event_type'] ?? null) !== $source.($reversal ? '_reversal' : '')
                || ! StatementPolicy::staffReference($item['number'] ?? null, 120)
                || ! StockCorrectionForm::validDate($item['date'] ?? null) || $item['date'] < $date || $item['date'] > $input['to']) {
                throw new InvalidArgumentException;
            }
            $amount = StatementPage::amount($item['amount'] ?? null, signed: true);
            if ($amount === '0.00' ? $source !== 'salary_entry' : str_starts_with($amount, '-') !== $reversal) {
                throw new InvalidArgumentException;
            }
            $date = $item['date'];
            $rows[] = ['date' => $date, 'type' => $item['event_type'], 'number' => $item['number'], 'amount' => $amount];
        }

        return $header + ['summary' => $summary, 'rows' => $rows];
    }

    private static function outstanding(mixed $totals, string $currency): string
    {
        if ($totals === []) {
            return '0.00';
        }
        if (! is_array($totals) || array_keys($totals) !== [$currency]) {
            throw new InvalidArgumentException;
        }

        return StatementPage::amount($totals[$currency]);
    }
}
