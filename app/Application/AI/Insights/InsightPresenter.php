<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantReportDto;
use App\Application\AI\AssistantReportSummary;
use App\Application\AI\AssistantUnavailable;
use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportSummary;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Render only the authorized projection. Never serialize source links, internal
 * identifiers, the request, or raw report metadata into the channel response.
 *
 * @phpstan-type Row array{label:string,value:string,currency:?string}
 */
final readonly class InsightPresenter
{
    public function __construct(private AssistantReportSummary $summary, private ReportPresenter $reports) {}

    /**
     * @param  array<string,string>  $restrictions
     * @return array{metric:string,title:string,as_of:string,rows:list<Row>}
     */
    public function present(AssistantReportDto $report, array $restrictions): array
    {
        $key = $report->reportKey;
        $rows = [];
        if (in_array($key, InsightQuestion::CUTOFF, true) || $key === 'money.balances') {
            $rows[] = $this->row(__('reports.as_of'), (string) $report->asOf);
        } elseif (! $report->isCurrent) {
            $rows[] = $this->row(__('reports.scope_period'), $report->periodLabel);
        }
        $rows[] = $this->row(__('assistant_v2.timezone'), $report->timezone);
        if ($report->currency['filter_currency_code'] !== null && $key !== 'sales.last-invoice') {
            $rows[] = $this->row(__('assistant_v2.currency_filter'), $report->currency['filter_currency_code']);
        }
        foreach ($report->scope['filters'] ?? [] as $filter => $reference) {
            $rows[] = $filter === 'grouping'
                ? $this->row(__('reports.grouping'), __('reports.options.'.$reference))
                : $this->row($this->summary->label($key, $filter), $reference);
        }
        if ($key === 'money.balances') {
            $types = isset($restrictions['grouping']) ? [$restrictions['grouping']] : $report->scope['account_types'];
            $rows[] = $this->row(__('assistant_v2.account_scope'), implode(' · ', array_map(fn ($type) => __('reports.options.'.$type), $types)));
        }
        if (isset($restrictions['status'])) {
            $rows[] = $this->row(__('reports.status'), __('reports.options.'.$restrictions['status']));
        }

        if ($key === 'sales.last-invoice') {
            $rows = [...$rows, ...$this->invoice($report)];
        } else {
            $totals = $report->totals;
            if ($key === 'inventory.expiry') {
                $rows[] = $this->row(__('assistant_expiry.basis'), __('assistant_expiry.per_warehouse'));
                $status = $restrictions['status'] ?? null;
                if ($status === null || $status === 'soon') {
                    $rows[] = $this->row(__('assistant_expiry.window'), __('assistant_expiry.inclusive'));
                }
                if ($status !== null) {
                    // The query filters before aggregation. Other statuses were never counted.
                    $totals = array_intersect_key($totals, [$status.'_count' => true]);
                }
            }
            array_push($rows, ...$this->totals($report, $totals));
            foreach ($report->rows as $detail) {
                $rows[] = $this->detail($report, $detail);
            }
        }

        if ($report->totalRows === 0) {
            $rows[] = $this->row(__('reports.scope_rows'), __('reports.scope_no_records'));
        } elseif ($report->totalRows > count($report->rows)) {
            $rows[] = $this->row(__('reports.scope_rows'), __('assistant_v2.sample_rows_count', [
                'shown' => count($report->rows), 'total' => $report->totalRows,
            ]));
        }
        if ($report->comparison !== null) {
            $rows[] = $this->row(__('assistant_v22.comparison'), $report->comparison['period_label']);
            array_push($rows, ...$this->totals($report, $report->comparison['totals']));
        }
        if (count($rows) > 50) {
            throw new AssistantUnavailable('output_limit_exceeded');
        }

        return [
            'metric' => $key,
            'title' => $this->plain($report->title, 160),
            'as_of' => CarbonImmutable::parse($report->generatedAt)->utc()->toIso8601ZuluString(),
            'rows' => $rows,
        ];
    }

    /** @param array<string,mixed> $totals
     * @return list<Row> */
    private function totals(AssistantReportDto $report, array $totals): array
    {
        // Derived averages can require fractions of a cent even for ordinary invoices.
        unset($totals['average_invoice_base'], $totals['average_purchase_base']);
        $rows = [];
        foreach ($this->summary->cards($report->reportKey, $totals, $report->currency['base_currency_code']) as $card) {
            $rows[] = $card['currency'] === ''
                ? $this->row($card['label'], ReportSummary::display($card))
                : $this->money($card['label'], $card['value'], $card['currency']);
        }

        return $rows;
    }

    /** @param array<string,mixed> $detail
     * @return Row */
    private function detail(AssistantReportDto $report, array $detail): array
    {
        $key = $report->reportKey;
        $measure = $this->reports->mainMeasure($key) ?? throw new AssistantUnavailable('question_unsupported');
        $identity = [];
        foreach (['period_key', 'period', 'document_number', 'event_type', 'business_date', 'invoice_number',
            'purchase_number', 'customer_name', 'customer_code', 'vendor_name', 'vendor_code', 'product_name',
            'product_sku', 'sku', 'warehouse_name', 'stock_status', 'lot_number', 'expiry_status', 'expiry_date',
            'movement_date', 'movement_type', 'category_name', 'account_type', 'name'] as $field) {
            if (isset($detail[$field]) && $detail[$field] !== '') {
                $identity[] = $this->reports->displayValue($detail, ['key' => $field, 'type' => 'text']);
            }
        }
        if (($detail['is_active'] ?? true) === false) {
            $identity[] = __('reports.archived');
        }
        $value = $detail[$measure] ?? null;
        $label = $this->summary->label($key, $measure);
        if (in_array($key, ['customers.balances', 'vendors.balances'], true) && $value !== null) {
            $label = ReportSummary::balanceLabel($key === 'customers.balances' ? 'customers.statement' : 'vendors.statement', $value);
            $value = (string) BigDecimal::of($value)->abs();
        }
        $label = implode(' · ', [...$identity, $label]);
        if (str_contains($measure, 'quantity')) {
            $unit = $detail['unit_code'] ?? __('reports.base_units');

            return $this->row($label, SalesMoneyFormatter::displayQuantity($value).' '.$unit);
        }
        $currency = $this->reports->baseAmount($measure)
            ? $report->currency['base_currency_code'] : ($detail['currency_code'] ?? '');

        return $this->money($label, $value, $currency);
    }

    /** @return list<Row> */
    private function invoice(AssistantReportDto $report): array
    {
        $invoice = $report->rows[0] ?? null;
        if ($invoice === null) {
            return [];
        }
        $currency = $invoice['currency_code'];
        $rows = [];
        foreach (['invoice_number', 'status', 'payment_status', 'issue_date', 'due_date'] as $field) {
            if (isset($invoice[$field])) {
                $value = in_array($field, ['status', 'payment_status'], true)
                    ? __('assistant_invoice.'.$invoice[$field]) : $invoice[$field];
                $rows[] = $this->row(__('assistant_invoice.'.$field), $value);
            }
        }
        foreach (['subtotal_currency' => 'subtotal', 'discount_total_currency' => 'discount',
            'tax_total_currency' => 'tax', 'grand_total_currency' => 'grand_total', 'outstanding_balance' => 'outstanding_balance'] as $field => $label) {
            if (isset($invoice[$field])) {
                $rows[] = $this->money(__('assistant_invoice.'.$label), $invoice[$field], $currency);
            }
        }
        $lines = $report->scope['lines'] ?? [];
        foreach ($lines as $line) {
            $label = $line['item_description'].' · '.SalesMoneyFormatter::displayQuantity($line['quantity']).' '.($line['unit_name'] ?? '');
            $rows[] = $this->money($label, $line['total'], $currency);
        }
        if (($report->scope['total_lines'] ?? 0) > count($lines)) {
            $rows[] = $this->row(__('assistant_invoice.line_items'), __('assistant_invoice.line_sample', [
                'shown' => count($lines), 'total' => $report->scope['total_lines'],
            ]));
        }

        return $rows;
    }

    /** @return Row */
    private function money(string $label, ?string $value, string $currency): array
    {
        if (! preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new AssistantUnavailable('question_invalid');
        }
        if ($value === null) {
            return $this->row($label.' · '.$currency, __('reports.unavailable'));
        }
        if (BigDecimal::of($value)->strippedOfTrailingZeros()->getScale() > 2) {
            throw new AssistantUnavailable('question_unsupported');
        }

        return $this->row($label, SalesMoneyFormatter::displayMoney($value), $currency);
    }

    /** @return Row */
    private function row(string $label, string $value, ?string $currency = null): array
    {
        return ['label' => $this->plain($label, 160), 'value' => $this->plain($value, 200), 'currency' => $currency];
    }

    private function plain(string $value, int $limit): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $limit
            || preg_match('~[<>\p{C}]|//|www\.|(?:javascript|data|mailto|tel):|\b[\p{L}\d-]+(?:\.[\p{L}\d-]+)*\.[a-z]{2,}(?:[/?#]|\s|\z)~iu', $value) !== 0) {
            throw new AssistantUnavailable('output_limit_exceeded');
        }

        return $value;
    }
}
