<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Presentation\ReportFilterOptions;
use App\Application\Reporting\Presentation\ReportPresentationPolicy;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Presentation\ReportSourceNavigation;
use App\Application\Reporting\Queries\SalesSummaryReportQuery;
use App\Exceptions\NoActiveCompanyException;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

final class ReportReadReductionTest extends TradeTestCase
{
    public function test_selectors_skip_column_and_sort_checks_but_refresh_master_and_report_access(): void
    {
        $service = app(ReportFilterOptions::class);
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        $role->revokePermissionTo('reports.profit.view');
        $definition = app(ReportRegistry::class)->definition('sales.by-product');
        $projected = app(ReportPresentationPolicy::class)->definition($this->company, $definition);
        $this->assertNotContains('profit_desc', $projected['options']['sort']);
        $this->assertNotContains('gross_profit_base', array_column($projected['columns'], 'key'));

        $memberships = $reads = 0;
        DB::listen(static function (QueryExecuted $event) use (&$reads, &$memberships): void {
            if (str_starts_with($event->sql, 'select exists(select * from `company_user`')) {
                $memberships++;
            }
            if (str_contains($event->sql, '`role_has_permissions`') && str_contains($event->sql, 'union')) {
                $reads++;
            }
        });

        $selected = ['product_id' => $this->product->id];
        $options = $service->forReport($this->company, $projected, $selected);
        // Entry and the post-registry check still read active membership.
        // Only registry, product, warehouse and category need permission names.
        $this->assertSame(6, $memberships);
        $this->assertSame(4, $reads);
        $this->assertContains((string) $this->product->id, array_column($options['product_id'], 'id'));
        $this->assertSame($options, $service->forReport($this->company, $definition, $selected));

        $role->revokePermissionTo('inventory.stock.view');
        $role->revokePermissionTo('inventory.product.manage');
        $restricted = $service->forReport($this->company, $projected, $selected);
        $this->assertSame(['currency_code'], array_keys($restricted));
        $this->assertSame($options['currency_code'], $restricted['currency_code']);

        $role->revokePermissionTo('sales.invoice.view');
        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized for report [sales.by-product].');
        $service->forReport($this->company, $projected, $selected);
    }

    public function test_selector_missing_context_remains_distinct_from_report_denial(): void
    {
        $definition = app(ReportRegistry::class)->definition('sales.summary');
        app(CompanyContext::class)->clear();

        $this->expectException(NoActiveCompanyException::class);
        app(ReportFilterOptions::class)->forReport($this->company, $definition, []);
    }

    public function test_selectors_reject_membership_lost_during_registry_checks(): void
    {
        $reads = 0;
        DB::listen(function (QueryExecuted $event) use (&$reads): void {
            if (str_starts_with($event->sql, 'select') && str_contains($event->sql, '`company_user`') && ++$reads === 2) {
                DB::table('company_user')->where('company_id', $this->company->id)
                    ->where('user_id', $this->owner->id)->update(['status' => 'inactive']);
            }
        });

        $definition = app(ReportRegistry::class)->definition('sales.summary');
        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Active matching company membership is required for reports.');
        app(ReportFilterOptions::class)->forReport($this->company, $definition, []);
    }

    public function test_source_lookup_rechecks_invoice_access_after_the_membership_check(): void
    {
        $invoice = $this->invoice('ILS', '1', '12.34');
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        $navigation = app(ReportSourceNavigation::class);
        $report = new ReportResult('sales.summary', [], [], [['document_id' => $invoice->id, 'event_type' => 'invoice']], []);
        $this->assertNotEmpty($navigation->forRows($this->company, 'sales.summary', $report));

        $memberships = $reads = $invoices = 0;
        DB::listen(static function (QueryExecuted $event) use ($role, &$memberships, &$reads, &$invoices): void {
            if (str_starts_with($event->sql, 'select exists(select * from `company_user`') && ++$memberships === 1) {
                $role->revokePermissionTo('sales.invoice.view');
            }
            if (str_contains($event->sql, '`role_has_permissions`') && str_contains($event->sql, 'union')) {
                $reads++;
            }
            if (str_contains($event->sql, 'from `sales_invoices`')) {
                $invoices++;
            }
        });
        $this->assertSame([], $navigation->forRows($this->company, 'sales.summary', $report));
        $this->assertSame(0, $invoices);
        $this->assertSame(2, $memberships);
        $this->assertSame(1, $reads);
    }

