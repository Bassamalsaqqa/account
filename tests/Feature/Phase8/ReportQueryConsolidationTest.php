<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Money\ReceiveCheckAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Queries\CheckRegisterReportQuery;
use App\Application\Reporting\Queries\LowStockReportQuery;
use App\Application\Reporting\Queries\MoneyMovementReportQuery;
use App\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

final class ReportQueryConsolidationTest extends PositionTestCase
{
    public function test_low_stock_counts_cover_the_filtered_scope_and_supply_the_page_total(): void
    {
        $this->postOpeningStock($this->stockProduct, $this->warehouseA, '10', '2', '2026-10-01', 'LOT-L', '2026-12-01');
        $query = app(LowStockReportQuery::class);
        $filters = ['from' => '2026-10-01', 'to' => '2026-10-10', 'per_page' => 1];
        $second = $this->assertScopeReads('stock_alerts', 2, fn () => $query->execute($this->company, ['page' => 2] + $filters));

        $this->assertSame(['low_stock_count' => 1, 'out_of_stock_count' => 1, 'total_alert_count' => 2], $second->totals);
        $this->assertSame(['current_page' => 2, 'per_page' => 1, 'total' => 2, 'last_page' => 2], $second->pagination);
        $this->assertSame([$this->stockProduct->id], array_column($second->rows, 'product_id'));
        $this->assertSame('0.000000', $second->rows[0]['shortage_quantity']);
        $first = app(ReportRegistry::class)->executeForCsv($this->company, 'inventory.low-stock', $filters, null);
        $this->assertSame($second->totals, $first->totals);
        $this->assertSame([$this->product->id], array_column($first->rows, 'product_id'));
        $this->assertSame('out', $first->rows[0]['stock_status']);

        $out = $query->execute($this->company, ['status' => 'out', 'page' => 2] + $filters);
        $this->assertSame([], $out->rows);
        $this->assertSame(['low_stock_count' => 0, 'out_of_stock_count' => 1, 'total_alert_count' => 1], $out->totals);
        $this->assertSame(1, $out->pagination['total']);
        $empty = $query->execute($this->company, ['status' => 'low', 'warehouse_id' => $this->warehouseB->id] + $filters);
        $this->assertSame(['low_stock_count' => 0, 'out_of_stock_count' => 0, 'total_alert_count' => 0], $empty->totals);
        $this->assertSame(0, $empty->pagination['total']);
        $this->assertSame(1, $empty->pagination['last_page']);
    }

    public function test_check_totals_keep_independent_key_order_cutoff_and_fresh_source_permissions(): void
    {
        $incoming = $this->check();
        $issued = $this->check('outgoing');
        $receive = app(ReceiveCheckAction::class);
        $receive->execute($this->company, $this->owner, ['currency_code' => 'ILS', 'exchange_rate' => '1', 'amount' => '4.56'] + $this->checkIntent());
        foreach (['0.11', '0.08'] as $amount) {
            $receive->execute($this->company, $this->owner, ['amount' => $amount] + $this->checkIntent());
        }
        $this->event($incoming, 'deposit', '3.50', '2026-10-03');
        $this->event($incoming, 'clear', '3.50', '2026-10-20');
        $query = app(CheckRegisterReportQuery::class);
        $filters = ['from' => '2026-10-04', 'to' => '2026-10-10', 'status' => 'due', 'per_page' => 1, 'page' => 2];
        $full = $this->assertScopeReads('check_register', 2, fn () => $query->execute($this->company, $filters));
        $summary = $this->assertScopeReads('check_register', 1, fn () => $query->executeTotals($this->company, $filters));

        $this->assertSame([
            'currency_totals' => ['ILS' => '4.560000', 'USD' => '200.190000'],
            'status_counts' => ['deposited' => 1, 'issued' => 1, 'received' => 3],
            'total_checks' => 5,
        ], $full->totals);
        $this->assertSame(5, $full->pagination['total']);
        $this->assertSame([$issued->id], array_column($full->rows, 'check_id'));
        $this->assertSame($full->totals, $summary->totals);
        $this->assertSame([], $summary->rows);
        $this->assertNull($summary->pagination);
        $empty = $query->execute($this->company, ['status' => 'cleared'] + $filters);
        $this->assertSame(['currency_totals' => [], 'status_counts' => [], 'total_checks' => 0], $empty->totals);
        $this->assertSame([], $empty->rows);

        $role = Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail();
        $role->revokePermissionTo('purchasing.cost.view');
        $visible = $query->executeTotals($this->company, $filters);
        $this->assertSame([
            'currency_totals' => ['ILS' => '4.560000', 'USD' => '100.190000'],
            'status_counts' => ['deposited' => 1, 'received' => 3],
            'total_checks' => 4,
        ], $visible->totals);
        $csv = app(ReportRegistry::class)->executeForCsv($this->company, 'money.checks', $filters, null);
        $this->assertSame($visible->totals, $csv->totals);
        $this->assertSame(['ILS'], array_column($csv->rows, 'currency_code'));
        $role->revokePermissionTo('money.check.view');
        $this->expectException(AuthorizationException::class);
        $query->executeTotals($this->company, $filters);
    }

