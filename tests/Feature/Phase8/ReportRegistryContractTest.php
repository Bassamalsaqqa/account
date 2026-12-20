<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Expenses\ReverseExpenseAction;
use App\Actions\Inventory\AdjustStockAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Money\PostMoneyTransferAction;
use App\Actions\Money\ReceiveCheckAction;
use App\Actions\Money\ReverseMoneyTransferAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Actions\Purchasing\AllocateLandedCostAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\CreatePurchaseReturnDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Presentation\ReportSummary;
use App\Application\Reporting\Support\CsvCellFormatter;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Livewire\Pages\Reporting\ReportView;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Dom\HTMLDocument;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Depends;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class ReportRegistryContractTest extends TradeTestCase
{
    /** @var array<string, array<string, mixed>> */
    private static array $recordedContractResults = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$recordedContractResults = [];
    }

    protected Warehouse $branchWarehouse;

    protected Product $expiryProduct;

    protected Product $lowStockProduct;

    protected ProductCategory $mainCategory;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_registry_contains_exactly_69_canonical_definitions(): void
    {
        $registry = app(ReportRegistry::class);
        $all = $registry->all();
        $this->assertCount(69, $all, 'Registry must contain exactly 69 definitions.');

        foreach ($all as $key => $def) {
            $this->assertNotEmpty($def['key'], "Definition {$key} must have key.");
            $this->assertTrue(class_exists($def['query']), "Query class {$def['query']} for {$key} must exist.");
            $this->assertNotEmpty($def['columns'], "Definition {$key} must declare columns.");
            $this->assertNotEmpty($def['permissions'], "Definition {$key} must declare permissions.");
            $this->assertIsArray($def['filters'], "Definition {$key} must declare filters array.");
            foreach ($def['columns'] as $column) {
                if (preg_match('/(?:name|sku|code|number|description|reference|period|date)$/D', $column['key'])) {
                    $this->assertSame('text', $column['type'], "Identifier {$key}.{$column['key']} must be text.");
                }
            }
        }
    }

    public function test_sales_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'sales.summary',
            'sales.by-period',
            'sales.by-customer',
            'sales.by-product',
            'sales.by-category',
            'sales.gross-profit',
            'sales.discounts',
            'sales.returns',
            'sales.unpaid',
            'sales.price-history',
        ];

        foreach ($keys as $key) {
            $this->assertVariantSatisfiesContract($key);
        }
    }

    public function test_customers_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'customers.balances' => [],
            'customers.statement' => ['customer_id' => $this->defaultCustomer->id],
            'customers.aging' => [],
            'customers.overdue' => [],
            'customers.top' => [],
            'customers.buying-history' => ['customer_id' => $this->defaultCustomer->id],
            'customers.product-history' => ['customer_id' => $this->defaultCustomer->id],
        ];

        foreach ($keys as $key => $filters) {
            $this->assertVariantSatisfiesContract($key, $filters);
        }
    }

    public function test_purchases_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'purchases.summary',
            'purchases.by-period',
            'purchases.by-vendor',
            'purchases.by-product',
            'purchases.returns',
            'purchases.unpaid',
            'purchases.price-history',
        ];

        foreach ($keys as $key) {
            $this->assertVariantSatisfiesContract($key);
        }
    }

    public function test_vendors_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'vendors.balances' => [],
            'vendors.statement' => ['vendor_id' => $this->vendor->id],
            'vendors.aging' => [],
            'vendors.purchase-history' => ['vendor_id' => $this->vendor->id],
            'vendors.product-history' => ['vendor_id' => $this->vendor->id],
            'vendors.price-history' => ['vendor_id' => $this->vendor->id],
        ];

        foreach ($keys as $key => $filters) {
            $this->assertVariantSatisfiesContract($key, $filters);
        }
    }

    public function test_inventory_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'inventory.stock',
            'inventory.by-warehouse',
            'inventory.movements',
            'inventory.valuation',
            'inventory.low-stock',
            'inventory.adjustments',
            'inventory.cost-history',
            'inventory.vendor-products',
            'inventory.transfers',
            'inventory.expiry',
        ];

        foreach ($keys as $key) {
            $this->assertVariantSatisfiesContract($key);
        }
    }

    public function test_money_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'money.balances' => [],
            'money.movements' => ['money_account_id' => $this->ilsCashAccount->id],
            'money.receipts' => [],
            'money.vendor-payments' => [],
            'money.transfers' => [],
            'money.checks' => [],
            'money.cash' => [],
            'money.bank' => [],
            'money.incoming-checks' => [],
            'money.outgoing-checks' => [],
            'money.due-checks' => [],
            'money.returned-checks' => [],
        ];

        foreach ($keys as $key => $filters) {
            $this->assertVariantSatisfiesContract($key, $filters);
        }
    }

    public function test_expenses_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'expenses.summary',
            'expenses.detail',
            'expenses.by-period',
            'expenses.by-category',
            'expenses.by-currency',
            'expenses.trend',
            'expenses.fuel',
            'expenses.delivery',
            'expenses.transport',
        ];

        foreach ($keys as $key) {
            $this->assertVariantSatisfiesContract($key);
        }
    }

    public function test_payroll_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $keys = [
            'payroll.summary' => [],
            'payroll.payments' => [],
            'payroll.advances' => [],
            'payroll.statement' => ['employee_id' => $this->employee->id],
            'payroll.unpaid' => [],
            'payroll.outstanding-advances' => [],
            'payroll.salary-history' => ['employee_id' => $this->employee->id],
        ];

        foreach ($keys as $key => $filters) {
            $this->assertVariantSatisfiesContract($key, $filters);
        }
    }

    public function test_profit_family_contract(): void
    {
        $this->seedComprehensiveHistory();
        $this->assertVariantSatisfiesContract('profit');
    }

    #[Depends('test_sales_family_contract')]
    #[Depends('test_customers_family_contract')]
    #[Depends('test_purchases_family_contract')]
    #[Depends('test_vendors_family_contract')]
    #[Depends('test_inventory_family_contract')]
    #[Depends('test_money_family_contract')]
    #[Depends('test_expenses_family_contract')]
    #[Depends('test_payroll_family_contract')]
    #[Depends('test_profit_family_contract')]
    public function test_all_69_variants_covered_and_artifact_generated(): void
    {
        $registry = app(ReportRegistry::class);
        $expectedKeys = array_keys($registry->all());
        $recordedKeys = array_keys(self::$recordedContractResults);

        sort($expectedKeys);
        sort($recordedKeys);

        $this->assertCount(69, $recordedKeys, 'Contract suite must cover all 69 variants in the current run.');
        $this->assertSame($expectedKeys, $recordedKeys, 'Contract suite must cover every one of the 69 variants with zero omissions.');

        $targetDir = base_path('.ai/delegations/phase8-architect-correction01');
        if (! is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        $filePath = $targetDir.'/registry-contract-results.json';
        $payload = [
            'total_variants' => 69,
            'passed_variants' => count(self::$recordedContractResults),
            'failed_variants' => 0,
            'verified_at' => Carbon::now()->toIso8601String(),
            'covered_keys' => $recordedKeys,
            'variants' => self::$recordedContractResults,
        ];
        file_put_contents($filePath, (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function test_representative_family_lower_privilege_and_cost_redaction(): void
    {
        $this->seedComprehensiveHistory();
        $registry = app(ReportRegistry::class);

        $viewer = $this->createMemberWithPermissions([
            'reports.inventory.view',
            'inventory.stock.view',
            'reports.expenses.view',
            'money.expense.view',
        ]);
        $this->activateUser($viewer);

        // 1. Inventory Transfers: unit_cost_base must be null and cost_redacted true
        $transResult = $registry->execute($this->company, 'inventory.transfers', []);
        $this->assertTrue($transResult->meta['cost_redacted'] ?? false, 'Transfers meta must indicate cost_redacted.');
        foreach ($transResult->rows as $row) {
            $this->assertNull($row['unit_cost_base'], 'unit_cost_base must be null for restricted viewer.');
        }

        // 2. Expenses Summary: landed cost clearing base must not be exposed in totals
        $expResult = $registry->execute($this->company, 'expenses.summary', []);
        $this->assertTrue($expResult->meta['cost_redacted'] ?? false, 'Expenses meta must indicate cost_redacted.');
        $this->assertArrayNotHasKey('landed_cost_clearing_base', $expResult->totals, 'Landed cost clearing must be omitted from totals.');
    }

    public function test_representative_family_permission_denial_and_fresh_revocation(): void
    {
        $this->seedComprehensiveHistory();
        $registry = app(ReportRegistry::class);

        $viewer = $this->createMemberWithPermissions(['reports.sales.view', 'sales.invoice.view']);
        $this->activateUser($viewer);

        // Allowed initially
        $res = $registry->execute($this->company, 'sales.summary', []);
        $this->assertNotEmpty($res->rows);

        // Revoke reports.sales.view
        /** @var Role $role */
        $role = $viewer->roles->first();
        $role->revokePermissionTo('reports.sales.view');
        $viewer->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->expectException(AuthorizationException::class);
        $registry->execute($this->company, 'sales.summary', []);
    }

    public function test_cross_company_denial(): void
    {
        $this->seedComprehensiveHistory();
        $registry = app(ReportRegistry::class);

        $otherOwner = User::factory()->create();
        app(CompanyContext::class)->clear();
        $otherCompany = app(CreateCompanyAction::class)->execute($otherOwner, [
            'name_ar' => 'شركة أجنبية',
            'base_currency_code' => 'USD',
        ]);

        $this->actingAs($otherOwner);
        app(CompanyContext::class)->setCompany($otherCompany, $otherOwner);

        $this->expectException(AuthorizationException::class);
        $registry->execute($this->company, 'sales.summary', []);
    }

    public function test_representative_localized_headers_and_labels_in_ar_and_en(): void
    {
        $this->seedComprehensiveHistory();
        $this->company->languages()->updateOrCreate(['locale' => 'en'], ['enabled' => true]);
        $registry = app(ReportRegistry::class);

        $sampleKeys = [
            'sales.summary',
            'customers.balances',
            'purchases.summary',
            'inventory.valuation',
            'money.balances',
            'expenses.summary',
            'payroll.summary',
            'profit',
        ];
        $originalLocale = app()->getLocale();
        try {
            foreach ($sampleKeys as $key) {
                app()->setLocale('ar');
                $titleAr = $registry->title($key);
                app()->setLocale('en');
                $titleEn = $registry->title($key);
                $this->assertNotEmpty($titleAr, "Arabic title for {$key} must not be empty.");
                $this->assertNotEmpty($titleEn, "English title for {$key} must not be empty.");
                $this->assertNotSame($titleAr, $titleEn, "Arabic and English titles for {$key} must be distinct.");
                foreach (['ar', 'en'] as $locale) {
                    $this->withSession(['locale' => $locale]);
                    app()->setLocale($locale);
                    $this->assertVariantSatisfiesContract($key);
                    $response = $this->get(route('reports.show', ['reportKey' => $key]));
                    $response->assertOk()->assertSee($registry->title($key));
                    $this->assertSame($locale, app()->getLocale());
                }
            }
        } finally {
            app()->setLocale($originalLocale);
        }
    }

    public function test_equal_and_partial_credits_at_other_parties_never_erase_what_is_due(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $this->activateUser($this->owner);
        $newParty = ['company_id' => $this->company->id, 'name_ar' => 'متجر ثان', 'name_en' => 'Other shop',
            'active' => true, 'created_by' => $this->owner->id];
        $customer = Customer::create($newParty);
        $vendor = Vendor::create($newParty);
        $this->createAndPostSalesInvoice(['currency_code' => 'USD', 'exchange_rate' => '3.5',
            'lines' => [['product_id' => null, 'item_description' => 'Service', 'quantity' => '1', 'unit_price' => '100']]]);
        $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.5']);
        foreach ([['40', '60.000000', '40.000000'], ['60', '0.000000', '100.000000']] as [$amount, $net, $advance]) {
            $data = ['currency_code' => 'USD', 'payment_method' => 'cash', 'payment_date' => '2026-10-20',
                'money_account_id' => $this->usdCashAccount->id, 'amount' => $amount, 'exchange_rate' => '3.5', 'allocations' => []];
            app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, $data + [
                'customer_id' => $customer->id, 'idempotency_key' => 'other-buyer-'.$amount,
            ]);
            app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, $data + [
                'vendor_id' => $vendor->id, 'idempotency_key' => 'other-vendor-'.$amount,
            ]);
            foreach (['customers.balances' => 'outstanding_by_currency', 'vendors.balances' => 'balance_by_currency'] as $key => $metric) {
                foreach ([1, 2, 3] as $page) {
                    $result = app(ReportRegistry::class)->execute($this->company, $key, ['currency_code' => 'USD', 'page' => $page, 'per_page' => 1]);
                    $this->assertSame($net, $result->totals[$metric]['USD']);
                    $this->assertSame('100.000000', $result->totals['due_by_currency']['USD']);
                    $this->assertSame($advance, $result->totals['advances_by_currency']['USD']);
                    foreach (['en', 'ar'] as $locale) {
                        app()->setLocale($locale);
                        $figures = app(ReportPresenter::class)->screenTotals($result, 'ILS');
                        $byKey = array_column($figures, null, 'key');
                        $this->assertSame(__('reports.net_position'), ReportSummary::label($key, $byKey[$metric]));
                        $this->assertSame('100.00 USD', ReportSummary::display($byKey['due_by_currency']));
                    }
                }
            }
        }
    }

    public function test_transfer_register_hides_realized_fx_from_rows_totals_and_every_csv_after_revocation(): void
    {
        $this->seedComprehensiveHistory();
        $key = 'money.transfers';
        $registry = app(ReportRegistry::class);
        $viewer = $this->createMemberWithPermissions(['reports.money.view', 'money.transfer.view', 'reports.financial.view']);
        $role = $viewer->roles()->sole();
        $this->assertInstanceOf(Role::class, $role);
        $before = $registry->execute($this->company, $key, ['status' => 'original']);
        $this->assertNotEquals('0', $before->totals['total_fx_gain_loss_base']);
        $this->assertArrayHasKey('fx_gain_loss_base', $before->rows[0]);
        $component = Livewire::test(ReportView::class, ['reportKey' => $key]);
        $this->assertContains('fx_gain_loss_base', array_column($component->viewData('columns'), 'key'));
        $role->revokePermissionTo('reports.financial.view');
        $component->call('$refresh');
        $this->assertNotContains('fx_gain_loss_base', array_column($component->viewData('columns'), 'key'));
        foreach ([[], ['status' => 'original'], ['status' => 'reversal'], ['page' => 99], ['from' => '2024-01-01', 'to' => '2024-02-01']] as $filters) {
            $result = $registry->execute($this->company, $key, $filters);
            $this->assertArrayNotHasKey('total_fx_gain_loss_base', $result->totals);
            foreach ($result->rows as $row) {
                $this->assertArrayNotHasKey('fx_gain_loss_base', $row);
                $this->assertArrayHasKey('from_amount', $row);
            }
            $params = ['reportKey' => $key, 'filters' => $filters];
            $this->get(route('reports.show', $params))->assertOk()->assertDontSee(__('reports.columns.fx_gain_loss_base'));
            $csv = $this->get(route('reports.export', $params))->assertOk()->streamedContent();
            $this->assertStringNotContainsString(__('reports.columns.fx_gain_loss_base'), $csv);
            $this->assertStringContainsString(__('reports.columns.from_amount'), $csv);
        }
        $role->givePermissionTo('reports.financial.view');
        $this->assertArrayHasKey('total_fx_gain_loss_base', $registry->execute($this->company, $key, [])->totals);
    }

    public function test_financial_permission_lost_during_source_lookup_blocks_the_whole_transfer_render(): void
    {
        $this->seedComprehensiveHistory();
        $viewer = $this->createMemberWithPermissions(['reports.money.view', 'money.transfer.view', 'reports.financial.view']);
        $role = $viewer->roles()->sole();
        $this->assertInstanceOf(Role::class, $role);
        $revoked = false;
        DB::listen(static function (QueryExecuted $event) use (&$revoked, $role): void {
            if (! $revoked && str_starts_with($event->sql, 'select ') && str_contains($event->sql, 'from `money_transfers` where')) {
                $revoked = true;
                $role->revokePermissionTo('reports.financial.view');
            }
        });
        $response = $this->get(route('reports.show', ['reportKey' => 'money.transfers', 'filters' => ['status' => 'original']]));
        $this->assertTrue($revoked);
        $response->assertForbidden()->assertDontSee(__('reports.totals.total_fx_gain_loss_base'));
    }

    public function test_mixed_unit_movements_lead_with_a_count_and_only_total_a_selected_product(): void
    {
        $weight = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'أرز', 'name_en' => 'Rice', 'sku' => 'RICE-KG',
            'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false,
            'base_unit_id' => Unit::where('company_id', $this->company->id)->where('code', 'kg')->sole()->id,
        ], $this->owner->id);
        foreach ([[$this->product, '2026-10-02'], [$weight, '2026-10-03']] as [$product, $date]) {
            app(PostOpeningStockAction::class)->execute(
                company: $this->company, product: $product, warehouse: $this->warehouse, quantity: Quantity::of('5'),
                unitCostBase: '2.000000', user: $this->owner, idempotencyKey: 'stock-'.$product->id, movementDate: $date,
            );
        }
        $this->createAndPostSalesInvoice(['issue_date' => '2026-10-03', 'lines' => [
            ['product_id' => $this->product->id, 'quantity' => '5', 'unit_price' => '3'],
        ]]);
        $this->createMemberWithPermissions(['reports.inventory.view', 'inventory.stock.view']);
        $key = 'inventory.movements';
        $dates = ['from' => '2026-10-03', 'to' => '2026-10-03'];
        $registry = app(ReportRegistry::class);
        $mixed = $registry->execute($this->company, $key, $dates);
        $this->assertSame(['5.000000', '-5.000000'], array_column($mixed->rows, 'quantity_delta_base'));
        $this->assertSame(['kg', 'piece'], array_column($mixed->rows, 'unit_code'));
        $this->assertSame('0.000000', $mixed->totals['net_quantity_delta']);
        foreach ([1, 2, 3] as $page) {
            $singlePage = $registry->execute($this->company, $key, $dates + ['page' => $page, 'per_page' => 1]);
            $this->assertSame(['movement_count' => 2], ReportSummary::comparableTotals($singlePage));
        }

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $kg = $locale === 'en' ? 'Kilogram' : 'كيلوغرام';
            $piece = $locale === 'en' ? 'Piece' : 'قطعة';
            foreach ([[null, 'movement_count', '2'], [$weight, 'net_quantity_delta', '5 '.$kg], [$this->product, 'net_quantity_delta', '-5 '.$piece]] as [$product, $metric, $expected]) {
                $params = ['reportKey' => $key, 'filters' => $product ? $dates + ['product_id' => $product->id] : $dates];
                $html = HTMLDocument::createFromString($this->get(route('reports.show', $params))->assertOk()->getContent(), LIBXML_NOERROR, 'UTF-8');
                $summary = $html->querySelector('section[aria-labelledby="report-summary-heading"]');
                $this->assertNotNull($summary);
                $this->assertSame(__('reports.totals.'.$metric), trim($summary->querySelector('dt')->textContent));
                $this->assertSame($expected, trim($summary->querySelector('dd')->textContent));
                if ($product === null) {
                    $this->assertStringContainsString(__('reports.movement_quantity_note'), $html->documentElement->textContent);
                    $this->assertCount(1, $summary->querySelectorAll('dd'));
                    $cells = $html->querySelectorAll('.merchant-table tbody td.td-end');
                    $this->assertStringContainsString($kg, $cells[0]->textContent);
                    $this->assertStringContainsString($piece, $cells[1]->textContent);
                    $csv = $this->get(route('reports.export', $params))->assertOk()->streamedContent();
                    $this->assertStringContainsString('RICE-KG', $csv);
                    $this->assertStringContainsString($this->product->sku, $csv);
                    $this->assertStringNotContainsString(__('reports.columns.value_delta_base'), $csv);
                    $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
                    $quantity = array_search(__('reports.columns.quantity_delta_base'), array_shift($rows), true);
                    $this->assertIsInt($quantity);
                    $this->assertSame(['5.000000', '-5.000000'], array_column($rows, $quantity));
                } else {
                    $this->assertStringNotContainsString(__('reports.movement_quantity_note'), $html->documentElement->textContent);
                }
            }
        }
    }

    public function test_stock_identity_for_each_group_and_each_movement_option_is_localized_even_without_cost_access(): void
    {
        $this->seedComprehensiveHistory();
        $this->createMemberWithPermissions(['reports.inventory.view', 'inventory.stock.view']);
        $key = 'inventory.by-warehouse';
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            foreach (['warehouse', 'product', ''] as $group) {
                $params = ['reportKey' => $key, 'filters' => ['grouping' => $group]];
                $report = app(ReportRegistry::class)->execute($this->company, $key, $params['filters']);
                $html = HTMLDocument::createFromString($this->get(route('reports.show', $params))->assertOk()->getContent(), LIBXML_NOERROR, 'UTF-8');
                $title = $html->querySelector('.merchant-table tbody td.td-primary');
                $this->assertNotNull($title);
                $this->assertStringContainsString($report->rows[0]['product_name'], $title->textContent);
                $unitName = DB::table('units')->where('company_id', $this->company->id)
                    ->where('code', $report->rows[0]['unit_code'])->value('name_'.$locale);
                $this->assertNotEmpty($unitName);
                $this->assertStringContainsString($unitName, $html->querySelector('.merchant-table tbody td.td-end')->textContent);
                if ($group === 'warehouse') {
                    $this->assertStringContainsString($report->rows[0]['warehouse_name'], $title->textContent);
                }
                $identity = $group === 'warehouse' ? 'warehouse_name' : 'product_name';
                foreach ([[], ['to' => '2020-01-31', 'from' => '2020-01-01']] as $dates) {
                    $csv = $this->get(route('reports.export', ['reportKey' => $key, 'filters' => $params['filters'] + $dates]))->assertOk()->streamedContent();
                    $header = str_getcsv(explode("\n", substr($csv, 3))[0], ',', '"', '');
                    $this->assertSame(__('reports.columns.'.$identity), $header[0]);
                    $this->assertStringNotContainsString(__('reports.columns.value_base'), $csv);
                }
            }
            foreach (['sale', 'sale_return', 'transfer_in', 'transfer_out', 'expiry_disposal', 'opening_balance', 'purchase', 'purchase_return'] as $status) {
                $page = Livewire::withQueryParams(['filters' => ['status' => $status]])->test(ReportView::class, ['reportKey' => 'inventory.movements']);
                $page->assertHasNoErrors()->assertSeeHtml('value="'.$status.'"');
                $label = __('inventory.type_'.$status);
                $this->assertSame($label, $page->viewData('scope')[__('reports.status')]);
                $page->assertSee($label)->assertDontSee('reports.options.'.$status)->call('resetFilters')->assertHasNoErrors();
                $this->assertArrayNotHasKey(__('reports.status'), $page->viewData('scope'));
            }
        }
    }

    public function test_expense_type_notice_matches_the_categories_in_rows_and_totals(): void
    {
        $this->seedComprehensiveHistory();
        $registry = app(ReportRegistry::class);
        $key = 'expenses.summary';
        $filters = ['grouping' => 'type'];
        $all = $registry->execute($this->company, $key, []);
        $types = $registry->execute($this->company, $key, $filters);
        $this->assertSame('625.000000', $all->totals['ordinary_operating_expense_base']);
        $this->assertSame('525.000000', $types->totals['ordinary_operating_expense_base']);
        $this->assertSame(['ILS' => '350.000000', 'USD' => '50.000000'], $types->totals['operating_currency_totals']);
        $this->assertSame(3, $types->totals['legs_count']);
        $this->assertEqualsCanonicalizing(['fuel', 'delivery', 'transport'], array_column($types->rows, 'category_code'));
        foreach (['en' => 'Rows and totals include only fuel, transport and delivery.',
            'ar' => 'تشمل الصفوف والإجماليات الوقود والنقل والتوصيل فقط.'] as $locale => $notice) {
            $this->withSession(['locale' => $locale]);
            $this->get(route('reports.show', ['reportKey' => $key, 'filters' => $filters]))->assertOk()->assertSee($notice);
            $this->get(route('reports.show', ['reportKey' => $key]))->assertOk()->assertDontSee($notice);
        }
    }

    public function test_expense_detail_defaults_to_operating_on_screen_in_queries_and_exports(): void
    {
        $this->seedComprehensiveHistory();
        $key = 'expenses.detail';
        $registry = app(ReportRegistry::class);
        $operating = $registry->execute($this->company, $key, ['status' => 'operating']);
        $landed = $registry->execute($this->company, $key, ['status' => 'landed_cost']);
        $this->assertNotEmpty($operating->rows);
        $this->assertNotEmpty($landed->rows);
        foreach ([[], ['status' => '']] as $filters) {
            $default = $registry->execute($this->company, $key, $filters);
            $this->assertSame($operating->rows, $default->rows);
            $this->assertSame($operating->totals, $default->totals);
            $this->assertArrayNotHasKey('landed_cost_clearing_base', $default->totals);
            $csv = $this->get(route('reports.export', ['reportKey' => $key, 'filters' => $filters]))->assertOk()->streamedContent();
            $this->assertStringContainsString($operating->rows[0]['expense_number'], $csv);
            $this->assertStringNotContainsString($landed->rows[0]['expense_number'], $csv);
        }
        foreach (['expenses.summary', 'expenses.by-currency'] as $summary) {
            $result = $registry->execute($this->company, $summary, []);
            $this->assertSame('operating', $result->filters['status']);
            $this->assertArrayNotHasKey('landed_cost_clearing_base', $result->totals);
            $this->assertSame($operating->totals['total_operating_base'], $result->totals['ordinary_operating_expense_base']);
        }
        $view = Livewire::test(ReportView::class, ['reportKey' => $key])
            ->assertSet('filters.status', 'operating')->assertSee($operating->rows[0]['expense_number'])
            ->assertDontSee($landed->rows[0]['expense_number']);
        $this->assertSame(__('reports.options.operating'), $view->viewData('scope')[__('reports.status')]);
        $view->set('filters.status', 'landed_cost')->call('applyFilters')->assertHasNoErrors()
            ->assertSee($landed->rows[0]['expense_number'])->assertDontSee($operating->rows[0]['expense_number'])
            ->call('resetFilters')->assertSet('filters.status', 'operating')->assertDontSee($landed->rows[0]['expense_number']);
    }

    public function test_report_download_names_and_answers_describe_the_applied_selection(): void
    {
        $this->seedComprehensiveHistory();
        foreach ([
            ['money.incoming-checks', 'grouping', 'outgoing', 'money-checks'],
            ['money.outgoing-checks', 'grouping', '', 'money-checks'],
            ['payroll.unpaid', 'status', 'paid', 'payroll-summary'],
            ['expenses.by-currency', 'grouping', 'type', 'expenses-summary'],
            ['sales.by-period', 'grouping', '', 'sales-summary'],
            ['money.incoming-checks', 'grouping', 'incoming', 'money-incoming-checks'],
        ] as [$key, $field, $value, $file]) {
            $component = Livewire::test(ReportView::class, ['reportKey' => $key])->set('filters.'.$field, $value)
                ->call('applyFilters')->assertHasNoErrors();
            $response = $this->get($component->viewData('exportUrl'))->assertOk()->assertDownload("report-{$file}.csv");
            $this->assertNotEmpty($response->streamedContent());
        }
        $page = Livewire::withQueryParams(['filters' => ['status' => 'landed_cost']])
            ->test(ReportView::class, ['reportKey' => 'expenses.detail'])->assertHasNoErrors();
        $this->assertNotEmpty($page->viewData('result')->rows);
        $this->assertSame('landed_cost_clearing_base', $page->viewData('totals')[0]['key']);
        $this->assertSame('50.000000', $page->viewData('totals')[0]['value']);
        $page->assertSee('50.00 ILS');
        $this->assertContains('landed_cost', $page->viewData('definition')['options']['status']);
        $this->createMemberWithPermissions(['reports.expenses.view', 'money.expense.view']);
        $this->get($page->viewData('exportUrl'))->assertForbidden();
    }

    public function test_grouped_identity_in_table_and_csv(): void
    {
        $this->seedComprehensiveHistory();
        $cases = [
            ['expenses.summary', 'currency', 'currency_code'],
            ['expenses.by-currency', 'category', 'category_name'],
            ['expenses.fuel', 'period', 'period'],
            ['expenses.by-category', 'trend', 'period'],
            ['expenses.trend', 'type', 'category_name'],
            ['expenses.by-period', 'fuel', 'category_name'],
            ['sales.gross-profit', 'by_product', 'product_name'],
        ];
        foreach (['sales.summary', 'purchases.summary'] as $key) {
            foreach (['daily', 'weekly', 'monthly'] as $grouping) {
                $cases[] = [$key, $grouping, 'period_key'];
            }
        }

        foreach ($cases as [$key, $grouping, $identity]) {
            $this->assertGroupedIdentity($key, $grouping, $identity);
        }
    }

    private function assertGroupedIdentity(string $key, string $grouping, string $identity): void
    {
        $filters = ['grouping' => $grouping];
        $params = ['reportKey' => $key, 'filters' => $filters];
        foreach (['en', 'ar'] as $locale) {
            $this->withSession(['locale' => $locale]);
            app()->setLocale($locale);
            $result = app(ReportRegistry::class)->execute($this->company, $key, $filters);
            $this->assertNotEmpty($result->rows);
            $row = $result->rows[0];
            $value = $identity === 'product_name' ? $row['product_name_'.$locale] : $row[$identity];
            $this->assertNotEmpty($value);
            $label = __('reports.columns.'.$identity);
            $this->assertNotSame('reports.columns.'.$identity, $label);

            $csv = $this->get(route('reports.export', $params))->assertOk()->streamedContent();
            [$header, $first] = explode("\n", substr($csv, 3));
            $this->assertSame($label, str_getcsv(trim($header), ',', '"', '')[0]);
            $cells = str_getcsv(trim($first), ',', '"', '');
            $this->assertSame($value, $cells[0]);
            if ($identity === 'product_name') {
                $this->assertSame($row['product_sku'], $cells[1]);
                $this->assertSame($row['revenue_base'], $cells[2]);
            } elseif ($identity === 'period_key') {
                $this->assertSame($row['tax_base'], end($cells));
            } else {
                $this->assertSame($row['total_amount'] ?? $row['total_base'], $cells[$identity === 'category_name' ? 2 : 1]);
            }

            $this->get(route('reports.show', $params))->assertOk()
                ->assertSeeInOrder(['<thead', e($label), '<tbody', e($value)], false);
        }
    }

    public function test_changing_or_clearing_a_group_uses_the_same_measure_and_identity_in_the_report_and_download(): void
    {
        $this->seedComprehensiveHistory();
        foreach ([
            ['sales.by-period', '', 'document_number', 'net_sales_base'],
            ['purchases.by-period', '', 'document_number', 'net_purchases_base'],
            ['expenses.by-currency', '', 'category_name', 'total_base'],
            ['expenses.by-currency', 'period', 'period', 'total_base'],
            ['expenses.by-period', 'currency', 'currency_code', 'total_amount'],
        ] as [$key, $grouping, $identity, $measure]) {
            $params = ['reportKey' => $key, 'filters' => ['grouping' => $grouping]];
            $result = app(ReportRegistry::class)->execute($this->company, $key, $params['filters']);
            $this->assertNotEmpty($result->rows);
            $this->assertMerchantAnswers($key, $result, $params['filters']);
            $view = HTMLDocument::createFromString($this->get(route('reports.show', $params))->assertOk()->getContent(), LIBXML_NOERROR, 'UTF-8');
            $url = $view->querySelector('[data-report-export]')?->getAttribute('href');
            $this->assertNotEmpty($url);
            $csv = $this->get($url)->assertOk()->streamedContent();
            [$header, $first] = explode("\n", substr($csv, 3));
            $this->assertSame(__('reports.columns.'.$identity), str_getcsv(trim($header), ',', '"', '')[0]);
            $row = str_getcsv(trim($first), ',', '"', '');
            $this->assertSame($result->rows[0][$identity], $row[0]);
            $this->assertContains($result->rows[0][$measure], $row);
        }
    }

    public function test_canonical_receipt_csv_exports_every_page_without_loss_or_duplication(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');
        $this->activateUser($this->owner);
        for ($i = 1; $i <= 101; $i++) {
            app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $this->defaultCustomer->id,
                'money_account_id' => $this->ilsCashAccount->id,
                'payment_date' => '2026-10-20',
                'payment_method' => 'cash',
                'amount' => '0.01',
                'exchange_rate' => '1',
                'idempotency_key' => 'c01-csv-page-'.$i,
            ]);
        }
        $registry = app(ReportRegistry::class);
        $presenter = app(ReportPresenter::class);
        $first = $registry->execute($this->company, 'money.receipts', ['per_page' => 100]);
        $second = $registry->execute($this->company, 'money.receipts', ['per_page' => 100, 'page' => 2]);
        $this->assertCount(100, $first->rows);
        $this->assertCount(1, $second->rows);
        $columns = $presenter->columns($registry->definition('money.receipts')['columns'], $first);
        $csv = $this->get(route('reports.export', ['reportKey' => 'money.receipts']))->assertOk()->streamedContent();
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $parsed = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $parsed[] = $row;
        }
        fclose($stream);
        $this->assertCount(102, $parsed);
        $this->assertSame(array_column($columns, 'label'), array_shift($parsed));
        foreach (array_merge($first->rows, $second->rows) as $index => $row) {
            $expected = [];
            foreach ($columns as $column) {
                $value = $presenter->value($row, $column['key']);
                $expected[] = $column['type'] === 'decimal' ? CsvCellFormatter::decimal($value) : CsvCellFormatter::text($value);
            }
            $this->assertSame($expected, $parsed[$index]);
        }
        $this->assertCount(101, array_unique(array_column($parsed, 0)));
    }

    /** @param array<string,mixed> $filters */
    private function assertMerchantAnswers(string $key, ReportResult $result, array $filters): void
    {
        $presenter = app(ReportPresenter::class);
        $base = (string) $this->company->base_currency_code;
        $originalLocale = app()->getLocale();
        try {
            foreach (['en', 'ar'] as $locale) {
                $this->withSession(['locale' => $locale]);
                app()->setLocale($locale);
                $html = $this->get(route('reports.show', ['reportKey' => $key, 'filters' => $filters]))->assertOk()->getContent();
                $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
                $this->assertSame($locale, app()->getLocale(), $key);
                $this->assertNotNull($document->querySelector('[data-report-scope]'), $key);
                $this->assertNotNull($document->querySelector('[data-report-export]'), $key);
                $rows = $document->querySelectorAll('table.merchant-table tbody tr');
                $this->assertCount(count($result->rows), $rows, $key);
                foreach ($rows as $index => $tr) {
                    $row = $result->rows[$index];
                    $measure = match (true) {
                        $result->reportType === 'expenses.summary' => isset($row['total_amount']) ? 'total_amount' : 'total_base',
                        in_array($key, ['customers.buying-history', 'vendors.purchase-history'], true)
                            && str_contains($row['event_type'], 'return') => 'returns_currency',
                        default => $presenter->mainMeasure($key),
                    };
                    $this->assertNotNull($measure, $key);
                    $this->assertArrayHasKey($measure, $row, $key);
                    $this->assertCount(1, $tr->querySelectorAll('td.td-end'), $key);
                    $this->assertCount(1, $tr->querySelectorAll('td.td-primary'), $key);
                    $cell = $tr->querySelector('td.td-end');
                    $this->assertNotNull($cell);
                    $amount = $presenter->displayValue($row, ['key' => $measure, 'type' => 'decimal']);
                    $this->assertSame($amount ?? __('reports.unavailable'), $cell->querySelector('bdi')?->textContent, $key.'.'.$measure);
                    $unit = $presenter->unit($result, $row, $measure);
                    if (isset($row['base_unit_name']) && $unit === $row['base_unit_name']) {
                        // The original DTO was localized before switching the HTTP request's language.
                        $names = DB::table('units')->where('company_id', $this->company->id)
                            ->where('code', $row['unit_code'])->sole(['name_ar', 'name_en']);
                        $unit = $locale === 'ar' ? ($names->name_ar ?: $names->name_en) : ($names->name_en ?: $names->name_ar);
                    }
                    if ($unit !== '') {
                        $this->assertStringContainsString($unit, $cell->textContent, $key.'.'.$measure);
                    }
                    $this->assertLessThanOrEqual(1, $tr->querySelectorAll('button[data-row-details-toggle]')->length, $key);
                }

                $figures = $document->querySelectorAll('section[aria-labelledby="report-summary-heading"] dt');
                $totals = $presenter->screenTotals($result, $base);
                $this->assertCount(count($totals), $figures, $key);
                $first = $document->querySelector('section[aria-labelledby="report-summary-heading"] > dl');
                foreach ($figures as $index => $label) {
                    $metric = $totals[$index];
                    $this->assertNotSame(__('reports.summary'), trim($label->textContent), $key.'.'.$metric['key']);
                    $this->assertNotSame('', trim($label->textContent), $key.'.'.$metric['key']);
                    $this->assertSame(ReportSummary::display($metric), trim($label->nextElementSibling->textContent), $key.'.'.$metric['key']);
                    if (in_array($metric['key'], ReportSummary::answers($result), true)) {
                        $this->assertTrue($first?->contains($label), $key.'.'.$metric['key']);
                    }
                }
                foreach ($document->querySelectorAll('main h1, main dt, main dd, main th, main label, main option, main td') as $node) {
                    $this->assertDoesNotMatchRegularExpression('/\b(?:reports|inventory|purchasing_documents)\.[a-z_]+/', $node->textContent, $key.' '.$locale);
                }
            }
        } finally {
            app()->setLocale($originalLocale);
            $this->withSession(['locale' => $originalLocale]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function assertVariantSatisfiesContract(string $key, array $filters = []): void
    {
        $registry = app(ReportRegistry::class);
        $presenter = app(ReportPresenter::class);
        $def = $registry->definition($key);

        $this->activateUser($this->owner);

        // 1. Direct query execution via registry
        $result = $registry->execute($this->company, $key, $filters);
        $this->assertInstanceOf(
            ReportResult::class,
            $result,
            "Execution for {$key} must return ReportResult."
        );

        $this->assertNotEmpty($result->rows, "Variant {$key} must return non-empty rows for canonical fixtures.");

        // 2. Validate columns and data types across ALL rows
        $checkedColumns = [];
        $columnTypes = [];
        // Nullable fields are explicit semantic contracts, not permission-independent exemptions.
        $nullableColumnsByReport = [
            'sales.gross-profit' => ['gross_margin'],
            'sales.by-product' => ['gross_margin', 'unit_name', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'],
            'sales.by-category' => ['gross_margin'],
            'sales.by-customer' => ['gross_margin', 'customer_code'],
            'customers.product-history' => ['last_purchased_date', 'unit_name', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'],
            'purchases.by-vendor' => ['vendor_code'],
            'purchases.by-product' => ['unit_name', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'],
            'vendors.product-history' => ['last_purchased_date', 'unit_name', 'unit_name_ar', 'unit_name_en', 'product_sku', 'product_name_ar', 'product_name_en'],
            'purchases.returns' => ['reason'],
            'sales.returns' => ['reason'],
            'inventory.movements' => ['reason'],
            'inventory.cost-history' => ['reason'],
            'inventory.stock' => ['warehouse_name'],
            'inventory.valuation' => ['warehouse_name'],
            'money.balances' => ['balance_currency'],
            'money.cash' => ['balance_currency'],
            'money.bank' => ['balance_currency'],
        ];
        $nullableColumns = $nullableColumnsByReport[$key] ?? [];

        foreach ($def['columns'] as $colDef) {
            $colKey = $colDef['key'];
            $colType = $colDef['type'];
            $checkedColumns[] = $colKey;
            $columnTypes[$colKey] = $colType;

            foreach ($result->rows as $rowIndex => $row) {
                $this->assertTrue(
                    $presenter->isColumnPresentInRow($row, $colKey),
                    "Declared column {$colKey} must exist in emitted row #{$rowIndex} for {$key}."
                );

                $val = $row[$colKey] ?? null;
                $presentedVal = $presenter->value($row, $colKey);

                if ($colType === 'text') {
                    if ($presentedVal !== null) {
                        $this->assertTrue(mb_check_encoding($presentedVal, 'UTF-8'), "Column {$colKey} in row #{$rowIndex} for {$key} must be valid UTF-8 text.");
                    } else {
                        $this->assertTrue(
                            in_array($colKey, $nullableColumns, true),
                            "Column {$colKey} in row #{$rowIndex} for {$key} cannot be null without being whitelisted."
                        );
                    }
                } elseif ($colType === 'decimal') {
                    $checkVal = $val ?? $presentedVal;
                    if ($checkVal !== null) {
                        $this->assertFalse(
                            is_float($checkVal),
                            "Decimal column {$colKey} in row #{$rowIndex} for {$key} must never be a PHP float."
                        );
                        $this->assertTrue(
                            is_string($checkVal) || is_int($checkVal),
                            "Decimal column {$colKey} in row #{$rowIndex} for {$key} must be numeric string or int [got: ".gettype($checkVal).'].'
                        );
                        $this->assertMatchesRegularExpression(
                            '/^-?\d+(\.\d+)?$/',
                            (string) $checkVal,
                            "Decimal column {$colKey} in row #{$rowIndex} for {$key} must be valid exact decimal string [got: {$checkVal}]."
                        );
                    } else {
                        $this->assertTrue(
                            in_array($colKey, $nullableColumns, true),
                            "Decimal column {$colKey} in row #{$rowIndex} for {$key} cannot be null without being whitelisted."
                        );
                    }
                } elseif ($colType === 'integer') {
                    $this->assertTrue(
                        is_int($val) || (is_string($val) && ctype_digit((string) $val)),
                        "Integer column {$colKey} in row #{$rowIndex} for {$key} must be integer."
                    );
                }
            }
        }

        // 3. Presenter column projection verification
        $presenterCols = $presenter->columns($def['columns'], $result);
        $this->assertNotEmpty($presenterCols, "Presenter columns for {$key} must not be empty.");
        $presenterKeys = array_column($presenterCols, 'key');
        $expectedColKeys = array_column($def['columns'], 'key');
        $this->assertSame(
            $expectedColKeys,
            $presenterKeys,
            "Presenter columns for {$key} must match registered definition columns."
        );

        // 4. Real HTTP CSV stream export
        $response = $this->get(route('reports.export', [
            'reportKey' => $key,
            'filters' => $filters,
        ]));
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertNotEmpty($csv, "CSV stream for {$key} must not be empty.");
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, "CSV stream for {$key} must start with UTF-8 BOM.");

        // Parse CSV stream with proper parser
        $csvBody = substr($csv, 3);
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, $csvBody);
        rewind($stream);

        $parsedRows = [];
        while (($csvRow = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $parsedRows[] = $csvRow;
        }
        fclose($stream);

        $this->assertNotEmpty($parsedRows, "Parsed CSV for {$key} must have at least header row.");
        $headerRow = $parsedRows[0];
        $this->assertCount(
            count($presenterCols),
            $headerRow,
            "CSV header column count for {$key} must match presenter columns count."
        );
        $this->assertSame(array_column($presenterCols, 'label'), $headerRow, "Exact CSV headers for {$key}.");
        $dataRows = array_slice($parsedRows, 1);
        $this->assertSame(
            count($result->rows),
            count($dataRows),
            "CSV data rows count for {$key} must match result rows count."
        );

        foreach ($result->rows as $rowIndex => $row) {
            foreach ($presenterCols as $columnIndex => $column) {
                $value = $presenter->value($row, $column['key']);
                $expected = $column['type'] === 'decimal'
                    ? CsvCellFormatter::decimal($value)
                    : CsvCellFormatter::text($value);
                $this->assertSame($expected, $dataRows[$rowIndex][$columnIndex], "Exact CSV cell {$key}.{$column['key']} row {$rowIndex}.");
            }
        }

        $this->assertMerchantAnswers($key, $result, $filters);

        // Record verified result in static memory
        self::$recordedContractResults[$key] = [
            'key' => $key,
            'group' => $def['group'] ?? 'unknown',
            'query_class' => $def['query'],
            'rows_count' => count($result->rows),
            'checked_columns' => $checkedColumns,
            'column_types' => $columnTypes,
            'defaults' => $def['defaults'] ?? [],
            'csv_status' => 200,
            'csv_bytes' => strlen($csv),
            'status' => 'PASS',
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createMemberWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $this->company->memberships()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'is_owner' => false,
        ]);
        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $roleName = 'TestRole_'.Str::random(8);
        $role = Role::create([
            'company_id' => $this->company->id,
            'name' => $roleName,
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->assignRole($role);
        $this->activateUser($user);

        return $user;
    }

    private function seedComprehensiveHistory(): void
    {
        $this->company->languages()->updateOrCreate(['locale' => 'en'], ['enabled' => true]);
        Carbon::setTestNow('2026-10-20 12:00:00');
        $this->activateUser($this->owner);

        $unitId = (int) $this->unit->unit_id;

        // 1. Categories
        $this->mainCategory = ProductCategory::create([
            'company_id' => $this->company->id,
            'name_ar' => 'فئة رئيسية',
            'name_en' => 'Main Category',
        ]);

        $this->product->category_id = $this->mainCategory->id;
        $this->product->default_sale_price = '100.000000';
        $this->product->save();

        // 2. Dest Warehouse
        $this->branchWarehouse = Warehouse::firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'BR-WH'],
            ['name_ar' => 'مستودع فرعي', 'name_en' => 'Branch Warehouse', 'active' => true, 'created_by' => $this->owner->id]
        );

        // 3. Products
        $this->expiryProduct = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صنف ذو صلاحية',
            'name_en' => 'Expiry Product',
            'sku' => 'SKU-EXP',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => true,
            'base_unit_id' => $unitId,
            'category_id' => $this->mainCategory->id,
            'default_sale_price_base' => '25.000000',
        ], (int) $this->owner->id);

        $this->lowStockProduct = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'صنف منخفض الرصيد',
            'name_en' => 'Low Stock Product',
            'sku' => 'SKU-LOW',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'minimum_stock_base' => '50.000000',
            'base_unit_id' => $unitId,
            'category_id' => $this->mainCategory->id,
            'default_sale_price_base' => '30.000000',
        ], (int) $this->owner->id);

        // 4. Stock & Movements
        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->warehouse,
            quantity: Quantity::of('100.000000'),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'hist-open-wh1',
            movementDate: '2026-10-01',
        );

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->branchWarehouse,
            quantity: Quantity::of('40.000000'),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'hist-open-wh2',
            movementDate: '2026-10-01',
        );

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->expiryProduct,
            warehouse: $this->warehouse,
            quantity: Quantity::of('20.000000'),
            unitCostBase: '15.000000',
            user: $this->owner,
            idempotencyKey: 'hist-open-exp',
            lotNumber: 'LOT-2026-001',
            expiryDate: '2026-12-31',
            movementDate: '2026-10-01',
        );

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->lowStockProduct,
            warehouse: $this->warehouse,
            quantity: Quantity::of('5.000000'),
            unitCostBase: '20.000000',
            user: $this->owner,
            idempotencyKey: 'hist-open-low',
            movementDate: '2026-10-01',
        );

        app(InventoryMovementService::class)->transfer(new StockTransferCommand(
            companyId: (int) $this->company->id,
            sourceWarehouseId: (int) $this->warehouse->id,
            destinationWarehouseId: (int) $this->branchWarehouse->id,
            movementDate: '2026-10-08',
            lines: [new StockTransferLineCommand((int) $this->product->id, Quantity::of('15.000000'))],
            idempotencyKey: 'hist-transfer',
            createdBy: (int) $this->owner->id,
        ));

        app(AdjustStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->warehouse,
            type: StockMovement::TYPE_DAMAGE_OR_LOSS,
            quantity: Quantity::of('1.000000'),
            reason: 'Damaged item',
            user: $this->owner,
            idempotencyKey: 'hist-loss',
            movementDate: '2026-10-10',
        );

        // 5. Sales & Invoices
        $inv1 = $this->createAndPostSalesInvoice([
            'issue_date' => '2026-10-02',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => 'بند عادي',
                    'quantity' => '5.000000',
                    'unit_price' => '100.000000',
                ],
                [
                    'product_id' => $this->product->id,
                    'item_description' => 'بند مخفض',
                    'quantity' => '2.000000',
                    'unit_price' => '100.000000',
                    'discount_type' => 'fixed',
                    'discount_value' => '10.000000',
                ],
            ],
        ]);

        $returnDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->defaultCustomer->id,
            'sales_invoice_id' => $inv1->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.000000',
            'issue_date' => '2026-10-04',
            'lines' => [
                [
                    'sales_invoice_line_id' => $inv1->lines->first()->id,
                    'quantity' => '1.000000',
                    'unit_price' => '100.000000',
                ],
            ],
        ]);
        app(PostSalesReturnAction::class)->execute($returnDraft, $this->owner);

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->defaultCustomer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-06',
            'payment_method' => 'cash',
            'amount' => '300.000000',
            'exchange_rate' => '1.000000',
            'idempotency_key' => 'hist-cust-pay',
            'allocations' => [
                [
                    'sales_invoice_id' => $inv1->id,
                    'allocated_amount' => '300.000000',
                    'payment_currency_amount' => '300.000000',
                ],
            ],
        ]);

        // Overdue unpaid invoice
        $this->createAndPostSalesInvoice([
            'issue_date' => '2026-09-01',
            'due_date' => '2026-09-15',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => 'بند متأخر السداد',
                    'quantity' => '3.000000',
                    'unit_price' => '100.000000',
                ],
            ],
        ]);

        // Voided invoice
        $invVoid = $this->createAndPostSalesInvoice([
            'issue_date' => '2026-10-05',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => 'بند ملغى',
                    'quantity' => '1.000000',
                    'unit_price' => '100.000000',
                ],
            ],
        ]);
        app(VoidSalesInvoiceAction::class)->execute($invVoid, $this->owner, 'Reversal test');

        // 6. Purchasing
        $landed = app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $this->landedCategory->id,
            'expense_date' => '2026-10-01',
            'classification' => 'landed_cost',
            'description' => 'تكاليف شحن إضافية',
            'currency_code' => 'ILS',
            'amount' => '50.000000',
            'exchange_rate' => '1.000000',
            'payment_method' => 'cash',
            'money_account_id' => $this->ilsCashAccount->id,
            'idempotency_key' => 'hist-landed',
        ]);

        $purDraft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-10-02',
            'due_date' => '2026-10-30',
            'currency_code' => 'USD',
            'exchange_rate' => '3.500000',
            'document_locale' => 'ar',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => '20.000000',
                    'unit_cost' => '10.000000',
                ],
            ],
        ]);
        app(AllocateLandedCostAction::class)->execute($purDraft, $landed, 'value', $this->owner);
        $purchase = app(PostPurchaseAction::class)->execute($purDraft, $this->owner);

        $purReturnDraft = app(CreatePurchaseReturnDraftAction::class)->execute($this->company, $this->owner, [
            'purchase_id' => $purchase->id,
            'return_date' => '2026-10-05',
            'currency_code' => 'USD',
            'exchange_rate' => '3.500000',
            'lines' => [
                [
                    'purchase_line_id' => $purchase->lines->first()->id,
                    'quantity' => '2.000000',
                ],
            ],
        ]);
        app(PostPurchaseReturnAction::class)->execute($purReturnDraft, $this->owner);

        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-06',
            'payment_method' => 'cash',
            'amount' => '70.000000',
            'exchange_rate' => '1.000000',
            'idempotency_key' => 'hist-vnd-pay',
            'allocations' => [
                [
                    'purchase_id' => $purchase->id,
                    'allocated_amount' => '20.000000',
                    'payment_currency_amount' => '70.000000',
                ],
            ],
        ]);

        // Overdue purchase
        $overduePurDraft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-09-01',
            'due_date' => '2026-09-15',
            'currency_code' => 'USD',
            'exchange_rate' => '3.500000',
            'document_locale' => 'ar',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => '10.000000',
                    'unit_cost' => '10.000000',
                ],
            ],
        ]);
        app(PostPurchaseAction::class)->execute($overduePurDraft, $this->owner);

        // 7. Money Transfers & Checks
        app(PostMoneyTransferAction::class)->execute($this->company, $this->owner, [
            'from_money_account_id' => $this->usdCashAccount->id,
            'to_money_account_id' => $this->usdBankAccount->id,
            'transfer_date' => '2026-10-07',
            'from_amount' => '20.000000',
            'to_amount' => '20.000000',
            'from_exchange_rate' => '3.500000',
            'to_exchange_rate' => '3.500000',
            'idempotency_key' => 'hist-transfer-usd',
        ]);

        $cross = app(PostMoneyTransferAction::class)->execute($this->company, $this->owner, [
            'from_money_account_id' => $this->usdCashAccount->id,
            'to_money_account_id' => $this->ilsCashAccount->id,
            'transfer_date' => '2026-10-07',
            'from_amount' => '10.00',
            'to_amount' => '34.00',
            'from_exchange_rate' => '3.50',
            'to_exchange_rate' => '1',
            'idempotency_key' => 'c01-cross-transfer',
        ]);
        app(ReverseMoneyTransferAction::class)->execute($cross, $this->owner, '2026-10-08', 'Contract reversal');

        // Incoming Check 1: Deposited and Cleared
        $chk1 = $this->check('incoming');
        $this->event($chk1, 'deposit', '3.50', '2026-10-03');
        $this->event($chk1->fresh(), 'clear', '3.50', '2026-10-04');

        // Incoming Check 2: Returned
        $chk2 = $this->check('incoming');
        $this->event($chk2, 'deposit', '3.50', '2026-10-03');
        $this->event($chk2->fresh(), 'return', '3.50', '2026-10-05');

        // Incoming Check 3: Due in safe
        $chk3Data = array_merge($this->checkIntent('incoming'), [
            'check_number' => 'CHK-DUE-2026',
            'due_date' => '2026-10-25',
            'idempotency_key' => 'chk-due-intent',
        ]);
        app(ReceiveCheckAction::class)->execute($this->company, $this->owner, $chk3Data);

        // Outgoing Check: Cleared
        $chkOut = $this->check('outgoing');
        $this->event($chkOut, 'clear', '3.50', '2026-10-04');

        // 8. Expenses
        $fuelCat = ExpenseCategory::where('company_id', $this->company->id)->where('code', 'fuel')->firstOrFail();
        $deliveryCat = ExpenseCategory::where('company_id', $this->company->id)->where('code', 'delivery')->firstOrFail();
        $transportCat = ExpenseCategory::where('company_id', $this->company->id)->where('code', 'transport')->firstOrFail();

        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $this->operatingCategory->id,
            'expense_date' => '2026-10-01',
            'description' => 'مصروف كهرباء تشغيلي',
            'currency_code' => 'ILS',
            'amount' => '100.000000',
            'exchange_rate' => '1.000000',
            'payment_method' => 'cash',
            'money_account_id' => $this->ilsCashAccount->id,
            'idempotency_key' => 'hist-op-exp',
        ]);

        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $fuelCat->id,
            'expense_date' => '2026-10-05',
            'description' => 'وقود شاحنة',
            'currency_code' => 'ILS',
            'amount' => '150.000000',
            'exchange_rate' => '1.000000',
            'payment_method' => 'cash',
            'money_account_id' => $this->ilsCashAccount->id,
            'idempotency_key' => 'hist-fuel-exp',
        ]);

        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $deliveryCat->id,
            'expense_date' => '2026-10-12',
            'description' => 'رسوم توصيل',
            'currency_code' => 'USD',
            'amount' => '50.000000',
            'exchange_rate' => '3.500000',
            'payment_method' => 'cash',
            'money_account_id' => $this->usdCashAccount->id,
            'idempotency_key' => 'hist-del-exp',
        ]);

        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $transportCat->id,
            'expense_date' => '2026-10-08',
            'description' => 'نقل بضائع',
            'currency_code' => 'ILS',
            'amount' => '200.000000',
            'exchange_rate' => '1.000000',
            'payment_method' => 'cash',
            'money_account_id' => $this->ilsCashAccount->id,
            'idempotency_key' => 'hist-trans-exp',
        ]);

        $revExpense = app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $this->operatingCategory->id,
            'expense_date' => '2026-10-02',
            'description' => 'مصروف سيتم إلغاؤه',
            'currency_code' => 'ILS',
            'amount' => '40.000000',
            'exchange_rate' => '1.000000',
            'payment_method' => 'cash',
            'money_account_id' => $this->ilsCashAccount->id,
            'idempotency_key' => 'hist-rev-exp',
        ]);
        app(ReverseExpenseAction::class)->execute($revExpense, $this->owner, 'Reversal test', '2026-10-10');

        // 9. Payroll
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id,
            'advance_date' => '2026-10-01',
            'currency_code' => 'USD',
            'amount' => '50.000000',
            'exchange_rate' => '3.500000',
            'payment_method' => 'cash',
            'money_account_id' => $this->usdCashAccount->id,
            'idempotency_key' => 'hist-emp-adv',
        ]);

        $salary = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id,
            'recognition_date' => '2026-10-08',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'currency_code' => 'USD',
            'exchange_rate' => '3.500000',
            'base_salary' => '200.000000',
            'bonus' => '0.000000',
            'deduction' => '0.000000',
            'advances' => [
                [
                    'advance_id' => $advance->id,
                    'allocated_amount' => '20.000000',
                ],
            ],
            'idempotency_key' => 'hist-emp-sal',
        ]);

        app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id,
            'payment_date' => '2026-10-09',
            'currency_code' => 'USD',
            'amount' => '100.000000',
            'exchange_rate' => '3.500000',
            'payment_method' => 'cash',
            'money_account_id' => $this->usdCashAccount->id,
            'allocations' => [
                [
                    'salary_entry_id' => $salary->id,
                    'allocated_amount' => '100.000000',
                ],
            ],
            'idempotency_key' => 'hist-sal-pay',
        ]);

        $emp2 = Employee::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => (int) $this->company->id,
            'code' => 'EMP-002',
            'name' => 'خالد الموظف',
            'job_title' => 'مساعد',
            'hire_date' => '2026-01-01',
            'default_salary' => '800.000000',
            'salary_currency_code' => 'USD',
            'active' => true,
            'created_by' => (int) $this->owner->id,
        ]);

        // Unpaid salary entry for payroll.unpaid
        app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $emp2->id,
            'recognition_date' => '2026-10-12',
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'currency_code' => 'USD',
            'exchange_rate' => '3.500000',
            'base_salary' => '300.000000',
            'bonus' => '0.000000',
            'deduction' => '0.000000',
            'advances' => [],
            'idempotency_key' => 'hist-sal-unpaid',
        ]);
    }
}