    public function test_summary_rechecks_invoice_access_after_registry_approval(): void
    {
        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->sole();
        $revoked = false;
        DB::listen(static function (QueryExecuted $event) use (&$revoked, $role): void {
            if (! $revoked && str_contains($event->sql, '`role_has_permissions`') && str_contains($event->sql, 'union')) {
                $revoked = true;
                $role->revokePermissionTo('sales.invoice.view');
            }
        });

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('The required report/source permission is missing.');
        app(ReportRegistry::class)->execute($this->company, 'sales.summary', []);
    }

    public function test_summary_counts_all_events_in_the_totals_read_and_keeps_period_counts_separate(): void
    {
        $invoice = $this->invoice('USD', '3.50', '12.34');
        $other = $this->invoice('ILS', '1', '5.67');
        app(VoidSalesInvoiceAction::class)->execute($invoice, $this->owner, 'Late reversal');

        $reads = 0;
        DB::listen(static function (QueryExecuted $event) use (&$reads): void {
            if (str_contains($event->sql, 'as `events`') && str_contains($event->sql, '`sales_invoices`')) {
                $reads++;
            }
        });

        $query = app(SalesSummaryReportQuery::class);
        $filters = ['from' => '2026-10-01', 'to' => '2026-10-31', 'per_page' => 2];
        $first = $query->execute($this->company, $filters, $this->owner);
        $this->assertSame(3, $reads, 'Base totals, currency totals and one page of events.');
        $this->assertSame(['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2], $first->pagination);
        $this->assertSame(['inverse_invoice', 'invoice'], array_column($first->rows, 'event_type'));
        $this->assertSame([$invoice->id, $other->id], array_column($first->rows, 'document_id'));
        $this->assertSame(['-43.190000', '5.670000'], array_column($first->rows, 'gross_sales_base'));
        $this->assertSame(2, $first->totals['original_invoice_count']);
        $this->assertSame('5.670000', $first->totals['gross_sales_base']);
        $this->assertSame('0.000000', $first->totals['currencies']['USD']['gross_sales']);
        $this->assertSame('5.670000', $first->totals['currencies']['ILS']['gross_sales']);

        $second = $query->execute($this->company, $filters + ['page' => 2], $this->owner);
        $this->assertSame([$invoice->id], array_column($second->rows, 'document_id'));
        $this->assertSame($first->totals, $second->totals);

        $reads = 0;
        $totals = $query->executeTotals($this->company, $filters, $this->owner);
        $this->assertSame(2, $reads);
        $this->assertSame($first->totals, $totals->totals);
        $this->assertNull($totals->pagination);
        $this->assertSame([], $totals->rows);

        $daily = app(ReportRegistry::class)->execute($this->company, 'sales.by-period', $filters);
        $this->assertSame(2, $daily->pagination['total']);
        $this->assertSame(['2026-10-15', '2026-10-01'], array_column($daily->rows, 'period_key'));
        $this->assertSame($first->totals, $daily->totals);

        $reversal = $query->execute($this->company, ['from' => '2026-10-15', 'to' => '2026-10-15', 'currency_code' => 'USD']);
        $this->assertSame(1, $reversal->pagination['total']);
        $this->assertSame(0, $reversal->totals['original_invoice_count']);
        $this->assertSame('-43.190000', $reversal->totals['gross_sales_base']);

        $empty = $query->execute($this->company, ['from' => '2026-10-15', 'to' => '2026-10-15', 'currency_code' => 'ILS']);
        $this->assertSame(0, $empty->pagination['total']);
        $this->assertSame(1, $empty->pagination['last_page']);
        $this->assertSame([], $empty->rows);
    }
}
