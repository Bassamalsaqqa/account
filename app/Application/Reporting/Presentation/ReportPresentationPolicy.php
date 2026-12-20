<?php

declare(strict_types=1);

namespace App\Application\Reporting\Presentation;

use App\Application\Reporting\Security\ReportingGuard;
use App\Models\Company;

/** Explicit source capabilities shared by discovery, Livewire and CSV schemas. */
final class ReportPresentationPolicy
{
    private const SALES_COST = ['reports.cost.view', 'reports.profit.view', 'inventory.cost.view'];

    public function salesCost(Company $company): bool
    {
        return app(ReportingGuard::class)->allows($company, self::SALES_COST);
    }

    /** @param array<string,mixed> $definition
     * @return array<string,mixed> */
    public function definition(Company $company, array $definition): array
    {
        $guard = app(ReportingGuard::class);
        $permissions = $guard->readPermissions($company);
        if (in_array($definition['key'], ['money.balances', 'money.cash', 'money.bank', 'money.movements'], true)) {
            $types = array_values(array_filter(['cash', 'bank'], static fn (string $type): bool => in_array('money.'.$type.'.view', $permissions, true)));
            $definition['both_account_types'] = count($types) === 2;
            if (isset($definition['options']['grouping'])) {
                $definition['options']['grouping'] = $types;
            }
        }
        if (isset($definition['options']['sort']) && array_diff(self::SALES_COST, $permissions) !== []) {
            $definition['options']['sort'] = array_values(array_diff($definition['options']['sort'], ['profit_desc']));
        }
        if ($definition['group'] === 'expenses' && array_diff(['money.expense.view', 'purchasing.cost.view'], $permissions) !== []) {
            $definition['options']['status'] = array_values(array_diff($definition['options']['status'] ?? [], ['landed_cost']));
        }
        $definition['columns'] = $this->columns($company, $definition['columns'], (string) $definition['query']);

        return $definition;
    }

    /** @param list<array{key:string,type:string}> $columns
     * @return list<array{key:string,type:string}> */
    public function columns(Company $company, array $columns, string $reportType): array
    {
        $guard = app(ReportingGuard::class);
        $permissions = $guard->readPermissions($company);
        $sales = str_starts_with($reportType, 'sales.') || str_contains($reportType, 'Sales');
        $inventory = str_starts_with($reportType, 'inventory.') || str_contains($reportType, 'Inventory') || str_contains($reportType, 'Stock') || str_contains($reportType, 'TransferHistory');
        $required = $sales ? self::SALES_COST : ($inventory
            ? ['inventory.cost.view', 'reports.cost.view']
            : ['purchasing.cost.view']);
        $canSeeCost = array_diff($required, $permissions) === [];

        return array_values(array_filter($columns, static function (array $column) use ($permissions, $reportType, $canSeeCost): bool {
            if ($column['key'] === 'fx_gain_loss_base') {
                return in_array('reports.financial.view', $permissions, true);
            }
            // Supplier spend is purchasing cost even though this report lives under Inventory.
            if ($column['key'] === 'total_spend_base' && (in_array($reportType, ['inventory.vendor_products', 'inventory.vendor-products'], true) || str_contains($reportType, 'InventoryVendorProductsReportQuery'))) {
                return array_diff(['purchasing.cost.view', 'reports.cost.view'], $permissions) === [];
            }
            if (! in_array($column['key'], [
                'cogs_base', 'cogs_total_base', 'gross_profit_base', 'gross_margin', 'margin_percent',
                'profit_base', 'unit_cost_base', 'average_unit_cost_base', 'valuation_base', 'value_base',
                'cost_base', 'total_cost_base', 'inventory_unit_cost_base', 'landed_cost_allocated_base', 'total_acquisition_cost_base', 'average_cost_after', 'value_delta_base',
            ], true)) {
                return true;
            }

            return $canSeeCost;
        }));
    }
}
