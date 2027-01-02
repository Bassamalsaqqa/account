<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use App\Application\AI\Insights\StatementPage;
use App\Application\Reporting\DTO\ReportResult;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StatementPageTest extends TestCase
{
    private const INPUT = ['from' => '2026-12-01', 'to' => '2026-12-30', 'currency' => 'ILS', 'metric' => 'customers.statement', 'page' => 1];

    /** @return array<string,mixed> */
    private function report(): array
    {
        return [
            'reportType' => self::INPUT['metric'],
            'filters' => ['period' => ['start_date' => self::INPUT['from'], 'end_date' => self::INPUT['to'], 'timezone' => 'Asia/Hebron']],
            'totals' => ['ILS' => ['currency' => 'ILS', 'opening_balance' => '-0.01', 'total_debits' => '99999999999999.990000',
                'total_credits' => '0', 'closing_balance' => '99999999999999.98']],
            'rows' => [['date' => '2026-12-01', 'currency_code' => 'ILS', 'type' => 'invoice', 'number' => '001',
                'debit' => '99999999999999.99', 'credit' => '0.00', 'balance' => '99999999999999.98', 'reference' => 'private']],
            'currency' => ['filter_currency_code' => 'ILS'],
            'pagination' => ['total' => 1, 'current_page' => 1, 'per_page' => 5, 'last_page' => 1],
            'generatedAt' => '2026-12-30T13:00:00+02:00',
            'meta' => ['customer_id' => 5],
        ];
    }

    public function test_exact_negative_opening_and_fourteen_digit_debits_are_preserved_without_internal_fields(): void
    {
        $page = StatementPage::project(new ReportResult(...$this->report()), self::INPUT, 'customer_id', 5, 'Asia/Hebron');
        self::assertSame('2026-12-30T11:00:00Z', $page['as_of']);
        self::assertSame(['opening' => '-0.01', 'debits' => '99999999999999.99', 'credits' => '0.00',
            'closing' => '99999999999999.98'], $page['summary']);
        self::assertSame('001', $page['rows'][0]['number']);
        self::assertArrayNotHasKey('reference', $page['rows'][0]);
    }

    public function test_wrong_scope_unsupported_precision_and_inconsistent_balances_stop_the_page(): void
    {
        foreach ([
            ['meta' => ['customer_id' => 6]], ['currency' => ['filter_currency_code' => 'USD']],
            ['filters' => ['period' => ['start_date' => '2026-11-30']]],
            ['rows' => [['type' => 'purchase']]], ['rows' => [['date' => '2026-12-31']]],
            ['rows' => [['number' => "15\u{202E}"]]], ['rows' => [['balance' => '99999999999999.99']]],
            ['rows' => [['currency_code' => 'USD']]], ['rows' => [['credit' => '-0.00']]],
            ['totals' => ['ILS' => ['total_debits' => '99999999999999.990001']]],
            ['totals' => ['ILS' => ['closing_balance' => '99999999999999.97']]],
            ['pagination' => ['total' => 50001]], ['pagination' => ['per_page' => 25]],
        ] as $change) {
            try {
                $report = new ReportResult(...array_replace_recursive($this->report(), $change));
                StatementPage::project($report, self::INPUT, 'customer_id', 5, 'Asia/Hebron');
                self::fail('Unexpectedly accepted '.json_encode($change, JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
