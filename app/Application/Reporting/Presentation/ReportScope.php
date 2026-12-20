<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\DTO\ReportResult;

final class ReportScope
{
    public static function effectiveKey(string $key, ReportResult $result): string
    {
        // An alias is a preset. Do not claim "incoming" or "unpaid" once the filter has changed.
        foreach (app(ReportRegistry::class)->definition($key)['defaults'] as $field => $default) {
            if (($result->filters[$field] ?? null) === $default) {
                continue;
            }
            $key = match ($key) {
                'sales.by-period', 'purchases.by-period' => empty($result->filters['grouping']) ? $result->reportType : $key,
                'inventory.by-warehouse' => 'inventory.stock',
                'inventory.adjustments' => 'inventory.movements',
                'money.cash', 'money.bank' => 'money.balances',
                'money.incoming-checks', 'money.outgoing-checks', 'money.due-checks', 'money.returned-checks' => 'money.checks',
                'payroll.unpaid' => 'payroll.summary',
                'payroll.outstanding-advances' => 'payroll.advances',
                default => str_starts_with($key, 'expenses.') ? 'expenses.summary' : $key,
            };
        }

        return $key;
    }

    public static function option(string $key, string $field, string $value): string
    {
        if ($field === 'status' && $value !== 'adjustment'
            && in_array($key, ['inventory.movements', 'inventory.adjustments', 'inventory.cost-history', 'inventory.movement', 'inventory.cost_history'], true)) {
            return __('inventory.type_'.$value);
        }

        return __('reports.options.'.$value);
    }

    /** @return array{title:string,question:string} */
    public static function heading(string $key, bool $bothAccountTypes, ?ReportResult $result = null): array
    {
        $registry = app(ReportRegistry::class);
        if ($result !== null) {
            $key = self::effectiveKey($key, $result);
        }
        if (! $bothAccountTypes && in_array($key, ['money.balances', 'money.movements'], true)) {
            $label = $key === 'money.balances' ? 'visible_accounts' : 'account_activity';

            return ['title' => __('reports.'.$label), 'question' => __('reports.'.$label.'_question')];
        }

        return ['title' => $registry->title($key), 'question' => __('reports.questions.'.str_replace('.', '_', $key))];
    }

    /**
     * Only labels returned for the actor's authorized selections can identify a party.
     *
     * @param  array<string,list<array{id:string,label:string}>>  $options
     * @return array<string,string>
     */
    public static function labels(ReportResult $result, array $options): array
    {
        $scope = [];
        foreach ($result->filters as $field => $value) {
            if ($value === null || $value === '' || in_array($field, ['period', 'page', 'per_page'], true)) {
                continue;
            }
            if (in_array($field, ['grouping', 'status', 'sort'], true)) {
                $label = self::option($result->reportType, $field, (string) $value);
            } elseif ($field === 'currency_code') {
                $label = (string) $value;
            } else {
                $label = array_column($options[$field] ?? [], 'label', 'id')[(string) $value] ?? __('reports.scope_hidden');
            }
            $scope[__('reports.'.$field)] = $label;
        }

        return $scope;
    }

    /**
     * Include exact dates so a download across midnight still uses the reviewed dates.
     * Empty alias overrides must survive HTTP query encoding instead of restoring a preset.
     *
     * @param  array<string,mixed>  $applied
     * @return array<string,mixed>
     */
    public static function exportFilters(array $applied, ReportResult $result): array
    {
        unset($applied['page']);
        if (($result->meta['position_basis'] ?? null) !== 'current' && isset($result->filters['period']['start_date'])) {
            $applied['from'] = $result->filters['period']['start_date'];
            $applied['to'] = $result->filters['period']['end_date'];
        }

        return array_map(static fn ($value) => $value ?? '', $applied);
    }
}
