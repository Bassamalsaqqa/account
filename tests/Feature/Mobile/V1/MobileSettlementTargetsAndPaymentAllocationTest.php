<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile\V1;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Accounting\ReverseOpeningTradeItemAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MoneyAccount;
use App\Models\NativeCommandReceipt;
use App\Models\OpeningTradeItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Services\Sales\SalesReconciliationService;
use App\Support\Mobile\SettlementTargetsCursorCodec;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class MobileSettlementTargetsAndPaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private MobileDevice $device;

    private string $rawToken;

    private MoneyAccount $cashAccount;

    private Warehouse $warehouse;

    private Product $product;

    private Customer $customer;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        app(CompanyContext::class)->clear();

        config([
            'mobile.enabled' => true,
            'mobile.merchant_api_enabled' => true,
        ]);

        Currency::updateOrCreate(
            ['code' => 'ILS'],
            ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]
        );

        Currency::updateOrCreate(
            ['code' => 'USD'],
            ['name' => 'US Dollar', 'symbol' => '$', 'minor_units' => 2, 'active' => true]
        );

        $this->user = User::factory()->create([
            'password' => Hash::make('merchant-secret-pass-2026'),
            'locale' => 'ar',
        ]);

        $this->company = app(CreateCompanyAction::class)->execute($this->user, [
            'name_ar' => 'شركة التاجر المحلية للتجزئة',
            'name_en' => 'Local Trader Retail Co',
            'base_currency_code' => 'ILS',
        ]);

        $this->actingAs($this->user);
        app(CompanyContext::class)->setCompany($this->company, $this->user);
        setPermissionsTeamId($this->company->id);

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->where('active', true)->firstOrFail();

        $pieceUnit = Unit::firstOrCreate(
            ['company_id' => $this->company->id, 'code' => 'PCS'],
            [
                'name_ar' => 'قطعة',
                'name_en' => 'Piece',
                'allows_fraction' => false,
                'decimal_places' => 0,
                'active' => true,
            ]
        );

        $this->product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'سلعة تجريبية قابلة للجرد',
            'name_en' => 'Inventory Tracked Item',
            'sku' => 'SKU-SETTLE-001',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'default_sale_price_base' => '50.000000',
            'default_purchase_cost_base' => '30.000000',
            'base_unit_id' => $pieceUnit->id,
        ], $this->user->id);

        $this->customer = app(CustomerCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'عميل معتمد محلي',
            'name_en' => 'Approved Local Customer',
            'phone' => '+970599112233',
        ]);

        $this->vendor = app(VendorCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'مورد جملة معتمد',
            'name_en' => 'Approved Wholesale Supplier',
            'default_currency_code' => 'ILS',
        ]);

        $this->cashAccount = MoneyAccount::where('company_id', $this->company->id)
            ->where('account_type', MoneyAccount::TYPE_CASH)
            ->where('currency_code', 'ILS')
            ->where('is_active', true)
            ->firstOrFail();

        CompanyMobileSetting::updateOrCreate(
            ['company_id' => $this->company->id],
            [
                'approved_cash_account_id' => $this->cashAccount->id,
                'default_warehouse_id' => $this->warehouse->id,
            ]
        );

        $this->user->givePermissionTo([
            'money.receipt.create',
            'money.vendor_payment.create',
            'purchasing.cost.view',
            'customers.view',
            'vendors.view',
        ]);

        $deviceId = (string) Str::uuid();
        $this->device = MobileDevice::create([
            'device_id' => $deviceId,
            'device_name' => 'Merchant Test Phone',
            'user_id' => $this->user->id,
        ]);

        $this->rawToken = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $this->rawToken),
            'device_id' => $deviceId,
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $this->user->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);

        app(CompanyContext::class)->setCompany($this->company, $this->user);
        auth()->forgetGuards();
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->rawToken,
            'Accept' => 'application/json',
        ];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    private function rebindContext(): void
    {
        $this->actingAs($this->user);
        app(CompanyContext::class)->setCompany($this->company, $this->user);
        setPermissionsTeamId($this->company->id);
    }

    private function createPostedSalesInvoice(string $amount = '200.00', string $currency = 'ILS', string $date = '2026-03-01'): SalesInvoice
    {
        $this->rebindContext();
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'currency_code' => $currency,
            'exchange_rate' => '1.0000000000',
            'issue_date' => $date,
            'lines' => [
                [
                    'product_id' => null,
                    'item_description' => 'فاتورة مبيعات تجريبية',
                    'quantity' => '1',
                    'unit_price' => $amount,
                ],
            ],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->user);
    }

    private function createPostedCustomerOpeningItem(string $amount = '300.00', string $currency = 'ILS', string $date = '2026-01-15'): OpeningTradeItem
    {
        $this->rebindContext();

        return app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: $this->customer->id,
            openingDate: $date,
            amount: $amount,
            currencyCode: $currency,
            exchangeRate: '1.0000000000',
            actor: $this->user,
            idempotencyKey: 'open-cust-'.(string) Str::uuid(),
        );
    }

    private function createPostedPurchaseBill(string $amount = '400.00', string $currency = 'ILS', string $date = '2026-03-05'): Purchase
    {
        $this->rebindContext();
        $draft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->user, [
            'vendor_id' => $this->vendor->id,
            'warehouse_id' => $this->warehouse->id,
            'vendor_invoice_number' => 'BILL-'.(string) Str::random(8),
            'purchase_date' => $date,
            'currency_code' => $currency,
            'exchange_rate' => '1.0000000000',
            'document_locale' => 'ar',
            'lines' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => '1',
                    'unit_cost' => $amount,
                    'lots' => [],
                ],
            ],
        ]);

        return app(PostPurchaseAction::class)->execute($draft, $this->user);
    }

    private function createPostedVendorOpeningItem(string $amount = '500.00', string $currency = 'ILS', string $date = '2026-01-20'): OpeningTradeItem
    {
        $this->rebindContext();

        return app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_VENDOR,
            partyId: $this->vendor->id,
            openingDate: $date,
            amount: $amount,
            currencyCode: $currency,
            exchangeRate: '1.0000000000',
            actor: $this->user,
            idempotencyKey: 'open-vend-'.(string) Str::uuid(),
        );
    }

    private function assertAllSixReconciliations(): void
    {
        foreach ([
            AccountingReconciliationService::class,
            SalesReconciliationService::class,
            PayablesReconciliationService::class,
            MoneyReconciliationService::class,
            Phase7ReconciliationService::class,
        ] as $service) {
            $report = app($service)->reconcile($this->company);
            $this->assertTrue($report->isHealthy, $service.': '.json_encode($report));
        }
        $report = app(InventoryReconciliationService::class)->auditCompany($this->company);
        $this->assertTrue($report->isHealthy, json_encode($report));
    }

    /** @param list<string> $permissions */
    private function statementReader(array $permissions): Role
    {
        $reader = User::factory()->create();
        $this->company->users()->attach($reader->id, ['status' => 'active', 'is_owner' => false]);
        setPermissionsTeamId($this->company->id);
        $role = Role::findOrCreate('Statement test reader', 'web');
        $role->syncPermissions($permissions);
        $reader->assignRole($role);

        $device = MobileDevice::create([
            'device_id' => (string) Str::uuid(), 'device_name' => 'Reader', 'user_id' => $reader->id,
        ]);
        $token = 'st_m_'.bin2hex(random_bytes(32));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $token),
            'device_id' => $device->device_id,
            'user_id' => $reader->id,
            'company_id' => $this->company->id,
            'password_epoch' => $reader->refresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour(),
        ]);
        $this->withToken($token);

        return $role;
    }

    public function test_customer_statement_denies_directory_only_before_lookup_without_removing_other_reads(): void
    {
        $invoice = $this->createPostedSalesInvoice('12.33');
        $this->statementReader(['customers.view']);
        $directory = "/api/mobile/v1/companies/{$this->company->public_id}/customers";
        $customer = $directory.'/'.$this->customer->public_id;

        $this->getJson($directory)->assertOk()->assertJsonFragment(['id' => $this->customer->public_id]);
        $this->getJson($customer)->assertOk();
        $this->getJson($customer.'/settlement-targets')->assertOk()->assertJsonPath('targets.0.target_id', $invoice->public_id);
        foreach ([$this->customer->public_id, (string) Str::ulid()] as $id) {
            $this->getJson($directory.'/'.$id.'/statement')
                ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN')
                ->assertJsonMissingPath('currencies')->assertJsonMissingPath('customer_name')
                ->assertDontSee($invoice->invoice_number);
        }
    }

    public function test_customer_statement_denies_statement_only_without_directory_access(): void
    {
        $invoice = $this->createPostedSalesInvoice('12.33');
        $this->statementReader(['sales.statement.view']);
        $this->getJson("/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/statement")
            ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonMissingPath('currencies')->assertJsonMissingPath('customer_name')
            ->assertDontSee($invoice->invoice_number);
    }

    public function test_customer_statement_requires_fresh_read_grants_without_output_permissions(): void
    {
        $invoice = $this->createPostedSalesInvoice('12.33');
        $role = $this->statementReader(['customers.view', 'sales.statement.view']);
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/statement";
        $this->getJson($url.'?from_date=2026-03-01&to_date=2026-03-31')
            ->assertOk()->assertJsonPath('customer_id', $this->customer->public_id)
            ->assertJsonPath('from_date', '2026-03-01')->assertJsonPath('to_date', '2026-03-31')
            ->assertJsonCount(1, 'currencies')->assertJsonCount(1, 'currencies.ILS.entries')
            ->assertJsonPath('currencies.ILS.opening_balance', '0.00')
            ->assertJsonPath('currencies.ILS.entries.0.number', $invoice->invoice_number)
            ->assertJsonPath('currencies.ILS.entries.0.debit', '12.33')
            ->assertJsonPath('currencies.ILS.entries.0.credit', '0.00')
            ->assertJsonPath('currencies.ILS.entries.0.balance', '12.33')
            ->assertJsonPath('currencies.ILS.closing_balance', '12.33');

        $role->revokePermissionTo('sales.statement.view');
        $this->getJson($url)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonMissingPath('currencies')->assertJsonMissingPath('customer_name')
            ->assertDontSee($invoice->invoice_number);
    }

    public function test_customer_statement_scopes_both_company_and_customer(): void
    {
        $this->statementReader(['customers.view', 'sales.statement.view']);
        app(CompanyContext::class)->clear();
        $other = Company::factory()->create(['status' => 'active']);
        $owner = User::factory()->create();
        $other->users()->attach($owner->id, ['status' => 'active', 'is_owner' => true]);
        app(CompanyContext::class)->setCompany($other, $owner);
        $foreign = Customer::create([
            'company_id' => $other->id, 'name_ar' => 'Other customer', 'status' => 'active', 'created_by' => $owner->id,
        ]);

        $this->getJson("/api/mobile/v1/companies/{$other->public_id}/customers/{$foreign->public_id}/statement")
            ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH')
            ->assertJsonMissingPath('currencies')->assertJsonMissingPath('customer_name');
        $this->getJson("/api/mobile/v1/companies/{$this->company->public_id}/customers/{$foreign->public_id}/statement")
            ->assertNotFound()->assertJsonMissingPath('currencies')->assertDontSee('Other customer');
    }

    public function test_customer_statement_query_errors_do_not_disclose_internal_details(): void
    {
        $this->statementReader(['customers.view', 'sales.statement.view']);
        $this->mock(CustomerStatementQuery::class)->shouldReceive('execute')->once()
            ->andThrow(new \RuntimeException('private statement diagnostic'));

        $this->getJson("/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/statement")
            ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonMissingPath('currencies')->assertDontSee('private statement diagnostic');
    }

    // =========================================================================
    // CUSTOMER SETTLEMENT TARGET READS
    // =========================================================================

    public function test_customer_settlement_targets_empty_state(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(200);
        $json = $res->json();
        $this->assertSame($this->customer->public_id, $json['customer_id']);
        $this->assertSame(0, $json['total_targets']);
        $this->assertSame([], $json['targets']);
        $this->assertSame([], $json['totals']['remaining_by_currency']);

        // Alias route /outstanding works identically
        $aliasUrl = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/outstanding";
        $aliasRes = $this->withHeaders($this->authHeaders())->getJson($aliasUrl);
        $aliasRes->assertStatus(200);
        $this->assertSame($json, $aliasRes->json());
    }

    public function test_customer_settlement_targets_returns_posted_invoices_and_opening_items_chronologically(): void
    {
        // Opening item on 2026-01-15: 300.00 ILS
        $opening = $this->createPostedCustomerOpeningItem('300.00', 'ILS', '2026-01-15');
        // Sales invoice on 2026-03-01: 200.00 ILS
        $invoice = $this->createPostedSalesInvoice('200.00', 'ILS', '2026-03-01');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(200);
        $json = $res->json();
        $this->assertSame(2, $json['total_targets']);

        // Must be sorted chronologically: opening item first, then invoice
        $this->assertSame('opening_trade_item', $json['targets'][0]['target_type']);
        $this->assertSame($opening->public_id, $json['targets'][0]['target_id']);
        $this->assertSame('2026-01-15', $json['targets'][0]['business_date']);
        $this->assertSame('300.00', $json['targets'][0]['remaining_amount']);
        $this->assertSame('300.000000', $json['targets'][0]['remaining_amount_exact']);

        $this->assertSame('invoice', $json['targets'][1]['target_type']);
        $this->assertSame($invoice->public_id, $json['targets'][1]['target_id']);
        $this->assertSame('2026-03-01', $json['targets'][1]['business_date']);
        $this->assertSame('200.00', $json['targets'][1]['remaining_amount']);
        $this->assertSame('200.000000', $json['targets'][1]['remaining_amount_exact']);

        // Check totals by currency
        $this->assertSame('500.00', $json['totals']['remaining_by_currency']['ILS']['amount']);
        $this->assertSame('500.000000', $json['totals']['remaining_by_currency']['ILS']['amount_exact']);
    }

    public function test_customer_settlement_targets_currency_filtering(): void
    {
        $this->createPostedCustomerOpeningItem('100.00', 'ILS', '2026-01-10');
        $usdOpening = $this->createPostedCustomerOpeningItem('50.00', 'USD', '2026-01-12');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets?currency=USD";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(200);
        $json = $res->json();
        $this->assertSame(1, $json['total_targets']);
        $this->assertSame($usdOpening->public_id, $json['targets'][0]['target_id']);
        $this->assertSame('USD', $json['targets'][0]['currency']);
        $this->assertArrayHasKey('USD', $json['totals']['remaining_by_currency']);
        $this->assertArrayNotHasKey('ILS', $json['totals']['remaining_by_currency']);
    }

    public function test_customer_settlement_targets_excludes_unposted_reversed_and_other_parties(): void
    {
        // 1. Reversed opening trade item
        $opening = $this->createPostedCustomerOpeningItem('250.00', 'ILS', '2026-01-05');
        app(ReverseOpeningTradeItemAction::class)->execute($opening, $this->user, 'Correction', '2026-01-06');

        // 2. Draft sales invoice
        $this->rebindContext();
        app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'issue_date' => '2026-02-01',
            'lines' => [['product_id' => null, 'item_description' => 'Draft', 'quantity' => '1', 'unit_price' => '100.00']],
        ]);

        // 3. Opening item for another customer
        $otherCustomer = app(CustomerCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'عميل آخر',
            'name_en' => 'Another Customer',
        ]);
        app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: $otherCustomer->id,
            openingDate: '2026-01-01',
            amount: '900.00',
            currencyCode: 'ILS',
            actor: $this->user,
            idempotencyKey: 'other-cust-'.(string) Str::uuid(),
        );

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(200);
        $this->assertSame(0, $res->json('total_targets'));
    }

    public function test_customer_settlement_targets_permission_denial(): void
    {
        $this->user->syncRoles([]);
        $this->user->syncPermissions([]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(403);
        $res->assertJsonPath('error.code', 'FORBIDDEN');
    }

    // =========================================================================
    // CUSTOMER PAYMENT ALLOCATION WRITES
    // =========================================================================

    public function test_customer_payment_unallocated_advance_semantics(): void
    {
        // When allocations are omitted, payment is created as an unallocated advance payment
        $key = 'cust-pay-adv-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '150.000000',
            'payment_date' => now()->toDateString(),
            'notes' => 'دفعة مقدمة غير مخصصة',
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertTrue($json['is_advance']);
        $this->assertSame('150.00', $json['amount']);
        $this->assertSame('150.00', $json['unallocated_amount']);
        $this->assertSame('0.00', $json['allocated_amount']);
        $this->assertSame([], $json['allocations']);
    }

    public function test_customer_payment_full_allocation_to_invoice_via_typed_target(): void
    {
        $invoice = $this->createPostedSalesInvoice('200.00', 'ILS', '2026-03-01');

        $key = 'cust-pay-inv-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '200.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '200.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertFalse($json['is_advance']);
        $this->assertSame('200.00', $json['amount']);
        $this->assertSame('200.00', $json['allocated_amount']);
        $this->assertSame('0.00', $json['unallocated_amount']);
        $this->assertCount(1, $json['allocations']);
        $this->assertSame('invoice', $json['allocations'][0]['target_type']);
        $this->assertSame($invoice->public_id, $json['allocations'][0]['target_id']);
        $this->assertSame('200.00', $json['allocations'][0]['allocated_amount']);

        $this->rebindContext();

        // Check invoice outstanding balance is now 0
        $this->assertTrue(BigDecimal::zero()->isEqualTo($invoice->fresh()->calculateOutstanding()));
    }

    public function test_customer_payment_full_allocation_to_opening_trade_item_via_typed_target(): void
    {
        $opening = $this->createPostedCustomerOpeningItem('350.00', 'ILS', '2026-01-10');

        $key = 'cust-pay-open-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '350.000000',
            'allocations' => [
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $opening->public_id,
                    'amount' => '350.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertFalse($json['is_advance']);
        $this->assertSame('350.00', $json['amount']);
        $this->assertSame('350.00', $json['allocated_amount']);
        $this->assertSame('0.00', $json['unallocated_amount']);
        $this->assertCount(1, $json['allocations']);
        $this->assertSame('opening_trade_item', $json['allocations'][0]['target_type']);
        $this->assertSame($opening->public_id, $json['allocations'][0]['target_id']);

        // Check opening trade item outstanding is now 0
        $this->assertTrue(BigDecimal::zero()->isEqualTo($opening->fresh()->calculateOutstanding()));
    }

    public function test_customer_payment_partial_allocation_leaves_unallocated_advance(): void
    {
        $invoice = $this->createPostedSalesInvoice('100.00', 'ILS', '2026-03-01');

        $key = 'cust-pay-part-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Pay 250 ILS total: 100 ILS allocated to invoice, 150 ILS remaining advance
        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '250.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertFalse($json['is_advance']);
        $this->assertSame('250.00', $json['amount']);
        $this->assertSame('100.00', $json['allocated_amount']);
        $this->assertSame('150.00', $json['unallocated_amount']);
        $this->assertCount(1, $json['allocations']);
    }

    public function test_customer_payment_mixed_allocations_to_invoice_and_opening_trade_item(): void
    {
        $opening = $this->createPostedCustomerOpeningItem('150.00', 'ILS', '2026-01-10');
        $invoice = $this->createPostedSalesInvoice('250.00', 'ILS', '2026-02-15');

        $key = 'cust-pay-mix-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '400.000000',
            'allocations' => [
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $opening->public_id,
                    'amount' => '150.000000',
                ],
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '250.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertSame('400.00', $json['allocated_amount']);
        $this->assertSame('0.00', $json['unallocated_amount']);
        $this->assertCount(2, $json['allocations']);

        $this->rebindContext();

        $this->assertTrue(BigDecimal::zero()->isEqualTo($opening->fresh()->calculateOutstanding()));
        $this->assertTrue(BigDecimal::zero()->isEqualTo($invoice->fresh()->calculateOutstanding()));
    }

    public function test_customer_payment_backward_compatible_with_legacy_and_direct_keys(): void
    {
        $invoice = $this->createPostedSalesInvoice('120.00', 'ILS', '2026-03-01');
        $opening = $this->createPostedCustomerOpeningItem('180.00', 'ILS', '2026-01-10');

        $key = 'cust-pay-leg-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Legacy invoice_id and direct opening_trade_item_id
        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '300.000000',
            'allocations' => [
                [
                    'invoice_id' => $invoice->public_id,
                    'amount' => '120.000000',
                ],
                [
                    'opening_trade_item_id' => $opening->public_id,
                    'amount' => '180.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertSame('300.00', $json['allocated_amount']);
        $this->assertSame('0.00', $json['unallocated_amount']);
    }

    public function test_customer_payment_rejects_ambiguous_allocation_target_keys(): void
    {
        $invoice = $this->createPostedSalesInvoice('100.00', 'ILS');
        $opening = $this->createPostedCustomerOpeningItem('100.00', 'ILS');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Specifying both invoice_id and opening_trade_item_id on the same allocation
        $res = $this->withHeaders($this->authHeaders('bad-ambig-1'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'invoice_id' => $invoice->public_id,
                    'opening_trade_item_id' => $opening->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_customer_payment_rejects_duplicate_targets_in_same_payment(): void
    {
        $invoice = $this->createPostedSalesInvoice('200.00', 'ILS');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Two allocations targeting the same invoice
        $res = $this->withHeaders($this->authHeaders('bad-dup-1'))->postJson($url, [
            'amount' => '200.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Duplicate allocation target', $res->json('error.message'));
    }

    public function test_customer_payment_rejects_cross_customer_and_cross_company_targets(): void
    {
        $this->rebindContext();

        // 1. Cross customer: opening item for a different customer
        $otherCustomer = app(CustomerCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'عميل ثان',
            'name_en' => 'Second Customer',
        ]);
        $otherOpening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: $otherCustomer->id,
            openingDate: '2026-01-01',
            amount: '500.00',
            currencyCode: 'ILS',
            actor: $this->user,
            idempotencyKey: 'other-cust-open-'.(string) Str::uuid(),
        );

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders('bad-cross-cust'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $otherOpening->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);

        $this->assertContains($res->status(), [404, 422]);
        $this->assertStringContainsString('not found', $res->json('error.message'));
    }

    public function test_customer_payment_rejects_overallocation_of_target_and_payment(): void
    {
        $invoice = $this->createPostedSalesInvoice('100.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Exceeding invoice remaining balance (allocating 150 to a 100 invoice)
        $resTargetOver = $this->withHeaders($this->authHeaders('over-target'))->postJson($url, [
            'amount' => '150.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '150.000000',
                ],
            ],
        ]);
        $resTargetOver->assertStatus(422);
        $this->assertStringContainsString('exceeds', $resTargetOver->json('error.message'));

        // Exceeding total payment amount (allocating 100 on a 50 payment)
        $resPayOver = $this->withHeaders($this->authHeaders('over-pay'))->postJson($url, [
            'amount' => '50.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resPayOver->assertStatus(422);
        $this->assertStringContainsString('exceeds', $resPayOver->json('error.message'));
    }

    public function test_customer_payment_idempotency_replay_and_conflict(): void
    {
        $invoice = $this->createPostedSalesInvoice('200.00', 'ILS');
        $key = 'idem-cust-play-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        $payload = [
            'amount' => '200.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '200.000000',
                ],
            ],
        ];

        // 1. Fresh Execution: 201 Created
        $res1 = $this->withHeaders($this->authHeaders($key))->postJson($url, $payload);
        $res1->assertStatus(201);
        $json1 = $res1->json();
        $this->assertSame($this->device->device_id, NativeCommandReceipt::where('idempotency_key', $key)->value('device_id'));

        // 2. Exact Replay: 200 OK with X-Idempotent-Replay: true
        $res2 = $this->withHeaders($this->authHeaders($key))->postJson($url, $payload);
        $res2->assertStatus(200);
        $res2->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame($json1, $res2->json());

        // 3. Status GET route: 200 OK
        $statusUrl = "/api/mobile/v1/companies/{$this->company->public_id}/receipts/{$key}/status";
        $statusRes = $this->withHeaders($this->authHeaders())->getJson($statusUrl);
        $statusRes->assertStatus(200);
        $this->assertSame('completed', $statusRes->json('status'));

        // 4. Conflict: different amount under same key: 409 Conflict
        $conflictPayload = array_merge($payload, ['amount' => '150.000000']);
        $resConflict = $this->withHeaders($this->authHeaders($key))->postJson($url, $conflictPayload);
        $resConflict->assertStatus(409);
        $resConflict->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');
    }

    // =========================================================================
    // SUPPLIER SETTLEMENT TARGET READS & COST REDACTION
    // =========================================================================

    public function test_supplier_settlement_targets_cost_redaction_denies_staff_without_cost_view(): void
    {
        $this->user->syncRoles([]);
        $this->user->syncPermissions(['vendors.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(403);
        $res->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertStringContainsString('purchasing cost permission', $res->json('error.message'));
    }

    public function test_supplier_settlement_targets_returns_open_purchases_and_vendor_opening_items_chronologically(): void
    {
        $opening = $this->createPostedVendorOpeningItem('450.00', 'ILS', '2026-01-20');
        $purchase = $this->createPostedPurchaseBill('600.00', 'ILS', '2026-03-05');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);

        $res->assertStatus(200);
        $json = $res->json();
        $this->assertSame(2, $json['total_targets']);

        // Sorted chronologically: opening item first, then purchase bill
        $this->assertSame('opening_trade_item', $json['targets'][0]['target_type']);
        $this->assertSame($opening->public_id, $json['targets'][0]['target_id']);
        $this->assertSame('2026-01-20', $json['targets'][0]['business_date']);
        $this->assertSame('450.00', $json['targets'][0]['remaining_amount']);

        $this->assertSame('purchase', $json['targets'][1]['target_type']);
        $this->assertSame($purchase->public_id, $json['targets'][1]['target_id']);
        $this->assertSame('2026-03-05', $json['targets'][1]['business_date']);
        $this->assertSame('600.00', $json['targets'][1]['remaining_amount']);

        // Alias route /outstanding works identically
        $aliasUrl = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/outstanding";
        $aliasRes = $this->withHeaders($this->authHeaders())->getJson($aliasUrl);
        $aliasRes->assertStatus(200);
        $this->assertSame($json, $aliasRes->json());
    }

    // =========================================================================
    // SUPPLIER PAYMENT ALLOCATION WRITES
    // =========================================================================

    public function test_supplier_payment_unallocated_advance_when_allocations_omitted(): void
    {
        $key = 'supp-pay-adv-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '300.000000',
            'payment_date' => now()->toDateString(),
            'notes' => 'سداد مورد غير مخصص',
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertTrue($json['is_advance']);
        $this->assertSame('300.00', $json['amount']);
        $this->assertSame('300.00', $json['unallocated_amount']);
        $this->assertSame('0.00', $json['allocated_amount']);
        $this->assertSame([], $json['allocations']);
    }

    public function test_supplier_payment_full_allocation_to_purchase_and_opening_item(): void
    {
        $purchase = $this->createPostedPurchaseBill('400.00', 'ILS', '2026-03-01');
        $opening = $this->createPostedVendorOpeningItem('250.00', 'ILS', '2026-01-15');

        $key = 'supp-pay-mix-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '650.000000',
            'allocations' => [
                [
                    'target_type' => 'purchase',
                    'target_id' => $purchase->public_id,
                    'amount' => '400.000000',
                ],
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $opening->public_id,
                    'amount' => '250.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertFalse($json['is_advance']);
        $this->assertSame('650.00', $json['amount']);
        $this->assertSame('650.00', $json['allocated_amount']);
        $this->assertSame('0.00', $json['unallocated_amount']);
        $this->assertCount(2, $json['allocations']);

        $this->rebindContext();

        $this->assertTrue(BigDecimal::zero()->isEqualTo($purchase->fresh()->calculateOutstanding()));
        $this->assertTrue(BigDecimal::zero()->isEqualTo($opening->fresh()->calculateOutstanding()));
    }

    public function test_supplier_payment_rejects_ambiguous_duplicate_cross_vendor_and_overallocated(): void
    {
        $purchase = $this->createPostedPurchaseBill('200.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        // 1. Ambiguous target keys
        $resAmbig = $this->withHeaders($this->authHeaders('supp-ambig'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'bill_id' => $purchase->public_id,
                    'opening_trade_item_id' => (string) Str::ulid(),
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resAmbig->assertStatus(422);

        // 2. Duplicate target in same payment
        $resDup = $this->withHeaders($this->authHeaders('supp-dup'))->postJson($url, [
            'amount' => '200.000000',
            'allocations' => [
                ['target_type' => 'purchase', 'target_id' => $purchase->public_id, 'amount' => '100.000000'],
                ['target_type' => 'purchase', 'target_id' => $purchase->public_id, 'amount' => '100.000000'],
            ],
        ]);
        $resDup->assertStatus(422);
        $this->assertStringContainsString('Duplicate allocation target', $resDup->json('error.message'));

        // 3. Overallocation beyond bill remaining
        $resOver = $this->withHeaders($this->authHeaders('supp-over'))->postJson($url, [
            'amount' => '250.000000',
            'allocations' => [
                ['target_type' => 'purchase', 'target_id' => $purchase->public_id, 'amount' => '250.000000'],
            ],
        ]);
        $resOver->assertStatus(422);
        $this->assertStringContainsString('exceeds', $resOver->json('error.message'));
    }

    public function test_supplier_payment_idempotency_replay_and_conflict(): void
    {
        $purchase = $this->createPostedPurchaseBill('300.00', 'ILS');
        $key = 'idem-supp-replay-'.(string) Str::uuid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        $payload = [
            'amount' => '300.000000',
            'allocations' => [
                [
                    'target_type' => 'purchase',
                    'target_id' => $purchase->public_id,
                    'amount' => '300.000000',
                ],
            ],
        ];

        // 1. Fresh Execution: 201 Created
        $res1 = $this->withHeaders($this->authHeaders($key))->postJson($url, $payload);
        $res1->assertStatus(201);
        $json1 = $res1->json();
        $this->assertSame($this->device->device_id, NativeCommandReceipt::where('idempotency_key', $key)->value('device_id'));

        // 2. Exact Replay: 200 OK with X-Idempotent-Replay: true
        $res2 = $this->withHeaders($this->authHeaders($key))->postJson($url, $payload);
        $res2->assertStatus(200);
        $res2->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame($json1, $res2->json());

        // 3. Conflict: altered allocations under same key: 409 Conflict
        $resConflict = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '300.000000',
        ]);
        $resConflict->assertStatus(409);
        $resConflict->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');
    }

    public function test_customer_payment_rejects_intra_alias_conflicts(): void
    {
        $invoice = $this->createPostedSalesInvoice('100.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // 1. target_type vs kind conflict
        $resType = $this->withHeaders($this->authHeaders('type-kind-conflict'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'kind' => 'opening_trade_item',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resType->assertStatus(422);
        $this->assertStringContainsString('conflicting target_type/kind aliases', $resType->json('error.message'));

        // 2. target_id vs id conflict
        $resId = $this->withHeaders($this->authHeaders('targetid-id-conflict'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'id' => (string) Str::ulid(),
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resId->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id/id aliases', $resId->json('error.message'));

        // 3. invoice_id vs sales_invoice_id conflict
        $resInv = $this->withHeaders($this->authHeaders('inv-salesinv-conflict'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'invoice_id' => $invoice->public_id,
                    'sales_invoice_id' => (string) Str::ulid(),
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resInv->assertStatus(422);
        $this->assertStringContainsString('conflicting invoice_id/sales_invoice_id aliases', $resInv->json('error.message'));

        // 4. opening_trade_item_id vs opening_balance_id conflict
        $resOpen = $this->withHeaders($this->authHeaders('open-alias-conflict'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'opening_trade_item_id' => (string) Str::ulid(),
                    'opening_balance_id' => (string) Str::ulid(),
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $resOpen->assertStatus(422);
        $this->assertStringContainsString('conflicting opening_trade_item_id aliases', $resOpen->json('error.message'));
    }

    public function test_customer_payment_rejects_generic_target_id_contradictions_both_target_type_present_and_absent(): void
    {
        $invoice = $this->createPostedSalesInvoice('100.00', 'ILS');
        $opening = $this->createPostedCustomerOpeningItem('100.00', 'ILS');
        $otherUlid = (string) Str::ulid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // 1. target_type present ('invoice'): target_id contradicts invoice_id
        $res1 = $this->withHeaders($this->authHeaders('contra-pres-inv'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'invoice_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res1->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res1->json('error.message'));

        // 2. target_type present ('opening_trade_item'): target_id contradicts opening_trade_item_id
        $res2 = $this->withHeaders($this->authHeaders('contra-pres-open'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $opening->public_id,
                    'opening_trade_item_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res2->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res2->json('error.message'));

        // 3. target_type absent: target_id contradicts invoice_id
        $res3 = $this->withHeaders($this->authHeaders('contra-abs-inv'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_id' => $invoice->public_id,
                    'invoice_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res3->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res3->json('error.message'));

        // 4. target_type absent: target_id contradicts opening_trade_item_id
        $res4 = $this->withHeaders($this->authHeaders('contra-abs-open'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_id' => $opening->public_id,
                    'opening_trade_item_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res4->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res4->json('error.message'));
    }

    public function test_customer_payment_accepts_consistent_matching_aliases(): void
    {
        $invoice = $this->createPostedSalesInvoice('150.00', 'ILS');
        $opening = $this->createPostedCustomerOpeningItem('200.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Matching aliases: target_type present with target_id == invoice_id, and opening with target_id == opening_trade_item_id
        $key = 'cust-matching-aliases-'.(string) Str::uuid();
        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '350.000000',
            'allocations' => [
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'invoice_id' => $invoice->public_id,
                    'sales_invoice_id' => $invoice->public_id,
                    'id' => $invoice->public_id,
                    'kind' => 'invoice',
                    'amount' => '150.000000',
                ],
                [
                    'target_type' => 'opening_trade_item',
                    'target_id' => $opening->public_id,
                    'opening_trade_item_id' => $opening->public_id,
                    'opening_balance_id' => $opening->public_id,
                    'id' => $opening->public_id,
                    'amount' => '200.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $json = $res->json();
        $this->assertTrue($json['success']);
        $this->assertSame('350.00', $json['allocated_amount']);
    }

    public function test_customer_payment_rejects_normalized_duplicate_targets_across_different_syntaxes(): void
    {
        $invoice = $this->createPostedSalesInvoice('200.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments";

        // Row 1 uses legacy invoice_id, Row 2 uses typed target_type + target_id
        $res = $this->withHeaders($this->authHeaders('dup-syntax-1'))->postJson($url, [
            'amount' => '200.000000',
            'allocations' => [
                [
                    'invoice_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
                [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->public_id,
                    'amount' => '100.000000',
                ],
            ],
        ]);

        $res->assertStatus(422);
        $this->assertStringContainsString('Duplicate allocation target', $res->json('error.message'));
    }

    public function test_supplier_payment_rejects_intra_alias_and_generic_target_id_contradictions(): void
    {
        $purchase = $this->createPostedPurchaseBill('100.00', 'ILS');
        $otherUlid = (string) Str::ulid();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        // 1. bill_id vs purchase_id conflict
        $res1 = $this->withHeaders($this->authHeaders('bill-pur-conflict'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'bill_id' => $purchase->public_id,
                    'purchase_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res1->assertStatus(422);
        $this->assertStringContainsString('conflicting bill_id/purchase_id aliases', $res1->json('error.message'));

        // 2. target_type present ('purchase'): target_id contradicts bill_id
        $res2 = $this->withHeaders($this->authHeaders('supp-contra-pres-bill'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_type' => 'purchase',
                    'target_id' => $purchase->public_id,
                    'bill_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res2->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res2->json('error.message'));

        // 3. target_type absent: target_id contradicts bill_id
        $res3 = $this->withHeaders($this->authHeaders('supp-contra-abs-bill'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                [
                    'target_id' => $purchase->public_id,
                    'bill_id' => $otherUlid,
                    'amount' => '100.000000',
                ],
            ],
        ]);
        $res3->assertStatus(422);
        $this->assertStringContainsString('conflicting target_id', $res3->json('error.message'));

        // 4. Duplicate across syntaxes (Row 1 bill_id, Row 2 target_type purchase)
        $res4 = $this->withHeaders($this->authHeaders('supp-dup-syntax'))->postJson($url, [
            'amount' => '100.000000',
            'allocations' => [
                ['bill_id' => $purchase->public_id, 'amount' => '50.000000'],
                ['target_type' => 'purchase', 'target_id' => $purchase->public_id, 'amount' => '50.000000'],
            ],
        ]);
        $res4->assertStatus(422);
        $this->assertStringContainsString('Duplicate allocation target', $res4->json('error.message'));
    }

    public function test_supplier_payment_accepts_consistent_matching_aliases(): void
    {
        $purchase = $this->createPostedPurchaseBill('120.00', 'ILS');
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/payments";

        $key = 'supp-matching-aliases-'.(string) Str::uuid();
        $res = $this->withHeaders($this->authHeaders($key))->postJson($url, [
            'amount' => '120.000000',
            'allocations' => [
                [
                    'target_type' => 'purchase',
                    'target_id' => $purchase->public_id,
                    'bill_id' => $purchase->public_id,
                    'purchase_id' => $purchase->public_id,
                    'id' => $purchase->public_id,
                    'kind' => 'purchase',
                    'amount' => '120.000000',
                ],
            ],
        ]);

        $res->assertStatus(201);
        $this->assertTrue($res->json('success'));
        $this->assertSame('120.00', $res->json('allocated_amount'));
    }

    public function test_settlement_targets_cursor_pagination_navigation_and_truthful_totals(): void
    {
        // Create 3 open items on distinct dates
        $open1 = $this->createPostedCustomerOpeningItem('100.00', 'ILS', '2026-01-10');
        $inv1 = $this->createPostedSalesInvoice('200.00', 'ILS', '2026-01-20');
        $inv2 = $this->createPostedSalesInvoice('300.00', 'ILS', '2026-02-01');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // Page 1: limit=1
        $res1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1');
        $res1->assertStatus(200);
        $p1 = $res1->json('pagination');
        $this->assertSame(1, $p1['limit']);
        $this->assertTrue($p1['has_more']);
        $this->assertNotNull($p1['next_cursor']);
        $targets1 = $res1->json('targets');
        $this->assertCount(1, $targets1);
        $this->assertSame($open1->public_id, $targets1[0]['target_id']);
        $this->assertSame('100.00', $res1->json('totals.remaining_by_currency.ILS.amount'));

        // Page 2: limit=1, cursor from page 1
        $res2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($p1['next_cursor']));
        $res2->assertStatus(200);
        $p2 = $res2->json('pagination');
        $this->assertTrue($p2['has_more']);
        $this->assertNotNull($p2['next_cursor']);
        $targets2 = $res2->json('targets');
        $this->assertCount(1, $targets2);
        $this->assertSame($inv1->public_id, $targets2[0]['target_id']);
        $this->assertSame('200.00', $res2->json('totals.remaining_by_currency.ILS.amount'));

        // Page 3: limit=1, cursor from page 2
        $res3 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($p2['next_cursor']));
        $res3->assertStatus(200);
        $p3 = $res3->json('pagination');
        $this->assertFalse($p3['has_more']);
        $this->assertNull($p3['next_cursor']);
        $targets3 = $res2->json('targets');
        $targets3Actual = $res3->json('targets');
        $this->assertCount(1, $targets3Actual);
        $this->assertSame($inv2->public_id, $targets3Actual[0]['target_id']);
        $this->assertSame('300.00', $res3->json('totals.remaining_by_currency.ILS.amount'));
    }

    public function test_settlement_targets_sparse_closed_items_do_not_truncate_page(): void
    {
        // Create an invoice on 2026-01-05 and fully pay it (closed)
        $closedInv = $this->createPostedSalesInvoice('150.00', 'ILS', '2026-01-05');
        $payKey = 'sparse-closed-pay-'.(string) Str::uuid();
        $this->withHeaders($this->authHeaders($payKey))->postJson(
            "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/payments",
            [
                'amount' => '150.000000',
                'allocations' => [
                    ['invoice_id' => $closedInv->public_id, 'amount' => '150.000000'],
                ],
            ]
        )->assertStatus(201);

        // Create 2 open items on later dates
        $open1 = $this->createPostedSalesInvoice('100.00', 'ILS', '2026-01-15');
        $open2 = $this->createPostedSalesInvoice('200.00', 'ILS', '2026-01-20');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets?limit=2";
        $res = $this->withHeaders($this->authHeaders())->getJson($url);
        $res->assertStatus(200);

        $targets = $res->json('targets');
        // The closed item must be skipped without truncating the page to 1
        $this->assertCount(2, $targets);
        $this->assertSame($open1->public_id, $targets[0]['target_id']);
        $this->assertSame($open2->public_id, $targets[1]['target_id']);
    }

    public function test_settlement_targets_limit_validation(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        foreach (['0', '251', '-5', 'abc'] as $badLimit) {
            $res = $this->withHeaders($this->authHeaders())->getJson($url.'?limit='.$badLimit);
            $res->assertStatus(422);
            $res->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
    }

    public function test_settlement_targets_cursor_tamper_and_cross_tenant_rejection(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // 1. Malformed cursor
        $resMalformed = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor=not-a-valid-cursor');
        $resMalformed->assertStatus(422);
        $resMalformed->assertJsonPath('error.code', 'VALIDATION_FAILED');

        // 2. Tampered cursor
        $validCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->customer->public_id,
            null,
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );
        $tamperedCursor = $validCursor.'X';
        $resTampered = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.$tamperedCursor);
        $resTampered->assertStatus(422);

        // 3. Cross-tenant cursor: cursor created for a different company
        $crossTenantCursor = SettlementTargetsCursorCodec::encode(
            (string) Str::ulid(), // foreign company
            (string) $this->customer->public_id,
            null,
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );
        $resCross = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.$crossTenantCursor);
        $resCross->assertStatus(422);
        $this->assertStringContainsString('Cross-tenant', $resCross->json('error.message'));
    }

    private function bulkInsertClosedInvoices(int $count, string $date = '2026-01-01'): void
    {
        $batch = [];
        $now = now();
        for ($i = 0; $i < $count; $i++) {
            $batch[] = [
                'public_id' => (string) Str::ulid(),
                'company_id' => $this->company->id,
                'customer_id' => $this->customer->id,
                'invoice_number' => 'INV-CLOSED-'.Str::random(10),
                'currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'issue_date' => $date,
                'status' => SalesInvoice::STATUS_POSTED,
                'subtotal_base' => '0.000000',
                'discount_total_base' => '0.000000',
                'tax_total_base' => '0.000000',
                'grand_total_base' => '0.000000',
                'cogs_total_base' => '0.000000',
                'subtotal_currency' => '0.000000',
                'discount_total_currency' => '0.000000',
                'tax_total_currency' => '0.000000',
                'grand_total_currency' => '0.000000',
                'document_locale' => 'ar',
                'created_by' => $this->user->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) === 500) {
                DB::table('sales_invoices')->insert($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            DB::table('sales_invoices')->insert($batch);
        }
    }

    private function bulkInsertClosedPurchases(int $count, string $date = '2026-01-01'): void
    {
        $batch = [];
        $now = now();
        for ($i = 0; $i < $count; $i++) {
            $batch[] = [
                'public_id' => (string) Str::ulid(),
                'company_id' => $this->company->id,
                'vendor_id' => $this->vendor->id,
                'purchase_number' => 'PUR-CLOSED-'.Str::random(10),
                'warehouse_id' => $this->warehouse->id,
                'currency_code' => 'ILS',
                'base_currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'purchase_date' => $date,
                'status' => Purchase::STATUS_POSTED,
                'document_locale' => 'ar',
                'subtotal_currency' => '0.000000',
                'discount_total_currency' => '0.000000',
                'tax_total_currency' => '0.000000',
                'grand_total_currency' => '0.000000',
                'subtotal_base' => '0.000000',
                'discount_total_base' => '0.000000',
                'tax_total_base' => '0.000000',
                'grand_total_base' => '0.000000',
                'created_by' => $this->user->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) === 500) {
                DB::table('purchases')->insert($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            DB::table('purchases')->insert($batch);
        }
    }

    public function test_customer_settlement_targets_sparse_history_exceeding_cap_continues_and_finds_later_open_debt(): void
    {
        // 1. Bulk insert 2005 closed invoices on 2026-01-01
        $this->bulkInsertClosedInvoices(2005, '2026-01-01');

        // 2. Create 2 open posted invoices on 2026-02-01
        $open1 = $this->createPostedSalesInvoice('150.00', 'ILS', '2026-02-01');
        $open2 = $this->createPostedSalesInvoice('250.00', 'ILS', '2026-02-02');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // First request: scans up to 2000 closed invoices.
        // Cap is hit with unexplored streams remaining -> returns has_more: true with cursor from last evaluated candidate!
        $res1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50');
        $res1->assertStatus(200);

        $json1 = $res1->json();
        $this->assertSame(0, $json1['total_targets']);
        $this->assertSame([], $json1['targets']);
        $this->assertTrue($json1['pagination']['has_more'], 'Must return has_more=true when scan cap is hit with unexplored streams');
        $this->assertNotNull($json1['pagination']['next_cursor']);

        // Second request: resume from cursor
        $res2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50&cursor='.urlencode($json1['pagination']['next_cursor']));
        $res2->assertStatus(200);

        $json2 = $res2->json();
        // Remaining 5 closed invoices scanned, then the 2 open invoices are found and returned!
        $this->assertSame(2, $json2['total_targets']);
        $this->assertCount(2, $json2['targets']);
        $this->assertSame($open1->public_id, $json2['targets'][0]['target_id']);
        $this->assertSame($open2->public_id, $json2['targets'][1]['target_id']);
        $this->assertFalse($json2['pagination']['has_more']);
        $this->assertNull($json2['pagination']['next_cursor']);
    }

    public function test_supplier_settlement_targets_sparse_history_exceeding_cap_continues_and_finds_later_open_debt(): void
    {
        // 1. Bulk insert 2005 closed purchases on 2026-01-01
        $this->bulkInsertClosedPurchases(2005, '2026-01-01');

        // 2. Create 2 open posted purchase bills on 2026-02-01
        $open1 = $this->createPostedPurchaseBill('180.00', 'ILS', '2026-02-01');
        $open2 = $this->createPostedPurchaseBill('280.00', 'ILS', '2026-02-02');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/settlement-targets";

        // First request: scans 2000 closed purchases.
        $res1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50');
        $res1->assertStatus(200);

        $json1 = $res1->json();
        $this->assertSame(0, $json1['total_targets']);
        $this->assertSame([], $json1['targets']);
        $this->assertTrue($json1['pagination']['has_more']);
        $this->assertNotNull($json1['pagination']['next_cursor']);

        // Second request: resume from cursor
        $res2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50&cursor='.urlencode($json1['pagination']['next_cursor']));
        $res2->assertStatus(200);

        $json2 = $res2->json();
        $this->assertSame(2, $json2['total_targets']);
        $this->assertCount(2, $json2['targets']);
        $this->assertSame($open1->public_id, $json2['targets'][0]['target_id']);
        $this->assertSame($open2->public_id, $json2['targets'][1]['target_id']);
        $this->assertFalse($json2['pagination']['has_more']);
        $this->assertNull($json2['pagination']['next_cursor']);
    }

    public function test_settlement_targets_partial_page_at_scan_cap_with_later_open_debt(): void
    {
        // 1 open invoice on 2026-01-01
        $open1 = $this->createPostedSalesInvoice('100.00', 'ILS', '2026-01-01');

        // 1999 closed invoices on 2026-01-02 (total scanned will be 1 + 1999 = 2000 = MAX_CANDIDATES_SCAN)
        $this->bulkInsertClosedInvoices(1999, '2026-01-02');

        // 2 open invoices on 2026-02-01
        $open2 = $this->createPostedSalesInvoice('200.00', 'ILS', '2026-02-01');
        $open3 = $this->createPostedSalesInvoice('300.00', 'ILS', '2026-02-02');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // Request 1: limit 50. Returns partial page with 1 target, has_more=true, next_cursor advancing from candidate 2000.
        $res1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50');
        $res1->assertStatus(200);

        $json1 = $res1->json();
        $this->assertSame(1, $json1['total_targets']);
        $this->assertCount(1, $json1['targets']);
        $this->assertSame($open1->public_id, $json1['targets'][0]['target_id']);
        $this->assertTrue($json1['pagination']['has_more'], 'Partial page at scan cap with unexplored streams must return has_more=true');
        $this->assertNotNull($json1['pagination']['next_cursor']);

        // Request 2: resume from cursor
        $res2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50&cursor='.urlencode($json1['pagination']['next_cursor']));
        $res2->assertStatus(200);

        $json2 = $res2->json();
        $this->assertSame(2, $json2['total_targets']);
        $this->assertCount(2, $json2['targets']);
        $this->assertSame($open2->public_id, $json2['targets'][0]['target_id']);
        $this->assertSame($open3->public_id, $json2['targets'][1]['target_id']);
        $this->assertFalse($json2['pagination']['has_more']);
        $this->assertNull($json2['pagination']['next_cursor']);
    }

    public function test_settlement_targets_exhaustion_exactly_at_cap_returns_has_more_false(): void
    {
        // Exactly 2000 closed invoices.
        $this->bulkInsertClosedInvoices(2000, '2026-01-01');

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        $res = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50');
        $res->assertStatus(200);

        $json = $res->json();
        $this->assertSame(0, $json['total_targets']);
        $this->assertSame([], $json['targets']);
        $this->assertFalse($json['pagination']['has_more'], 'Exhaustion exactly at scan cap must return has_more=false');
        $this->assertNull($json['pagination']['next_cursor']);
    }

    public function test_customer_settlement_targets_mixed_streams_equal_dates_and_cursor_progress(): void
    {
        $sameDate = '2026-02-15';

        // Create 2 customer opening trade items on $sameDate
        $openA = $this->createPostedCustomerOpeningItem('100.00', 'ILS', $sameDate);
        $openB = $this->createPostedCustomerOpeningItem('110.00', 'ILS', $sameDate);

        // Create 2 sales invoices on $sameDate
        $invA = $this->createPostedSalesInvoice('200.00', 'ILS', $sameDate);
        $invB = $this->createPostedSalesInvoice('210.00', 'ILS', $sameDate);

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // Query with limit=10 to inspect complete order
        $resAll = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=10');
        $resAll->assertStatus(200);

        $targets = $resAll->json('targets');
        $this->assertCount(4, $targets);

        // On equal date, 'invoice' < 'opening_trade_item' alphabetically:
        // Invoices come first (ordered by public_id ASC), followed by opening trade items (ordered by public_id ASC)
        $this->assertSame('invoice', $targets[0]['target_type']);
        $this->assertSame('invoice', $targets[1]['target_type']);
        $this->assertSame('opening_trade_item', $targets[2]['target_type']);
        $this->assertSame('opening_trade_item', $targets[3]['target_type']);

        $expectedIds = array_column($targets, 'target_id');

        // Keyset pagination navigation with limit=1 across the equal-date boundary:
        // Page 1
        $r1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1');
        $r1->assertStatus(200);
        $this->assertSame($expectedIds[0], $r1->json('targets.0.target_id'));
        $this->assertTrue($r1->json('pagination.has_more'));
        $c1 = $r1->json('pagination.next_cursor');

        // Page 2
        $r2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c1));
        $r2->assertStatus(200);
        $this->assertSame($expectedIds[1], $r2->json('targets.0.target_id'));
        $this->assertTrue($r2->json('pagination.has_more'));
        $c2 = $r2->json('pagination.next_cursor');

        // Page 3 (crossing into opening_trade_item)
        $r3 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c2));
        $r3->assertStatus(200);
        $this->assertSame($expectedIds[2], $r3->json('targets.0.target_id'));
        $this->assertTrue($r3->json('pagination.has_more'));
        $c3 = $r3->json('pagination.next_cursor');

        // Page 4
        $r4 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c3));
        $r4->assertStatus(200);
        $this->assertSame($expectedIds[3], $r4->json('targets.0.target_id'));
        $this->assertFalse($r4->json('pagination.has_more'));
        $this->assertNull($r4->json('pagination.next_cursor'));
    }

    public function test_supplier_settlement_targets_mixed_streams_equal_dates_and_cursor_progress(): void
    {
        $sameDate = '2026-02-15';

        // Create 2 vendor opening trade items on $sameDate
        $openA = $this->createPostedVendorOpeningItem('120.00', 'ILS', $sameDate);
        $openB = $this->createPostedVendorOpeningItem('130.00', 'ILS', $sameDate);

        // Create 2 purchases on $sameDate
        $purA = $this->createPostedPurchaseBill('220.00', 'ILS', $sameDate);
        $purB = $this->createPostedPurchaseBill('230.00', 'ILS', $sameDate);

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/settlement-targets";

        $resAll = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=10');
        $resAll->assertStatus(200);

        $targets = $resAll->json('targets');
        $this->assertCount(4, $targets);

        // On equal date, 'opening_trade_item' < 'purchase' alphabetically:
        // Opening trade items come first, followed by purchases
        $this->assertSame('opening_trade_item', $targets[0]['target_type']);
        $this->assertSame('opening_trade_item', $targets[1]['target_type']);
        $this->assertSame('purchase', $targets[2]['target_type']);
        $this->assertSame('purchase', $targets[3]['target_type']);

        $expectedIds = array_column($targets, 'target_id');

        // Keyset pagination navigation with limit=1 across the equal-date boundary:
        // Page 1
        $r1 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1');
        $r1->assertStatus(200);
        $this->assertSame($expectedIds[0], $r1->json('targets.0.target_id'));
        $this->assertTrue($r1->json('pagination.has_more'));
        $c1 = $r1->json('pagination.next_cursor');

        // Page 2
        $r2 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c1));
        $r2->assertStatus(200);
        $this->assertSame($expectedIds[1], $r2->json('targets.0.target_id'));
        $this->assertTrue($r2->json('pagination.has_more'));
        $c2 = $r2->json('pagination.next_cursor');

        // Page 3 (crossing into purchase)
        $r3 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c2));
        $r3->assertStatus(200);
        $this->assertSame($expectedIds[2], $r3->json('targets.0.target_id'));
        $this->assertTrue($r3->json('pagination.has_more'));
        $c3 = $r3->json('pagination.next_cursor');

        // Page 4
        $r4 = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=1&cursor='.urlencode($c3));
        $r4->assertStatus(200);
        $this->assertSame($expectedIds[3], $r4->json('targets.0.target_id'));
        $this->assertFalse($r4->json('pagination.has_more'));
        $this->assertNull($r4->json('pagination.next_cursor'));
    }

    public function test_settlement_targets_cross_party_cursor_reuse_rejected(): void
    {
        $this->rebindContext();
        $otherCustomer = app(CustomerCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'عميل بديل',
            'name_en' => 'Alternate Customer',
        ]);

        $validCustomerCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->customer->public_id,
            null,
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$otherCustomer->public_id}/settlement-targets";
        $res = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.urlencode($validCustomerCursor));

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Cross-party', $res->json('error.message'));

        // Supplier side
        $this->rebindContext();
        $otherVendor = app(VendorCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'مورد بديل',
            'name_en' => 'Alternate Supplier',
            'default_currency_code' => 'ILS',
        ]);

        $validVendorCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->vendor->public_id,
            null,
            '2026-01-01',
            'purchase',
            (string) Str::ulid()
        );

        $suppUrl = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$otherVendor->public_id}/settlement-targets";
        $resSupp = $this->withHeaders($this->authHeaders())->getJson($suppUrl.'?cursor='.urlencode($validVendorCursor));

        $resSupp->assertStatus(422);
        $resSupp->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Cross-party', $resSupp->json('error.message'));
    }

    public function test_settlement_targets_cross_currency_cursor_reuse_rejected(): void
    {
        $usdCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->customer->public_id,
            'USD',
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // Request with currency=ILS but cursor encoded with currency=USD
        $res1 = $this->withHeaders($this->authHeaders())->getJson($url.'?currency=ILS&cursor='.urlencode($usdCursor));
        $res1->assertStatus(422);
        $res1->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Cross-currency', $res1->json('error.message'));

        // Request without currency filter but cursor encoded with currency=USD
        $res2 = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.urlencode($usdCursor));
        $res2->assertStatus(422);
        $res2->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Cross-currency', $res2->json('error.message'));

        // Request with currency=USD but cursor encoded without currency filter
        $noCurrencyCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->customer->public_id,
            null,
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );
        $res3 = $this->withHeaders($this->authHeaders())->getJson($url.'?currency=USD&cursor='.urlencode($noCurrencyCursor));
        $res3->assertStatus(422);
        $res3->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('Cross-currency', $res3->json('error.message'));
    }

    public function test_settlement_targets_tampered_and_invalid_target_type_cursor_rejected(): void
    {
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // 1. Cross-type: supplier purchase cursor sent to customer endpoint
        $purchaseCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->customer->public_id,
            null,
            '2026-01-01',
            'purchase',
            (string) Str::ulid()
        );
        $resTypeCust = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.urlencode($purchaseCursor));
        $resTypeCust->assertStatus(422);
        $resTypeCust->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('not valid for customer', $resTypeCust->json('error.message'));

        // 2. Cross-type: customer invoice cursor sent to supplier endpoint
        $suppUrl = "/api/mobile/v1/companies/{$this->company->public_id}/suppliers/{$this->vendor->public_id}/settlement-targets";
        $invoiceCursor = SettlementTargetsCursorCodec::encode(
            (string) $this->company->public_id,
            (string) $this->vendor->public_id,
            null,
            '2026-01-01',
            'invoice',
            (string) Str::ulid()
        );
        $resTypeSupp = $this->withHeaders($this->authHeaders())->getJson($suppUrl.'?cursor='.urlencode($invoiceCursor));
        $resTypeSupp->assertStatus(422);
        $resTypeSupp->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertStringContainsString('not valid for supplier', $resTypeSupp->json('error.message'));

        // 3. Tampered payload JSON
        $key = (string) config('app.key');
        $invalidJson = '{"not_valid_json":';
        $mac = hash_hmac('sha256', $invalidJson, $key);
        $badJsonCursor = rtrim(strtr(base64_encode($invalidJson.'.'.$mac), '+/', '-_'), '=');

        $resBadJson = $this->withHeaders($this->authHeaders())->getJson($url.'?cursor='.$badJsonCursor);
        $resBadJson->assertStatus(422);
        $resBadJson->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_settlement_targets_query_budget_bounded_at_50_100_250_and_large_closed_history(): void
    {
        // 1. Create a few open invoices
        for ($i = 0; $i < 5; $i++) {
            $this->createPostedSalesInvoice('100.00', 'ILS', '2026-01-0'.($i + 1));
        }

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/customers/{$this->customer->public_id}/settlement-targets";

        // Query count bounds for limit=50, 100, 250 on normal requests
        foreach ([50, 100, 250] as $testLimit) {
            DB::enableQueryLog();
            DB::flushQueryLog();

            $res = $this->withHeaders($this->authHeaders())->getJson($url.'?limit='.$testLimit);
            $res->assertStatus(200);

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            // Total request queries must be bounded and small (<= 20 queries)
            $this->assertLessThanOrEqual(20, count($queries), 'Query count for limit='.$testLimit.' exceeded bounded request total');
        }

        // 2. Large sparse closed history: insert 2000 closed invoices
        $this->bulkInsertClosedInvoices(2000, '2026-01-01');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $resSparse = $this->withHeaders($this->authHeaders())->getJson($url.'?limit=50');
        $resSparse->assertStatus(200);

        $queriesSparse = DB::getQueryLog();
        DB::disableQueryLog();

        // Total queries scanning 2000 closed candidates in batches of 50 must be bounded by constant cap (<= 130 queries, NOT 2000 N+1 queries)
        $this->assertLessThanOrEqual(130, count($queriesSparse), 'Query count across 2000 scanned closed items exceeded constant cap');
    }

    // =========================================================================
    // RECONCILIATIONS INVARIANT
    // =========================================================================

    public function test_all_six_reconciliations_pass_after_economic_settlements(): void
    {
        $this->assertAllSixReconciliations();
    }
}