    public function test_movement_totals_follow_visibility_and_period_while_balances_include_prior_history(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل', 'active' => true, 'created_by' => $this->owner->id]);
        foreach (['2026-10-01' => '20.50', '2026-10-05' => '10.23'] as $date => $amount) {
            app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id, 'payment_date' => $date, 'currency_code' => 'USD', 'amount' => $amount,
                'exchange_rate' => '3.1234', 'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id,
                'idempotency_key' => 'receipt-'.$date, 'allocations' => [],
            ]);
        }
        $payment = app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'payment_date' => '2026-10-03', 'currency_code' => 'USD', 'amount' => '2.34',
            'exchange_rate' => '3.1234', 'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id,
            'idempotency_key' => 'vendor-payment', 'allocations' => [],
        ]);
        app(ReverseVendorPaymentAction::class)->execute($payment, $this->owner, 'Late reversal', '2026-10-06');
        $query = app(MoneyMovementReportQuery::class);
        $filters = ['money_account_id' => $this->usdCashAccount->id, 'from' => '2026-10-03', 'to' => '2026-10-05', 'per_page' => 1];
        [$second, $sql] = $this->readWithQueries(fn () => $query->execute($this->company, ['page' => 2] + $filters));
        $reads = array_filter($sql, static fn (string $query): bool => str_contains($query, 'posting_lines'));
        $this->assertCount(2, $reads);
        $totals = array_filter($reads, static fn (string $query): bool => str_contains($query, 'total_debit_base'));
        $this->assertCount(1, $totals);
        $this->assertDoesNotMatchRegularExpression('/\bover\s*\(/i', array_values($totals)[0]);
        $this->assertCount(1, array_filter($reads, static fn (string $query): bool => str_contains($query, 'has_hidden_history')));
        $this->assertSame([
            'total_debit_base' => '31.952382', 'total_credit_base' => '7.308756',
            'net_movement_base' => '24.643626', 'records_count' => 2,
        ], $second->totals);
        $this->assertSame(['current_page' => 2, 'per_page' => 1, 'total' => 2, 'last_page' => 2], $second->pagination);
        $this->assertSame(['2026-10-05'], array_column($second->rows, 'posting_date'));
        $this->assertSame('88.673326', $second->rows[0]['running_base']);
        $this->assertSame('28.390000', $second->rows[0]['running_currency']);
        $first = $query->execute($this->company, $filters);
        $this->assertSame($second->totals, $first->totals);
        $this->assertSame(['2026-10-03'], array_column($first->rows, 'posting_date'));
        $this->assertTrue($first->rows[0]['is_reversed']);
        $pastEnd = $query->execute($this->company, ['page' => 3] + $filters);
        $this->assertSame([], $pastEnd->rows);
        $this->assertSame($second->totals, $pastEnd->totals);
        $empty = $query->execute($this->company, ['from' => '2026-10-04', 'to' => '2026-10-04'] + $filters);
        $this->assertSame([
            'total_debit_base' => '0.000000', 'total_credit_base' => '0.000000',
            'net_movement_base' => '0.000000', 'records_count' => 0,
        ], $empty->totals);
        $this->assertSame(1, $empty->pagination['last_page']);

        Role::where('company_id', $this->company->id)->where('name', 'Owner')->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $visible = app(ReportRegistry::class)->executeForCsv($this->company, 'money.movements', ['to' => '2026-10-06'] + $filters, null);
        $this->assertSame([
            'total_debit_base' => '31.952382', 'total_credit_base' => '0.000000',
            'net_movement_base' => '31.952382', 'records_count' => 1,
        ], $visible->totals);
        $this->assertSame(['2026-10-05'], array_column($visible->rows, 'posting_date'));
        $this->assertNull($visible->rows[0]['running_base']);
        $this->assertNull($visible->rows[0]['running_currency']);
    }

    /** @param callable():ReportResult $read */
    private function assertScopeReads(string $marker, int $expected, callable $read): ReportResult
    {
        [$result, $sql] = $this->readWithQueries($read);
        $this->assertCount($expected, array_filter($sql, static fn (string $query): bool => str_contains($query, $marker)), $marker);

        return $result;
    }

    /**
     * @param  callable():ReportResult  $read
     * @return array{ReportResult, list<string>}
     */
    private function readWithQueries(callable $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $read();

            return [$result, array_column(DB::getQueryLog(), 'query')];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
