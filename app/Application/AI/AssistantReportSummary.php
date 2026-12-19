<?php

declare(strict_types=1);

namespace App\Application\AI;

use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportSummary;
use Illuminate\Support\Facades\Lang;

/** Present the fields already authorized for a reply, without fetching the linked report again. */
final readonly class AssistantReportSummary
{
    public function __construct(private ReportPresenter $presenter) {}

    private function type(string $key): string
    {
        return AssistantReportExecutor::EXPECTED_RESULT_TYPES[$key][0] ?? $key;
    }

    /** Keep nested currency groups and unavailable figures intact in conversational answers.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    public function ordered(string $key, array $totals): array
    {
        $type = $this->type($key);
        $values = $this->presenter->distinctTotals($type, $totals);
        $first = [];
        foreach (ReportSummary::priorities($type) as $field) {
            if (array_key_exists($field, $values)) {
                $first[$field] = $values[$field];
            }
        }

        return $first + $values;
    }

    /** @param  array<string, mixed>  $totals
     * @return list<array{key:string,label:string,value:?string,currency:string}>
     */
    public function cards(string $key, array $totals, string $currency): array
    {
        $type = $this->type($key);
        $cards = $this->presenter->totals($this->ordered($key, $totals), $currency, reportType: $type);
        foreach ($cards as $index => $item) {
            $cards[$index]['label'] = ReportSummary::label($type, $item);
        }

        return $cards;
    }

    public function label(string $key, string $field): string
    {
        $type = $this->type($key);
        if ($type === 'sales.summary' && $field === 'commercial_net_sales_base') {
            return __('reports.sales_answer');
        }
        if ($type === 'sales.summary' && $field === 'net_sales') {
            return __('reports.original_net_sales');
        }
        if ($field === 'gross_margin') {
            return __('reports.margin');
        }
        if (in_array($type, ['customers.balances', 'vendors.balances'], true)
            && in_array($field, ['outstanding_by_currency', 'balance_by_currency'], true)) {
            return __('reports.net_position');
        }
        foreach (['assistant_briefing.fields', 'assistant_v22.fields', 'reports.totals', 'reports.columns'] as $prefix) {
            if (Lang::has($prefix.'.'.$field)) {
                return __($prefix.'.'.$field);
            }
        }

        return str_replace('_', ' ', $field);
    }

    public function display(string $field, mixed $value, string $currency): string
    {
        $text = $this->presenter->displayMetric($field, $value);
        if ($text === null) {
            return __('assistant_v2.value_unavailable');
        }
        if ($field === 'gross_margin') {
            return ReportSummary::percentage($text);
        }

        return $this->presenter->baseAmount($field) || $field === 'total_valuation'
            ? trim($text.' '.$currency)
            : $text;
    }
}
