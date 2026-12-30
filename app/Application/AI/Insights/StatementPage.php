<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\Records\StockCorrectionForm;
use App\Application\Reporting\DTO\ReportResult;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Project only signed, verifiable totals and one page of the canonical statement. */
final class StatementPage
{
    public const SIZE = 5;

    /**
     * @param  array<string,mixed>  $input
     * @return array{total:int,timezone:string,as_of:string}
     */
    public static function header(ReportResult $report, array $input, string $side, int $id, string $timezone): array
    {
        $period = $report->filters['period'] ?? [];
        $page = $report->pagination;
        $total = $page['total'] ?? null;
        $offset = ($input['page'] - 1) * self::SIZE;
        if ($report->reportType !== $input['metric'] || ($report->meta[$side] ?? null) !== $id
            || ($period['start_date'] ?? null) !== $input['from'] || ($period['end_date'] ?? null) !== $input['to']
            || ($period['timezone'] ?? null) !== $timezone || $timezone === '' || strlen($timezone) > 64
            || ($page['current_page'] ?? null) !== $input['page'] || ($page['per_page'] ?? null) !== self::SIZE
            || ! is_int($total) || $total < 0 || $total > 50000 || ($offset > 0 && $offset >= $total)
            || count($report->rows) !== min(self::SIZE, $total - $offset)
            || $report->generatedAt === '') {
            throw new InvalidArgumentException;
        }

        return ['total' => $total, 'timezone' => $timezone,
            'as_of' => CarbonImmutable::parse($report->generatedAt)->utc()->toIso8601ZuluString()];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function project(ReportResult $report, array $input, string $side, int $id, string $timezone): array
    {
        $header = self::header($report, $input, $side, $id, $timezone);
        $total = $header['total'];
        $offset = ($input['page'] - 1) * self::SIZE;
        $currency = $input['currency'];
        if (($report->currency['filter_currency_code'] ?? null) !== $currency) {
            throw new InvalidArgumentException;
        }
        if ($report->totals === [] && $total === 0) {
            return $header + ['summary' => null, 'rows' => []];
        }
        $totals = $report->totals[$currency] ?? [];
        if (count($report->totals) !== 1 || ($totals['currency'] ?? null) !== $currency) {
            throw new InvalidArgumentException;
        }
        $summary = [
            'opening' => self::amount($totals['opening_balance'] ?? null, true),
            'debits' => self::amount($totals['total_debits'] ?? null),
            'credits' => self::amount($totals['total_credits'] ?? null),
            'closing' => self::amount($totals['closing_balance'] ?? null, true),
        ];
        $customer = $side === 'customer_id';
        $due = $customer ? 'debits' : 'credits';
        $paid = $customer ? 'credits' : 'debits';
        if (! BigDecimal::of($summary['opening'])->plus($summary[$due])->minus($summary[$paid])->isEqualTo($summary['closing'])) {
            throw new InvalidArgumentException;
        }

        $types = $customer ? ['invoice', 'return', 'payment'] : ['purchase', 'purchase_return', 'vendor_payment'];
        $types = [...$types, 'opening_balance', 'reversal', 'currency_allocation', 'payment_reversal'];
        $rows = [];
        $date = $input['from'];
        $balance = $offset === 0 ? BigDecimal::of($summary['opening']) : null;
        $debits = $credits = BigDecimal::zero();
        foreach ($report->rows as $index => $item) {
            if ($index !== count($rows) || ($item['currency_code'] ?? null) !== $currency || ! in_array($item['type'] ?? null, $types, true)
                || ! StatementPolicy::reference($item['number'] ?? null, 120) || ! StockCorrectionForm::validDate($item['date'] ?? null)
                || $item['date'] < $date || $item['date'] > $input['to']) {
                throw new InvalidArgumentException;
            }
            $date = $item['date'];
            $debit = self::amount($item['debit'] ?? null);
            $credit = self::amount($item['credit'] ?? null);
            $next = self::amount($item['balance'] ?? null, true);
            $debits = $debits->plus($debit);
            $credits = $credits->plus($credit);
            $movement = $customer ? BigDecimal::of($debit)->minus($credit) : BigDecimal::of($credit)->minus($debit);
            if ($balance !== null && ! $balance->plus($movement)->isEqualTo($next)) {
                throw new InvalidArgumentException;
            }
            $balance = BigDecimal::of($next);
            $rows[] = ['date' => $date, 'type' => $item['type'], 'number' => $item['number'],
                'debit' => $debit, 'credit' => $credit, 'balance' => $next];
        }
        if ($debits->isGreaterThan($summary['debits']) || $credits->isGreaterThan($summary['credits'])
            || (count($rows) === $total && (! $debits->isEqualTo($summary['debits']) || ! $credits->isEqualTo($summary['credits'])))
            || ($offset + count($rows) === $total && ! $balance?->isEqualTo($summary['closing']))) {
            throw new InvalidArgumentException;
        }

        return $header + ['summary' => $summary, 'rows' => $rows];
    }

    public static function amount(mixed $value, bool $signed = false): string
    {
        if (! is_string($value) || ! preg_match('/\A-?(?:0|[1-9][0-9]{0,13})(?:\.[0-9]+)?\z/', $value)) {
            throw new InvalidArgumentException;
        }
        try {
            $amount = BigDecimal::of($value)->toScale(2);
        } catch (MathException) {
            throw new InvalidArgumentException;
        }
        if ((! $signed && $amount->isNegative()) || ($amount->isZero() && str_starts_with($value, '-'))) {
            throw new InvalidArgumentException;
        }

        return (string) $amount;
    }
}
