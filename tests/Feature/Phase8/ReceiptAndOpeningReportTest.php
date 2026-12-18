<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Purchasing\AllocateLandedCostAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\VoidPurchaseAction;
use App\Application\Reporting\Exceptions\ReportingException;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Models\Expense;
use App\Models\LandedCostAllocation;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\TaxRate;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReceiptAndOpeningReportTest extends TradeTestCase
{
    private function freeDraft(string $date): Purchase
    {
        return app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_date' => $date, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'lines' => [['product_id' => $this->product->id, 'quantity' => '3', 'unit_cost' => '0']],
        ]);
    }

    private function csv(string $key, array $filters = []): array
    {
        $body = $this->get(route('reports.export', ['reportKey' => $key, 'filters' => $filters]))->assertOk()->streamedContent();
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, substr($body, 3));
        rewind($stream);
        fgetcsv($stream, escape: '');
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    public static function receiptReports(): iterable
    {
        yield ['purchases.price-history'];
        yield ['vendors.price-history'];
        yield ['inventory.vendor-products'];
    }

    #[DataProvider('receiptReports')]
    public function test_posted_receipts_include_free_and_capitalized_freight_in_rows_and_csv(string $key): void
    {
        $void = $this->createAndPostPurchase();
        app(VoidPurchaseAction::class)->execute($void, $this->owner, 'Wrong delivery', '2026-10-02');
        $paid = $this->createAndPostPurchase(['purchase_date' => '2026-10-03']);
        $expense = app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $this->landedCategory->id, 'expense_date' => '2026-10-04',
            'classification' => Expense::CLASSIFICATION_LANDED_COST, 'description' => 'Freight',
            'currency_code' => 'ILS', 'amount' => '12', 'exchange_rate' => '1',
            'payment_method' => 'cash', 'money_account_id' => $this->cashAccount->id, 'idempotency_key' => 'receipt-freight',
        ]);
        $draft = $this->freeDraft('2026-10-05');
        app(AllocateLandedCostAction::class)->execute($draft, $expense, LandedCostAllocation::METHOD_QUANTITY, $this->owner);
        $freight = app(PostPurchaseAction::class)->execute($draft->fresh(), $this->owner);
        $free = app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-06'), $this->owner);
        $this->freeDraft('2026-10-07');
        $this->assertNotNull($freight->posting_batch_id);
        $this->assertNull($free->posting_batch_id);

        $registry = app(ReportRegistry::class);
        $result = $registry->execute($this->company, $key, ['vendor_id' => $this->vendor->id]);
        $csv = $this->csv($key, ['vendor_id' => $this->vendor->id]);
        if ($key === 'inventory.vendor-products') {
            $this->assertSame(1, $result->totals['records_count']);
            $this->assertSame(3, $result->rows[0]['purchase_count']);
            $this->assertSame('16.000000', $result->rows[0]['total_quantity_base']);
            $this->assertSame('100.000000', $result->totals['total_spend']);
            $this->assertSame('2026-10-06', $result->rows[0]['last_purchase_date']);
            $this->assertCount(1, $csv);
            $this->assertSame('3', $csv[0][3]);
            $this->assertSame('16.000000', $csv[0][4]);
        } else {
            $numbers = [$free->purchase_number, $freight->purchase_number, $paid->purchase_number];
            $this->assertSame($numbers, array_column($result->rows, 'purchase_number'));
            $this->assertSame($numbers, array_column($csv, 0));
            $this->assertSame('0.000000', $result->rows[0][$key === 'vendors.price-history' ? 'unit_price' : 'commercial_unit_price']);
            if ($key === 'purchases.price-history') {
                $this->assertSame('4.000000', $result->rows[1]['inventory_unit_cost_base']);
            }
        }
        $beforeFree = $registry->execute($this->company, $key, ['vendor_id' => $this->vendor->id, 'period' => [
            'preset' => 'custom', 'start_date' => '2026-10-01', 'end_date' => '2026-10-05',
        ]]);
        $this->assertSame(2, $beforeFree->rows[0]['purchase_count'] ?? count($beforeFree->rows));
    }

    #[DataProvider('receiptReports')]
    public function test_nonzero_receipt_with_missing_batch_and_zeroed_header_fails_closed(string $key): void
    {
        $purchase = $this->createAndPostPurchase();
        DB::table('purchases')->where('id', $purchase->id)->update(['posting_batch_id' => null, 'grand_total_base' => '0', 'grand_total_currency' => '0']);
        $this->expectException(ReportingException::class);
        app(ReportRegistry::class)->execute($this->company, $key, ['vendor_id' => $this->vendor->id]);
    }

    public function test_free_receipt_respects_cost_permissions_and_company_context(): void
    {
        app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-06'), $this->owner);
        $this->createAndPostPurchase();
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        $this->activateUser($this->owner);
        $viewer = $this->customActor(['reports.inventory.view', 'inventory.stock.view', 'purchasing.purchase.view', 'reports.purchases.view', 'vendors.view']);
        $this->activateUser($viewer);
        $registry = app(ReportRegistry::class);
        $result = $registry->execute($this->company, 'inventory.vendor-products', []);
        $this->assertCount(1, $result->rows);
        $this->assertNull($result->rows[0]['total_spend_base']);
        $this->assertArrayNotHasKey('total_spend', $result->totals);
        $row = $this->csv('inventory.vendor-products')[0];
        $this->assertCount(6, $row);
        $this->assertNotContains('100.000000', $row);
        foreach (['purchases.price-history', 'vendors.price-history'] as $key) {
            $this->get(route('reports.export', ['reportKey' => $key]))->assertForbidden();
        }
        $this->expectException(AuthorizationException::class);
        $registry->execute($other, 'inventory.vendor-products', []);
    }

    #[DataProvider('receiptReports')]
    public function test_filtered_receipts_ignore_unrelated_purchases_and_returns(string $key): void
    {
        $outside = $this->createAndPostPurchase();
        $return = $this->createAndPostReturn($outside);
        $free = app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-06'), $this->owner);
        DB::table('purchase_returns')->where('id', $return->id)->update(['posting_batch_id' => null]);
        DB::table('purchases')->where('id', $outside->id)->update(['posting_batch_id' => null]);
        $filters = ['vendor_id' => $this->vendor->id, 'period' => ['preset' => 'custom', 'start_date' => '2026-10-06', 'end_date' => '2026-10-06']];
        $result = app(ReportRegistry::class)->execute($this->company, $key, $filters);
        $this->assertCount(1, $result->rows);
        if ($key === 'inventory.vendor-products') {
            $this->assertSame('3.000000', $result->rows[0]['total_quantity_base']);
        } else {
            $this->assertSame($free->purchase_number, $result->rows[0]['purchase_number']);
        }
        $this->assertCount(1, $this->csv($key, $filters));
    }

    #[DataProvider('receiptReports')]
    public function test_free_receipt_requires_its_own_stock_movement(string $key): void
    {
        $first = app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-05'), $this->owner);
        $second = app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-06'), $this->owner);
        DB::table('purchase_lines')->where('purchase_id', $second->id)->update(['stock_movement_id' => $first->lines()->firstOrFail()->stock_movement_id]);
        $this->expectException(ReportingException::class);
        app(ReportRegistry::class)->execute($this->company, $key, ['vendor_id' => $this->vendor->id]);
    }

    #[DataProvider('receiptReports')]
    public function test_paid_receipt_rejects_another_purchases_batch(string $key): void
    {
        $first = $this->createAndPostPurchase();
        $second = $this->createAndPostPurchase();
        DB::table('purchases')->where('id', $second->id)->update(['posting_batch_id' => $first->posting_batch_id]);
        $this->expectException(ReportingException::class);
        app(ReportRegistry::class)->execute($this->company, $key, ['vendor_id' => $this->vendor->id]);
    }

    public function test_free_receipt_rejects_nonzero_tax_without_a_tax_account(): void
    {
        $free = app(PostPurchaseAction::class)->execute($this->freeDraft('2026-10-06'), $this->owner);
        DB::table('purchase_lines')->where('purchase_id', $free->id)->update(['line_tax' => '0.000001']);
        $this->expectException(ReportingException::class);
        app(ReportRegistry::class)->execute($this->company, 'inventory.vendor-products', []);
    }

    public static function positionReports(): iterable
    {
        yield ['sales.unpaid', 'customer', null];
        yield ['customers.overdue', 'customer', null];
        yield ['customers.aging', 'customer', 'total_outstanding'];
        yield ['purchases.unpaid', 'vendor', null];
        yield ['vendors.aging', 'vendor', 'gross_open'];
    }

    #[DataProvider('positionReports')]
    public function test_opening_debt_has_no_warehouse(string $key, string $side, ?string $aging): void
    {
        $branch = Warehouse::create(['public_id' => (string) Str::ulid(), 'company_id' => $this->company->id,
            'code' => 'BR', 'name_ar' => 'فرع', 'name_en' => 'Branch', 'is_active' => true, 'is_default' => false, 'created_by' => $this->owner->id]);
        $this->createAndPostPurchase();
        if ($side === 'customer') {
            $this->createAndPostSalesInvoice(['warehouse_id' => $this->warehouse->id, 'due_date' => '2026-10-02']);
        }
        app(PostOpeningTradeItemAction::class)->execute($this->company, $side,
            $side === 'customer' ? $this->defaultCustomer->id : $this->vendor->id,
            '2026-10-04', '75', 'ILS', '1', $this->owner, 'opening-'.$side, 'OP-1', '2026-10-05');
        $registry = app(ReportRegistry::class);
        $all = $registry->execute($this->company, $key, []);
        $this->assertSame('175.000000', $aging ? $all->totals['currencies']['ILS'][$aging] : $all->totals['outstanding_by_currency']['ILS']);
        $this->assertSame($aging ? 1 : 2, $all->pagination['total']);
        $early = $registry->execute($this->company, $key, ['period' => [
            'preset' => 'custom', 'start_date' => '2026-10-01', 'end_date' => '2026-10-03',
        ]]);
        $this->assertSame('100.000000', $early->rows[0][$aging ?? 'outstanding_currency']);
        $filters = ['warehouse_id' => $this->warehouse->id];
        $main = $registry->execute($this->company, $key, $filters);
        $this->assertSame(1, $main->pagination['total']);
        $this->assertSame('100.000000', $main->rows[0][$aging ?? 'outstanding_currency']);
        $csv = $this->csv($key, $filters);
        $this->assertCount(1, $csv);
        $this->assertContains('100.000000', $csv[0]);
        $empty = $registry->execute($this->company, $key, ['warehouse_id' => $branch->id]);
        $this->assertSame([], $empty->rows);
        $this->assertSame([], $empty->totals[$aging ? 'currencies' : 'outstanding_by_currency']);
        if ($aging) {
            $this->assertSame(0, $empty->totals[$side.'_count']);
        }
    }

    public function test_free_receipts_batch_tax_and_stock_checks_and_reject_corruption_on_the_second_page(): void
    {
        $tax = TaxRate::create([
            'company_id' => $this->company->id, 'code' => 'FREE16', 'name_ar' => 'ضريبة', 'name_en' => 'Tax',
            'rate' => '16.000000', 'calculation' => 'exclusive', 'active' => true,
            'purchase_tax_account_id' => DB::table('ledger_accounts')->where('company_id', $this->company->id)
                ->where('system_key', 'tax_input')->firstOrFail()->id,
        ]);
        $registry = app(ReportRegistry::class);
        $baseline = [];
        for ($i = 1; $i <= 105; $i++) {
            $free = $this->createAndPostPurchase(['lines' => [['unit_cost' => '0', 'tax_rate_id' => $tax->id]]]);
            if (! in_array($i, [1, 100, 105], true)) {
                continue;
            }
            foreach (self::receiptReports() as [$key]) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $result = $registry->execute($this->company, $key, ['vendor_id' => $this->vendor->id]);
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                    DB::flushQueryLog();
                }
                $this->assertSame($i, $result->rows[0]['purchase_count'] ?? $result->pagination['total']);
                $baseline[$key] ??= count($queries);
                $this->assertLessThanOrEqual($baseline[$key] + ($i > 100 ? 9 : 1), count($queries), $key);
                $this->assertCount($i > 100 ? 2 : 1, array_filter($queries, fn ($q) => str_contains($q['query'], 'from `stock_movements`')));
                foreach ($queries as $query) {
                    $this->assertStringNotContainsString('`p`.`id` in (', $query['query']);
                }
            }
        }
        DB::table('stock_movements')->where('source_type', 'purchase')->where('source_id', $free->id)
            ->update(['value_delta_base' => '0.000001']);
        $this->expectException(ReportingException::class);
        $registry->execute($this->company, 'inventory.vendor-products', []);
    }

    public function test_product_filter_still_validates_sibling_lot_provenance(): void
    {
        $other = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'سلعة أخرى', 'name_en' => 'Other', 'sku' => 'OTHER', 'product_type' => Product::TYPE_STOCK,
            'track_stock' => true, 'track_expiry' => true, 'base_unit_id' => $this->unit->unit_id,
        ], $this->owner->id);
        $unit = $other->productUnits()->firstOrFail();
        $free = $this->createAndPostPurchase(['lines' => [
            ['unit_cost' => '0'],
            ['product_id' => $other->id, 'quantity' => '3', 'unit_cost' => '0', 'lots' => [
                ['product_unit_id' => $unit->id, 'lot_number' => 'A', 'expiry_date' => '2027-01-01', 'quantity' => '1'],
                ['product_unit_id' => $unit->id, 'lot_number' => 'B', 'expiry_date' => '2027-02-01', 'quantity' => '2'],
            ]],
        ]]);
        $registry = app(ReportRegistry::class);
        $filters = ['product_id' => $this->product->id];
        $this->assertCount(1, $registry->execute($this->company, 'inventory.vendor-products', $filters)->rows);
        $this->assertSame(1, DB::table('inventory_lots')->where('source_id', $free->id)->where('lot_number', 'B')
            ->update(['lot_number' => 'WRONG']));
        $this->expectException(ReportingException::class);
        $registry->execute($this->company, 'inventory.vendor-products', $filters);
    }
}
