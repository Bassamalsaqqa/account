<?php

declare(strict_types=1);

namespace Tests\Unit\ProductExperience;

use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportRegistry;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

final class MerchantReportAnswersTest extends TestCase
{
    public function test_party_history_promotes_the_actual_return_and_reversal_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ([
                ['customers.buying-history', 'customers.buying_history', 'gross_sales_currency', 'return'],
                ['vendors.purchase-history', 'vendors.purchase_history', 'commercial_purchases_currency', 'purchase_return'],
            ] as [$key, $type, $gross, $event]) {
                $line = ['document_number' => 'RET-123', 'currency_code' => 'USD', $gross => '0.000000'];
                $result = new ReportResult($type, [], [], [
                    $line + ['event_type' => $event, 'returns_currency' => '12.345000'],
                    $line + ['event_type' => 'inverse_'.$event, 'returns_currency' => '-12.345000'],
                ], ['base_currency_code' => 'ILS']);
                $html = $this->renderReport($key, $result);
                $this->assertText($html, '//tbody/tr[1]/td[contains(@class,"td-end")]', [__('reports.return_amount'), 'USD', '12.35']);
                $this->assertText($html, '//tbody/tr[2]/td[contains(@class,"td-end")]', [__('reports.voided_return'), 'USD', '-12.35']);
                $amount = '//tbody/tr[2]/td[contains(@class,"td-end")]/span[@dir="ltr"]';
                $this->assertText($html, $amount.'/bdi[1][@dir="ltr"]', ['-12.35']);
                $this->assertText($html, $amount.'/bdi[2][@dir="ltr"]', ['USD']);
                $labels = $html->query('//tbody/tr[1]/td/@data-label');
                $headings = $html->query('//thead/tr/th');
                $this->assertSame($headings->length, $labels->length);
                foreach ($headings as $index => $heading) {
                    $this->assertSame(trim($heading->textContent), $labels->item($index)->textContent);
                }
                $this->assertSame(2, $html->query('//tbody//button[@data-row-details-toggle]')->length);
            }
        }
    }

    public function test_an_unavailable_running_balance_or_redacted_measure_never_substitutes_an_amount(): void
    {
        $row = ['posting_date' => '2026-10-03', 'transaction_currency_code' => 'JOD', 'transaction_amount' => '199.500000',
            'running_currency' => null, 'running_base' => '699.990000'];
        $currency = ['base_currency_code' => 'ILS', 'account_currency_code' => 'USD'];
        $result = new ReportResult('money.movements', [], [], [$row], $currency);
        $html = $this->renderReport('money.movements', $result);
        $this->assertText($html, '//tbody/tr/td[contains(@class,"td-end")]', ['USD', __('reports.unavailable')]);
        $this->assertSame(0, $html->query('//td[contains(@class,"td-end") and contains(.,"699.99")]')->length);
        $html = $this->renderReport('money.movements', $result, ['running_currency']);
        $this->assertSame(0, $html->query('//td[contains(@class,"td-end") and contains(.,"699.99")]')->length);
        $this->assertText($html, '//tbody/tr', [__('reports.unavailable')]);
        $this->assertSame(1, $html->query('//tbody//button[@data-row-details-toggle]')->length);
    }

    public function test_summary_does_not_bury_closing_balances_unpaid_salary_aging_or_valuation(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $summary = '//section[@aria-labelledby="report-summary-heading"]/dl';
            $balances = ['opening_balance' => '120', 'total_debits' => '5', 'total_credits' => '10'];
            $result = new ReportResult('vendors.statement', [], [
                'USD' => $balances + ['closing_balance' => '125', 'aging' => ['net_payable' => '125', 'gross_open_purchases' => '130']],
                'JOD' => ['opening_balance' => '0', 'total_debits' => '23', 'total_credits' => '10', 'closing_balance' => '-13'],
            ], [], []);
            $html = $this->renderReport('vendors.statement', $result);
            $this->assertText($html, $summary, ['125.00 USD', '-13.00 JOD', '23.00 JOD', __('reports.vendor_advance'), __('reports.vendor_owes')]);
            $this->assertText($html, '//section[@aria-labelledby="report-summary-heading"]', [__('purchasing_documents.net_payable')]);
            $this->assertSame(0, $html->query('//dt[normalize-space(.)="'.__('reports.totals.net_payable').'"]')->length);
            foreach ([
                ['payroll.summary', 'payroll.summary', ['recognized_earned_salary_base' => '300', 'recognized_advance_relief_base' => '50', 'recognized_net_payable_base' => '250', 'outstanding_unpaid_salary_base' => '125'], '125.00 ILS'],
                ['inventory.valuation', 'inventory.valuation', ['total_quantity' => '33', 'products_count' => 20, 'in_stock_count' => 18, 'total_valuation' => '903.752211'], '903.75 ILS'],
                ['customers.aging', 'customers.receivables_aging', ['currencies' => ['USD' => ['current' => '0', 'days_1_30' => '0', 'days_31_60' => '0', 'total_outstanding' => '94']]], '94.00 USD'],
                ['profit', 'profit', ['net_profit' => '-11.555'], __('reports.profit_negative')],
                ['profit', 'profit', ['net_profit' => '0.000000'], __('reports.profit_zero')],
            ] as [$key, $type, $totals, $answer]) {
                $this->assertText($this->renderReport($key, new ReportResult($type, [], $totals, [], [])), $summary.'/div[1]', [$answer]);
            }
        }
    }

    public function test_units_percentages_and_nulls_are_displayed_without_changing_exports(): void
    {
        $presenter = new ReportPresenter;
        $column = ['key' => 'gross_margin', 'type' => 'decimal', 'label' => 'Margin'];
        $this->assertSame('12.34%', $presenter->displayValue(['gross_margin' => '0.1234'], $column));
        $this->assertSame(['gross_margin' => '0.1234'], $presenter->exportRow(['gross_margin' => '0.1234'], [$column]));
        $html = $this->renderReport('inventory.low-stock', new ReportResult('inventory.low_stock', [], [], [[
            'product_name' => 'Fine flour', 'quantity_on_hand' => '0.000013', 'unit_code' => 'kg', 'stock_status' => 'low',
        ]], []));
        $this->assertText($html, '//td[contains(@class,"td-end")]', ['0.000013', 'kg']);
        $this->assertText($html, '//td[contains(@class,"td-primary")]', [__('reports.options.low')]);
        $row = ['product_name' => 'طحين', 'quantity_on_hand' => '2.500000', 'unit_code' => 'kg', 'base_unit_name' => 'كيلوغرام'];
        $html = $this->renderReport('inventory.stock', new ReportResult('inventory.stock_on_hand', [], [], [$row], []));
        $this->assertText($html, '//td[contains(@class,"td-end")]', ['2.5', 'كيلوغرام']);
        $this->assertText($html, '//td[contains(@class,"td-end")]/span[@dir="ltr"]/bdi[@dir="auto"]', ['كيلوغرام']);
        $this->assertSame(['unit_code' => 'kg'], $presenter->exportRow($row, [['key' => 'unit_code', 'type' => 'text', 'label' => 'Unit']]));
        $html = $this->renderReport('money.balances', new ReportResult('money.balances', [], [
            'total_base_balance' => '3.10', 'currency_balances' => ['JOD' => null],
        ], [], []));
        $this->assertText($html, '//section[@aria-labelledby="report-summary-heading"]/dl', ['3.10 ILS', 'JOD', __('reports.unavailable')]);
    }

    /** @param list<string> $without */
    private function renderReport(string $key, ReportResult $result, array $without = []): DOMXPath
    {
        $definition = app(ReportRegistry::class)->definition($key);
        $columns = [];
        foreach ($definition['columns'] as $column) {
            if (! in_array($column['key'], $without, true)) {
                $columns[] = $column + ['label' => __('reports.columns.'.$column['key'])];
            }
        }
        $html = view('livewire.pages.reporting.report', [
            'result' => $result, 'columns' => $columns, 'totals' => (new ReportPresenter)->screenTotals($result, 'ILS'),
            'definition' => $definition, 'filters' => [], 'options' => [], 'title' => 'Test report',
            'exportUrl' => '/test', 'missing' => false, 'company' => (object) ['base_currency_code' => 'ILS'],
            'sourceLinks' => [], 'errors' => new ViewErrorBag,
        ])->render();
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($dom);
    }

    /** @param list<string> $needles */
    private function assertText(DOMXPath $html, string $selector, array $needles): void
    {
        $node = $html->query($selector)->item(0);
        $this->assertNotNull($node, $selector);
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $node->textContent, $selector);
        }
    }
}
