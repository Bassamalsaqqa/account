<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Application\AI\AssistantReportCatalog;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Insights\AssistantInsights;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\AiCompanyPolicy;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantInsightsTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    private AiCompanyPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->parse('2026-10-19 10:00:00 UTC'));
        $this->salesFixtures();
        app()->setLocale('en');
        config(['ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true]);
        $this->enableReports();
    }

    private function enableReports(): void
    {
        $this->policy = AiCompanyPolicy::create([
            'company_id' => $this->company->id, 'enabled' => true,
            'settings' => ['questions' => ['enabled' => true, 'allowed_reports' => AssistantReportCatalog::KEYS]],
        ]);
    }

    public function test_available_is_the_current_company_allowlist_intersected_with_live_permissions(): void
    {
        $insights = app(AssistantInsights::class);
        $this->assertSame(AssistantReportCatalog::KEYS, $insights->available($this->company, $this->owner));
        $this->policy->update(['settings' => ['questions' => ['enabled' => true, 'allowed_reports' => ['sales.summary']]]]);
        $this->assertSame(['sales.summary'], $insights->available($this->company, $this->owner));
        $this->policy->update(['enabled' => false]);
        $this->assertSame([], $insights->available($this->company, $this->owner));
        Http::assertNothingSent();
    }

    public function test_bilingual_sales_use_posted_activity_in_company_time_and_separate_original_currencies(): void
    {
        $this->invoice('100.10', '2');
        $this->invoice('23.25', '1', 'ILS');
        $this->company->base_currency_code = 'CAD';
        $this->company->timezone = 'America/Vancouver';
        $insights = app(AssistantInsights::class);
        foreach (['en' => 'How much did we sell this month after returns?', 'ar' => 'كم بعنا هالشهر بعد المرتجعات؟'] as $locale => $text) {
            app()->setLocale($locale);
            $answer = $insights->answer($this->company, $this->owner, $text);
            $this->assertSame('sales.summary', $answer['metric']);
            $this->assertSame('2026-10-19T10:00:00Z', $answer['as_of']);
            $this->assertContains(['label' => __('reports.sales_answer'), 'value' => '223.45', 'currency' => 'ILS'], $answer['rows']);
            $this->assertContains(['label' => __('reports.totals.commercial_net_sales'), 'value' => '100.10', 'currency' => 'USD'], $answer['rows']);
            $this->assertContains('2026-10-01 - 2026-10-31', array_column($answer['rows'], 'value'));
            $this->assertContains($this->company->fresh()->timezone, array_column($answer['rows'], 'value'));
            $this->assertStringNotContainsString('CAD', json_encode($answer, JSON_THROW_ON_ERROR));
        }
        Http::assertNothingSent();
    }

    public function test_december_sales_after_returns_are_distinct_from_cash_collected(): void
    {
        $this->travelTo(now()->parse('2026-12-28 23:15:00 UTC'));
        app(CompanyContext::class)->clear();
        $this->assistantSaleFixture();
        $this->enableReports();
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $invoice = $this->priorInvoice;
        $return = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoice->id, 'issue_date' => '2026-12-29',
            'lines' => [['sales_invoice_line_id' => $invoice->lines()->sole()->id, 'quantity' => '1']],
        ]);
        app(PostSalesReturnAction::class)->execute($return, $this->owner);
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'money_account_id' => $this->cash->id,
            'payment_date' => '2026-12-29', 'payment_method' => 'cash', 'amount' => '37.50',
            'exchange_rate' => '1', 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '37.50']],
        ]);

        $insights = app(AssistantInsights::class);
        foreach (['en' => ['Sales in December to date?', 'cash balance', 'Sales after returns, including tax'],
            'ar' => ['كم كانت مبيعاتنا بشهر كانون أول لليوم؟', 'رصيد الصندوق', 'المبيعات بعد المرتجعات، شاملة الضريبة']] as $locale => [$sales, $cash, $basis]) {
            app()->setLocale($locale);
            $report = $insights->answer($this->company, $this->owner, $sales);
            self::assertSame('sales.summary', $report['metric']);
            self::assertContains('2026-12-01 - 2026-12-29', array_column($report['rows'], 'value'));
            self::assertContains(['label' => $basis, 'value' => '120.00', 'currency' => 'ILS'], $report['rows']);
            self::assertContains(['label' => __('reports.totals.returns_base'), 'value' => '24.00', 'currency' => 'ILS'], $report['rows']);
            self::assertNotContains('37.50', array_column($report['rows'], 'value'));
            $balance = $insights->answer($this->company, $this->owner, $cash);
            self::assertSame('money.balances', $balance['metric']);
            self::assertContains('37.50', array_column(array_filter($balance['rows'], fn ($row) => $row['currency'] === 'ILS'), 'value'));
            self::assertNotContains('144.00', array_column($balance['rows'], 'value'));
            self::assertNotContains('120.00', array_column($balance['rows'], 'value'));
        }
        Http::assertNothingSent();
    }

    public function test_named_month_to_date_is_bounded_by_the_persisted_shop_clock(): void
    {
        $this->travelTo(now()->parse('2026-12-29 00:15:00 UTC'));
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $this->invoice('19.25', '1', 'ILS', ['issue_date' => '2026-12-05']);
        $this->invoice('91.00', '1', 'ILS', ['issue_date' => '2026-11-30']);
        $this->company->timezone = 'America/Vancouver';
        $insights = app(AssistantInsights::class);
        foreach (['ar' => 'كم كانت مبيعاتنا بشهر كانون أول لليوم؟', 'en' => 'Sales in December to date?'] as $locale => $text) {
            app()->setLocale($locale);
            $answer = $insights->answer($this->company, $this->owner, $text);
            self::assertSame('sales.summary', $answer['metric']);
            self::assertContains('2026-12-01 - 2026-12-29', array_column($answer['rows'], 'value'));
            self::assertContains(['label' => __('reports.sales_answer'), 'value' => '19.25', 'currency' => 'ILS'], $answer['rows']);
        }
        foreach (['Sales in November to date', 'المبيعات في شهر كانون الثاني حتى اليوم', 'Sales in May to date and issue an invoice'] as $text) {
            try {
                self::assertNull($insights->answer($this->company, $this->owner, $text));
            } catch (AssistantUnavailable $error) {
                self::assertSame('question_invalid', $error->reason);
            }
        }
        $this->assertDatabaseCount('sales_invoices', 2);
        Http::assertNothingSent();
    }

    public function test_catalog_answers_are_bounded_and_never_write_or_send_records(): void
    {
        $this->invoice('21.20', '1', 'ILS');
        Vendor::create(['company_id' => $this->company->id, 'name_ar' => 'الوراق', 'name_en' => 'Paper Co']);
        $insights = app(AssistantInsights::class);
        $catalog = app(AssistantReportCatalog::class);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(?:insert|update|delete|replace|alter|truncate|drop|create)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        foreach (AssistantReportCatalog::KEYS as $key) {
            $definition = $catalog->definition($key);
            $text = $key === 'sales.last-invoice' ? 'Latest invoice for customer Test customer'
                : $definition['name_en'].($definition['current'] ? '' : ' this month');
            $answer = $insights->answer($this->company, $this->owner, $text);
            $this->assertNotNull($answer, $key);
            $this->assertSame(['metric', 'title', 'as_of', 'rows'], array_keys($answer));
            $this->assertSame($key, $answer['metric']);
            $this->assertSame($definition['name_en'], $answer['title']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $answer['as_of']);
            $this->assertNotEmpty($answer['rows']);
            $this->assertLessThanOrEqual(50, count($answer['rows']));
            foreach ($answer['rows'] as $row) {
                $this->assertSame(['label', 'value', 'currency'], array_keys($row));
                $this->assertMatchesRegularExpression('/^[^<>\p{C}]{1,160}$/uD', $row['label']);
                $this->assertMatchesRegularExpression('/^[^<>\p{C}]{1,200}$/uD', $row['value']);
                $this->assertStringNotContainsString('://', $row['value']);
                if ($row['currency'] !== null) {
                    $this->assertMatchesRegularExpression('/^[A-Z]{3}$/D', $row['currency']);
                    $this->assertMatchesRegularExpression('/^-?[0-9,]+\.\d{2}$/D', $row['value']);
                }
            }
        }
        $this->assertSame([], $writes);
        Http::assertNothingSent();
    }

    public function test_current_invoice_is_never_swapped_for_the_customers_latest_document(): void
    {
        $first = $this->invoice('30.09');
        $second = $this->invoice('91.98');
        $this->receipt('10', '3.50', [['sales_invoice_id' => $first->id, 'allocated_amount' => '10']]);
        $context = ['type' => 'invoice', 'public_id' => $first->public_id];
        $insights = app(AssistantInsights::class);
        app()->setLocale('ar');
        $current = $insights->answer($this->company, $this->owner, 'قديش باقي على هالفاتورة؟', $context);
        $this->assertSame(__('assistant_invoice.title'), $current['title']);
        $this->assertContains(['label' => __('assistant_invoice.outstanding_balance'), 'value' => '20.09', 'currency' => 'USD'], $current['rows']);
        $this->assertContains($first->invoice_number, array_column($current['rows'], 'value'));
        $this->assertNotContains($second->invoice_number, array_column($current['rows'], 'value'));
        $latest = $insights->answer($this->company, $this->owner, 'شو آخر فاتورة إله؟', ['type' => 'customer', 'public_id' => $this->customer->public_id]);
        $this->assertSame('sales.last-invoice', $latest['metric']);
        $this->assertContains($second->invoice_number, array_column($latest['rows'], 'value'));
        $this->assertContains(['label' => __('assistant_invoice.grand_total'), 'value' => '91.98', 'currency' => 'USD'], $latest['rows']);
        $this->assertNull($insights->answer($this->company, $this->owner, 'What is this invoice total in ILS?', $context));
    }

    public function test_permission_downgrade_restricted_sources_and_wrong_actor_never_disclose_an_answer(): void
    {
        $insights = app(AssistantInsights::class);
        $this->invoice('250.00');
        $reader = User::factory()->create();
        $member = CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $reader->id, 'status' => 'active']);
        $reader->givePermissionTo(['ai.assistant.use', 'customers.view', 'sales.invoice.view', 'reports.sales.view',
            'reports.inventory.view', 'inventory.stock.view', 'reports.purchases.view', 'purchasing.purchase.view',
            'vendors.view', 'vendors.statement.view', 'reports.money.view', 'money.cash.view']);
        $this->actingAs($reader);
        app(CompanyContext::class)->setCompany($this->company, $reader);
        $this->assertSame([], $insights->available($this->company, $this->owner));
        $this->assertSame([], $insights->available(Company::factory()->create(), $reader));
        $this->assertNotContains('vendors.balances', $insights->available($this->company, $reader));
        $this->assertNotContains('purchases.summary', $insights->available($this->company, $reader));
        $cash = $insights->answer($this->company, $reader, 'شو رصيد صندوقي؟');
        $this->assertContains(__('reports.options.cash'), array_column($cash['rows'], 'value'));
        $this->assertNotContains(__('reports.options.bank'), array_column($cash['rows'], 'value'));
        foreach (['Purchases this month', 'vendor balances', 'bank balance'] as $text) {
            try {
                $insights->answer($this->company, $reader, $text);
                $this->fail($text);
            } catch (AuthorizationException $e) {
                $this->assertStringNotContainsString('250', $e->getMessage());
            }
        }
        $reader->revokePermissionTo('sales.invoice.view');
        $this->assertNotContains('sales.summary', $insights->available($this->company, $reader));
        $member->update(['status' => 'inactive']);
        $this->assertSame([], $insights->available($this->company, $reader));
        $this->expectException(AuthorizationException::class);
        $insights->answer($this->company, $reader, 'cash balance');
    }

    public function test_expiry_counts_each_stocked_lot_per_warehouse_and_only_reports_measured_statuses(): void
    {
        $this->travelTo(now()->parse('2026-10-31 10:00:00 UTC'));
        app(CompanyContext::class)->clear();
        $this->assistantSaleFixture();
        $this->enableReports();
        $tracked = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'حليب', 'name_en' => 'Milk', 'sku' => 'MILK-01',
            'base_unit_id' => $this->products[0]->base_unit_id, 'track_stock' => true,
            'track_expiry' => true, 'default_price' => '20.000000',
        ], $this->owner->id);
        $other = Warehouse::create([
            'public_id' => (string) Str::ulid(), 'company_id' => $this->company->id,
            'code' => 'WH-B', 'name_en' => 'East', 'name_ar' => 'الشرق',
            'is_default' => false, 'is_active' => true, 'created_by' => $this->owner->id,
        ]);
        foreach ([
            [$this->warehouse, 'PAST', '2026-10-30'],
            [$this->warehouse, 'CUTOFF', '2026-10-31'],
            [$this->warehouse, 'DAY30', '2026-11-30'],
            [$this->warehouse, 'DAY31', '2026-12-01'],
            [$this->warehouse, 'UNDATED', null],
            [$other, 'NO-DATE', null],
        ] as [$warehouse, $lot, $expiry]) {
            app(PostOpeningStockAction::class)->execute(
                company: $this->company, product: $tracked, warehouse: $warehouse,
                quantity: Quantity::of(7), unitCostBase: '4', user: $this->owner,
                idempotencyKey: (string) Str::ulid(), movementDate: '2026-10-29',
                lotNumber: $lot, expiryDate: $expiry,
            );
        }

        $insights = app(AssistantInsights::class);
        foreach ([
            ['en', 'Expiry report', '2', '6'],
            ['ar', 'تقرير الصلاحية', '2', '6'],
            ['en', 'Expiry report in Main Warehouse', '1', '5'],
            ['ar', 'تقرير الصلاحية في المستودع الرئيسي', '1', '5'],
        ] as [$locale, $text, $unknown, $total]) {
            app()->setLocale($locale);
            $answer = $insights->answer($this->company, $this->owner, $text);
            $this->assertSame('inventory.expiry', $answer['metric']);
            $values = array_column($answer['rows'], 'value', 'label');
            $this->assertSame(__('assistant_expiry.per_warehouse'), $values[__('assistant_expiry.basis')]);
            $this->assertSame(__('assistant_expiry.inclusive'), $values[__('assistant_expiry.window')]);
            $this->assertSame('1', $values[__('reports.totals.expired_count')]);
            $this->assertSame('2', $values[__('reports.totals.soon_count')]);
            $this->assertSame('1', $values[__('reports.totals.valid_count')]);
            $this->assertSame($unknown, $values[__('reports.totals.unknown_count')]);
            $this->assertSame($total, $values[__('reports.totals.total_active_lots')]);
        }

        foreach (['en' => 'Expiry report in warehouse East', 'ar' => 'تقرير الصلاحية للمستودع الشرق'] as $locale => $text) {
            app()->setLocale($locale);
            $answer = $insights->answer($this->company, $this->owner, $text);
            $values = array_column($answer['rows'], 'value', 'label');
            $this->assertSame('1', $values[__('reports.totals.unknown_count')]);
            $this->assertSame('1', $values[__('reports.totals.total_active_lots')]);
            $this->assertSame('0', $values[__('reports.totals.soon_count')]);
        }

        app()->setLocale('en');
        foreach (['Expiring items' => 'soon', 'Expired stock' => 'expired'] as $text => $status) {
            $answer = $insights->answer($this->company, $this->owner, $text);
            $values = array_column($answer['rows'], 'value', 'label');
            $this->assertSame($status === 'soon' ? '2' : '1', $values[__('reports.totals.'.$status.'_count')]);
            foreach (array_diff(['expired', 'soon', 'valid', 'unknown'], [$status]) as $excluded) {
                $this->assertArrayNotHasKey(__('reports.totals.'.$excluded.'_count'), $values);
            }
            $this->assertSame($status === 'soon', isset($values[__('assistant_expiry.window')]));
        }
    }

    public function test_scoped_stock_barcode_product_and_warehouse_keep_units_without_revealing_costs(): void
    {
        $foreign = $this->customer->public_id;
        app(CompanyContext::class)->clear();
        $this->assistantSaleFixture();
        $this->enableReports();
        $insights = app(AssistantInsights::class);
        $paper = $this->products[0];
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $paper->id, 'barcode' => '0034']);
        $context = ['type' => 'product', 'public_id' => $paper->public_id];
        $owner = $insights->answer($this->company, $this->owner, 'How much of this product is in stock?', $context);
        $this->assertContains('176.00', array_column($owner['rows'], 'value'));
        $reader = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $reader->id, 'status' => 'active']);
        $reader->givePermissionTo(['ai.assistant.use', 'inventory.stock.view', 'reports.inventory.view', 'sales.invoice.view', 'reports.sales.view', 'customers.view']);
        $this->actingAs($reader);
        app(CompanyContext::class)->setCompany($this->company, $reader);
        app()->setLocale('ar');
        foreach ([['شو مخزون هالصنف؟', $context], ['شو عندي من ٠٠٣٤؟', null], ['قديش باقي بالمستودع الرئيسي؟', null],
            ['Stock in Main Warehouse', null]] as [$text, $scope]) {
            $answer = $insights->answer($this->company, $reader, $text, $scope);
            $this->assertSame('inventory.stock', $answer['metric']);
            $this->assertContains('44 test-ream', array_column($answer['rows'], 'value'));
            $this->assertNotContains('176.00', array_column($answer['rows'], 'value'));
            $this->assertSame([], array_filter(array_column($answer['rows'], 'currency')));
        }
        app()->setLocale('en');
        $byProduct = $insights->answer($this->company, $reader, 'Sales by product this month');
        $this->assertContains('144.00', array_column($byProduct['rows'], 'value'));
        $this->assertDoesNotMatchRegularExpression('/cost|profit|margin|120\.00|24\.00/i', json_encode($byProduct, JSON_THROW_ON_ERROR));
        $this->expectException(AssistantUnavailable::class);
        $insights->answer($this->company, $reader, 'What is his last invoice?', ['type' => 'customer', 'public_id' => $foreign]);
    }

    public function test_returns_purchases_and_expenses_come_from_the_posted_sources(): void
    {
        app(CompanyContext::class)->clear();
        $this->assistantSaleFixture();
        $this->enableReports();
        $return = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $this->priorInvoice->id, 'issue_date' => '2026-10-16',
            'lines' => [['sales_invoice_line_id' => $this->priorInvoice->lines()->sole()->id, 'quantity' => '1']],
        ]);
        app(PostSalesReturnAction::class)->execute($return, $this->owner);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name_ar' => 'الوراق', 'name_en' => 'Paper Co']);
        ProductUnit::where('company_id', $this->company->id)->where('product_id', $this->products[0]->id)
            ->sole()->update(['is_default_purchase' => true]);
        $purchase = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $vendor->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_date' => '2026-10-17', 'currency_code' => 'USD', 'exchange_rate' => '3.50', 'document_locale' => 'ar',
            'lines' => [['product_id' => $this->products[0]->id, 'quantity' => '2', 'unit_cost' => '10']],
        ]);
        app(PostPurchaseAction::class)->execute($purchase, $this->owner);
        app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => ExpenseCategory::where('company_id', $this->company->id)->where('code', 'electricity')->sole()->id,
            'expense_date' => '2026-10-18', 'classification' => 'operating', 'description' => 'Utilities',
            'currency_code' => 'ILS', 'amount' => '31.45', 'exchange_rate' => '1', 'payment_method' => 'cash',
            'money_account_id' => $this->cash->id, 'idempotency_key' => 'insights-expense',
        ]);
        $insights = app(AssistantInsights::class);
        $sales = $insights->answer($this->company, $this->owner, 'كم بعنا هالشهر بعد المرتجعات؟');
        $this->assertContains(['label' => __('reports.sales_answer'), 'value' => '120.00', 'currency' => 'ILS'], $sales['rows']);
        $this->assertContains(['label' => __('reports.totals.returns_base'), 'value' => '24.00', 'currency' => 'ILS'], $sales['rows']);
        foreach (['Purchases by vendor this month', 'Purchases by product this month', 'Purchases by period this month'] as $text) {
            $this->assertContains('70.00', array_column($insights->answer($this->company, $this->owner, $text)['rows'], 'value'));
        }
        $vendorAnswer = $insights->answer($this->company, $this->owner, 'What do we owe this vendor?', ['type' => 'vendor', 'public_id' => $vendor->public_id]);
        $this->assertContains('20.00', array_column($vendorAnswer['rows'], 'value'));
        foreach (['Expenses this month', 'Expenses by category this month', 'Expenses by period this month'] as $text) {
            $this->assertContains('31.45', array_column($insights->answer($this->company, $this->owner, $text)['rows'], 'value'));
        }
    }

    public function test_no_silent_rounding_or_unsafe_record_labels(): void
    {
        $insights = app(AssistantInsights::class);
        foreach (['<b>Customer</b>', 'https://example.invalid', 'example.invalid/path', "Test\u{202E}customer", str_repeat('A', 161)] as $label) {
            $this->customer->update(['name_en' => $label]);
            try {
                $insights->answer($this->company, $this->owner, 'Customer balances');
                $this->fail('Unsafe record label');
            } catch (AssistantUnavailable $e) {
                $this->assertSame('output_limit_exceeded', $e->reason);
            }
        }
        $this->customer->update(['name_en' => 'Test customer']);
        app(PostOpeningTradeItemAction::class)->execute($this->company, 'customer', $this->customer->id,
            '2026-09-01', '0.001', 'JOD', '5', $this->owner, 'opening');
        $this->expectException(AssistantUnavailable::class);
        $insights->answer($this->company, $this->owner, 'Customer balances');
    }

    public function test_ambiguous_conflicting_and_stale_selections_are_never_replaced(): void
    {
        $insights = app(AssistantInsights::class);
        $this->invoice();
        $other = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'الثاني', 'name_en' => 'Other customer']);
        $context = ['type' => 'customer', 'public_id' => $other->public_id];
        $duplicate = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'الثالث', 'name_en' => 'Test customer']);
        try {
            $insights->answer($this->company, $this->owner, 'Last invoice for customer Test customer');
            $this->fail('Expected ambiguous customer.');
        } catch (AssistantUnavailable $e) {
            $this->assertSame('entity_ambiguous', $e->reason);
        }
        $this->customer->update(['code' => 'C-1']);
        $duplicate->update(['name_en' => 'Third']);
        try {
            $insights->answer($this->company, $this->owner, 'Last invoice for customer C-1', $context);
            $this->fail('Conflicting name cannot replace current party.');
        } catch (AssistantUnavailable $e) {
            $this->assertSame('question_invalid', $e->reason);
        }
        $other->delete();
        $this->expectException(AssistantUnavailable::class);
        $insights->answer($this->company, $this->owner, 'What is his last invoice?', $context);
    }

    public function test_revoked_allowlist_is_rechecked_before_delivery(): void
    {
        $insights = app(AssistantInsights::class);
        $armed = true;
        DB::listen(function ($query) use (&$armed) {
            if ($armed && str_contains($query->sql, 'sales_invoices')) {
                $armed = false;
                $this->policy->update(['settings' => ['questions' => ['enabled' => true, 'allowed_reports' => []]]]);
            }
        });
        try {
            $insights->answer($this->company, $this->owner, 'Sales this month');
            $this->fail('Revoked reporting policy');
        } catch (AssistantUnavailable $e) {
            $this->assertFalse($armed);
            $this->assertSame('question_disabled', $e->reason);
        }
    }

    public function test_no_active_company_or_invalid_context_is_never_accepted(): void
    {
        $insights = app(AssistantInsights::class);
        $record = ['type' => 'customer', 'public_id' => $this->customer->public_id];
        foreach ([$record + ['company_id' => $this->company->id], ['type' => 'customer', 'public_id' => '1'],
            ['type' => 'other', 'public_id' => $this->customer->public_id]] as $context) {
            try {
                $insights->answer($this->company, $this->owner, 'What is his last invoice?', $context);
                $this->fail('Unexpected context shape.');
            } catch (AssistantUnavailable $e) {
                $this->assertSame('proposal_stale', $e->reason);
            }
        }
        app(CompanyContext::class)->clear();
        $this->assertSame([], $insights->available($this->company, $this->owner));
        $this->assertNull($insights->answer($this->company, $this->owner, 'Sell 3 pens'));
        $this->expectException(AuthorizationException::class);
        $insights->answer($this->company, $this->owner, 'Sales today');
    }

    public function test_cutoff_and_sample_limits_do_not_turn_empty_or_partial_results_into_totals(): void
    {
        $insights = app(AssistantInsights::class);
        $this->invoice('40.50');
        $empty = $insights->answer($this->company, $this->owner, 'Unpaid invoices last month');
        $this->assertContains('2026-09-30', array_column($empty['rows'], 'value'));
        $this->assertContains(__('reports.scope_no_records'), array_column($empty['rows'], 'value'));
        for ($i = 1; $i <= 6; $i++) {
            $this->invoice('1.50');
        }
        $answer = $insights->answer($this->company, $this->owner, 'Unpaid invoices');
        $this->assertContains('2026-10-19', array_column($answer['rows'], 'value'));
        $this->assertContains('49.50', array_column($answer['rows'], 'value'));
        $this->assertContains(__('assistant_v2.sample_rows_count', ['shown' => 5, 'total' => 7]), array_column($answer['rows'], 'value'));
    }

    public function test_comparison_uses_two_authorized_calendar_periods_without_guessing_or_netting(): void
    {
        $this->invoice('37.10', '1', 'ILS');
        $this->invoice('15.99', '1', 'ILS', ['issue_date' => '2026-09-15']);
        foreach (['en' => 'Compare sales this month with last month', 'ar' => 'قارن المبيعات هالشهر مع الشهر الماضي'] as $locale => $text) {
            app()->setLocale($locale);
            $answer = app(AssistantInsights::class)->answer($this->company, $this->owner, $text);
            $this->assertSame('sales.summary', $answer['metric']);
            $this->assertContains(['label' => __('assistant_v22.comparison'), 'value' => '2026-09-01 - 2026-09-30', 'currency' => null], $answer['rows']);
            $this->assertSame(['37.10', '15.99'], array_column(
                array_filter($answer['rows'], fn ($row) => $row['label'] === __('reports.sales_answer')), 'value',
            ));
        }
    }
}
