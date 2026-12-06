<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile\V2;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Actions\Sales\ExecuteImmediateOnlineCashSaleAction;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Http\Middleware\MobileV2ApiBoundary;
use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MobileEventReceipt;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Mobile\CatalogSnapshot;
use App\Support\Mobile\Contract\CanonicalJsonSerializer;
use App\Support\Mobile\Contract\Revision3\OnlineSaleIntentProfile;
use App\Support\Mobile\Receipt\CompositeFinancialExecutionScope;
use App\Support\Mobile\Receipt\Exceptions\OnlineSaleBusinessRejectionException;
use App\Support\Mobile\Receipt\Exceptions\SecurityException;
use App\Support\Mobile\Receipt\FinancialExecutionAdapterInterface;
use App\Support\Mobile\Receipt\MobileEventReceiptManager;
use App\Support\Mobile\Receipt\NativeFinancialExecutionCapability;
use App\Support\Mobile\Receipt\NativeOnlineCashFinancialExecutionAdapter;
use App\Support\Mobile\WireResponse;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\Support\StrictBarrier;
use Tests\TestCase;

final class OnlineCashSaleTerminalRejectionTest extends TestCase
{
    use EnforcesDisposableDatabaseOwnership;

    private User $owner;

    private User $staff;

    private Company $company;

    private MobileDevice $device;

    private MobileAccessToken $token;

    private string $rawToken;

    private Customer $customer;

    private Warehouse $warehouse;

    private Unit $baseUnit;

    private Product $product;

    private TaxRate $taxRate;

    private MoneyAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enterIsolatedDisposableSchema();

        config([
            'mobile.enabled' => true,
            'mobile.merchant_api_enabled' => true,
            'mobile.v2_enabled' => true,
            'mobile.v2_cash_slice_enabled' => true,
            'mobile.v2_offline_sales_enabled' => false,
        ]);

        if (! Route::has('mobile.v2.sales.online-cash')) {
            Route::prefix('api/mobile/v2')
                ->middleware(MobileV2ApiBoundary::class)
                ->group(base_path('routes/mobile-v2.php'));
        }

        $this->setupFixture();
    }

    protected function tearDown(): void
    {
        try {
            $this->exitAndVerifyIsolatedDisposableSchema(static function (): void {
                ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = null;
                MobileEventReceipt::flushEventListeners();
            });
        } finally {
            parent::tearDown();
        }
    }

    private function setupFixture(): void
    {
        app(CompanyContext::class)->clear();

        $this->owner = User::factory()->create([
            'email' => 'owner_'.Str::random(8).'@example.com',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $this->staff = User::factory()->create([
            'email' => 'staff_'.Str::random(8).'@example.com',
            'password' => Hash::make('StaffPass123!'),
        ]);

        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة الرفض النهائي',
            'name_en' => 'Terminal Rejection Co',
            'base_currency_code' => 'ILS',
        ]);

        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        app(CompanyRoleService::class)->ensurePermissionsExist();
        app(CompanyRoleService::class)->seedCompanyRoles($this->company);
        setPermissionsTeamId($this->company->id);

        $this->owner->assignRole('Owner');

        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->staff->id,
            'status' => 'active',
            'is_owner' => false,
        ]);

        $this->staff->assignRole('Sales');
        $this->staff->givePermissionTo([
            'sales.invoice.create',
            'sales.invoice.post',
            'sales.invoice.view',
            'money.receipt.create',
            'money.receipt.allocate',
            'money.receipt.view',
        ]);

        $deviceId = (string) Str::uuid();
        $this->device = MobileDevice::create([
            'device_id' => $deviceId,
            'user_id' => $this->staff->id,
            'device_name' => 'POS Terminal 1',
            'platform' => 'android',
            'app_version' => '2.0.0',
            'os_version' => '14.0',
            'status' => 'active',
        ]);

        $this->rawToken = 'st_m_test_'.bin2hex(random_bytes(32));
        $this->token = MobileAccessToken::create([
            'token_hash' => hash('sha256', $this->rawToken),
            'device_id' => $deviceId,
            'user_id' => $this->staff->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $this->staff->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل نقدي',
            'name_en' => 'Cash Customer',
            'default_currency_code' => 'ILS',
            'preferred_locale' => 'ar',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->where('is_default', true)->firstOrFail();
        $this->baseUnit = Unit::where('company_id', $this->company->id)->where('code', 'piece')->firstOrFail();

        $this->product = Product::create([
            'company_id' => $this->company->id,
            'base_unit_id' => $this->baseUnit->id,
            'name_ar' => 'صنف اختبار',
            'name_en' => 'Test Product',
            'sku' => 'REJ-PROD-'.Str::random(4),
            'product_type' => 'stock',
            'track_stock' => true,
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->product->id,
            'unit_id' => $this->baseUnit->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'is_default_sale' => true,
            'is_default_purchase' => true,
            'active' => true,
            'default_sale_price_base' => '50.000000',
        ]);

        $this->taxRate = TaxRate::create([
            'company_id' => $this->company->id,
            'code' => 'VAT16',
            'name_ar' => 'ضريبة 16%',
            'name_en' => 'VAT 16%',
            'rate' => '16.000000',
            'calculation' => 'exclusive',
            'active' => true,
        ]);

        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->warehouse,
            quantity: Quantity::of('10.000000'),
            unitCostBase: '20.000000',
            user: $this->owner,
            idempotencyKey: 'opening-'.Str::ulid(),
        );

        $this->cashAccount = MoneyAccount::where('company_id', $this->company->id)
            ->where('account_type', MoneyAccount::TYPE_CASH)
            ->where('currency_code', $this->company->base_currency_code)
            ->firstOrFail();

        auth()->forgetUser();
        app(CompanyContext::class)->clearSessionless();
    }

    /**
     * @return array<string, mixed>
     */
    private function salePayload(
        string $eventId,
        string $quantity = '1.000000',
        string $amount = '58.000000',
        string $settlementMode = 'full',
        ?string $deviceId = null
    ): array {
        $payment = [
            'settlement_mode' => $settlementMode,
            'amount' => $amount,
        ];
        if ($settlementMode === 'unpaid') {
            $payment['payment_method'] = null;
            $payment['cash_account_id'] = null;
        } else {
            $payment['payment_method'] = 'cash';
            $payment['cash_account_id'] = $this->cashAccount->public_id;
        }

        return [
            'client_event_id' => $eventId,
            'device_id' => $deviceId ?? $this->device->device_id,
            'customer_id' => $this->customer->public_id,
            'warehouse_id' => $this->warehouse->public_id,
            'currency' => 'ILS',
            'lines' => [
                [
                    'product_id' => $this->product->public_id,
                    'product_unit_id' => $this->baseUnit->public_id,
                    'conversion_to_base' => '1.000000',
                    'quantity' => $quantity,
                    'unit_price' => '50.000000',
                    'tax_rate_id' => $this->taxRate->public_id,
                    'tax_rate' => '16.000000',
                    'tax_inclusive' => false,
                ],
            ],
            'payment' => $payment,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalBytes(array $payload, ?User $actor = null): string
    {
        $actor ??= $this->staff;
        $profile = OnlineSaleIntentProfile::construct([
            'actor_id' => (string) $actor->public_id,
            'company_id' => (string) $this->company->public_id,
            'currency_minor_units' => 2,
        ], $payload);

        return OnlineSaleIntentProfile::serialize($profile);
    }

    private function assertSixReconciliations(): void
    {
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        $inventory = app(InventoryReconciliationService::class)->auditCompany($this->company);
        $this->assertTrue($inventory->isHealthy, implode("\n", $inventory->discrepancies));
        $this->assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
        auth()->forgetUser();
        app(CompanyContext::class)->clearSessionless();
    }

    public function test_terminal_rejection_persistence_replay_restock_tamper_scope_and_immutability(): void
    {
        $eventId = (string) Str::uuid();
        $payload = $this->salePayload($eventId, quantity: '15.000000', amount: '870.000000');
        $expectedCanonicalBytes = $this->canonicalBytes($payload);
        $expectedDigestHex = hash('sha256', $expectedCanonicalBytes);

        $url = "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash";
        $statusUrl = "/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$eventId}/status";

        // 1. Initial submission exceeds stock (15 > 10) -> generic 409 CONFLICT (no undocumented conflict_evidence)
        $first = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $payload);
        $first->assertStatus(409)
            ->assertExactJson([
                'error' => [
                    'code' => 'CONFLICT',
                    'message' => 'Resource state conflict.',
                ],
            ]);
        $this->assertArrayNotHasKey('conflict_evidence', (array) $first->json('error'));
        $this->assertTrue(WireResponse::accepts(json_decode((string) $first->getContent()), 'error-response'));

        // Verify persisted immutable rejected receipt
        /** @var MobileEventReceipt $receipt */
        $receipt = MobileEventReceipt::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('client_event_id', $eventId)
            ->firstOrFail();

        $this->assertSame('rejected', $receipt->status);
        $this->assertSame('v2_online_sale_intent', $receipt->representation);
        $this->assertSame($expectedDigestHex, $receipt->payload_digest);
        $this->assertSame($expectedCanonicalBytes, $receipt->original_canonical_bytes);
        $this->assertNull($receipt->sales_invoice_id);
        $this->assertNull($receipt->sales_invoice_public_id);
        $this->assertNull($receipt->customer_payment_id);
        $this->assertNull($receipt->customer_payment_public_id);
        $this->assertNull($receipt->command_receipt_id);
        $this->assertIsArray($receipt->terminal_canonical_result);
        $this->assertSame('rejected', $receipt->terminal_canonical_result['status']);
        $this->assertSame('rejected', $receipt->terminal_canonical_result['resolution_status']);
        $this->assertSame('INSUFFICIENT_STOCK', $receipt->terminal_canonical_result['conflict_code']);
        $this->assertStringNotContainsString('15', (string) $receipt->terminal_canonical_result['conflict_reason']);
        $this->assertStringNotContainsString('10', (string) $receipt->terminal_canonical_result['conflict_reason']);
        $this->assertStringNotContainsString((string) $this->product->id, (string) $receipt->terminal_canonical_result['conflict_reason']);

        // Zero economic side effects
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseMissing('stock_movements', ['source_type' => 'sales_invoice']);

        // 2. GET /status verifies parked_conflict + resolution_status=rejected + official_invoice=null + original digest
        $status = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->withHeader('Accept', 'application/json')
            ->get($statusUrl);
        $status->assertOk()
            ->assertJson([
                'client_event_id' => $eventId,
                'company_id' => (string) $this->company->public_id,
                'status' => 'parked_conflict',
                'payload_digest' => 'sha256:'.$expectedDigestHex,
                'official_invoice' => null,
                'conflict' => [
                    'conflict_code' => 'INSUFFICIENT_STOCK',
                    'conflict_reason' => 'Insufficient stock available to fulfill one or more items.',
                    'resolution_status' => 'rejected',
                ],
            ]);
        $this->assertTrue(WireResponse::accepts(json_decode((string) $status->getContent()), 'sale-event-status-response'));

        // 3. Restock warehouse to plenty of inventory -> replay of exact E1 STILL rejects and NEVER posts!
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $this->product,
            warehouse: $this->warehouse,
            quantity: Quantity::of('100.000000'),
            unitCostBase: '20.000000',
            user: $this->owner,
            idempotencyKey: 'restock-'.Str::ulid(),
        );
        auth()->forgetUser();
        app(CompanyContext::class)->clearSessionless();

        $replay = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $payload);
        $replay->assertStatus(409)
            ->assertExactJson([
                'error' => [
                    'code' => 'CONFLICT',
                    'message' => 'Resource state conflict.',
                ],
            ]);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('mobile_event_receipts', 1);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'quantity_base' => '110.000000']);

        // 4. Altered payload on rejected E1 -> 409 conflict without mutating stored bytes or digest
        $tamperedPayload = $this->salePayload($eventId, quantity: '1.000000', amount: '58.000000');
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson($url, $tamperedPayload)
            ->assertStatus(409)
            ->assertExactJson([
                'error' => [
                    'code' => 'CONFLICT',
                    'message' => 'Resource state conflict.',
                ],
            ]);

        $freshReceipt = $receipt->fresh();
        $this->assertNotNull($freshReceipt);
        $this->assertSame($expectedDigestHex, $freshReceipt->payload_digest);
        $this->assertSame($expectedCanonicalBytes, $freshReceipt->original_canonical_bytes);

        $statusAfterTamper = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->withHeader('Accept', 'application/json')
            ->get($statusUrl);
        $statusAfterTamper->assertOk()
            ->assertJsonPath('payload_digest', 'sha256:'.$expectedDigestHex)
            ->assertJsonPath('conflict.resolution_status', 'rejected');

        // 5. Foreign status is unknown without proof; foreign submission remains forbidden
        $otherDeviceId = (string) Str::uuid();
        MobileDevice::create([
            'device_id' => $otherDeviceId,
            'user_id' => $this->staff->id,
            'device_name' => 'Second Device',
            'platform' => 'android',
            'app_version' => '2.0.0',
            'os_version' => '14.0',
            'status' => 'active',
        ]);
        $otherDeviceRawToken = 'st_m_other_dev_'.bin2hex(random_bytes(24));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $otherDeviceRawToken),
            'device_id' => $otherDeviceId,
            'user_id' => $this->staff->id,
            'company_id' => $this->company->id,
            'password_epoch' => $this->token->password_epoch,
            'expires_at' => now()->addDays(7),
        ]);

        $foreignDevicePayload = $this->salePayload($eventId, quantity: '15.000000', amount: '870.000000', deviceId: $otherDeviceId);
        $this->withHeader('Authorization', 'Bearer '.$otherDeviceRawToken)
            ->postJson($url, $foreignDevicePayload)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonMissingPath('error.conflict_evidence');

        $this->withHeader('Authorization', 'Bearer '.$otherDeviceRawToken)
            ->withHeader('Accept', 'application/json')
            ->get($statusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'unknown')
            ->assertJsonPath('payload_digest', null)
            ->assertJsonPath('official_invoice', null)
            ->assertJsonPath('conflict', null);

        $otherUser = User::factory()->create(['password' => Hash::make('OtherPass123!')]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $otherUser->id,
            'status' => 'active',
            'is_owner' => false,
        ]);
        setPermissionsTeamId($this->company->id);
        $otherUser->assignRole('Sales');
        $otherUser->givePermissionTo(['sales.invoice.create', 'sales.invoice.post', 'sales.invoice.view', 'money.receipt.create', 'money.receipt.allocate', 'money.receipt.view']);
        $otherUserDeviceId = (string) Str::uuid();
        MobileDevice::create([
            'device_id' => $otherUserDeviceId,
            'user_id' => $otherUser->id,
            'device_name' => 'Other Staff Device',
            'platform' => 'android',
            'app_version' => '2.0.0',
            'os_version' => '14.0',
            'status' => 'active',
        ]);
        $otherUserToken = 'st_m_other_user_'.bin2hex(random_bytes(24));
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $otherUserToken),
            'device_id' => $otherUserDeviceId,
            'user_id' => $otherUser->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $otherUser->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$otherUserToken)
            ->withHeader('Accept', 'application/json')
            ->get($statusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'unknown')
            ->assertJsonPath('payload_digest', null)
            ->assertJsonPath('official_invoice', null)
            ->assertJsonPath('conflict', null);

        // 6. Eloquent immutability holds for rejected receipts
        try {
            $freshReceipt->update(['status' => 'completed']);
            $this->fail('Expected RuntimeException updating rejected receipt.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        try {
            $freshReceipt->delete();
            $this->fail('Expected RuntimeException deleting rejected receipt.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // 7. Revoked view permission blocks replay; S4 still recovers original own rejection
        $effectTables = ['stock_movements', 'posting_batches', 'posting_lines', 'document_sequences'];
        $effectsBeforeRevocation = [];
        foreach ($effectTables as $table) {
            $effectsBeforeRevocation[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }
        setPermissionsTeamId($this->company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);
        $this->staff->removeRole('Sales');
        $this->staff->revokePermissionTo('sales.invoice.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson($url, $payload)
            ->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->withHeader('Accept', 'application/json')
            ->get($statusUrl)
            ->assertOk()
            ->assertJsonPath('client_event_id', $eventId)
            ->assertJsonPath('company_id', (string) $this->company->public_id)
            ->assertJsonPath('payload_digest', 'sha256:'.$expectedDigestHex)
            ->assertJsonPath('status', 'parked_conflict')
            ->assertJsonPath('official_invoice', null)
            ->assertJsonPath('conflict', $status->json('conflict'));

        foreach ($effectTables as $table) {
            $this->assertEquals($effectsBeforeRevocation[$table], DB::table($table)->orderBy('id')->get()->toArray(), $table);
        }
        $this->assertSame($expectedCanonicalBytes, $receipt->fresh()->original_canonical_bytes);
        foreach (['sales_invoice_id', 'sales_invoice_public_id', 'customer_payment_id', 'customer_payment_public_id', 'command_receipt_id'] as $key) {
            $this->assertNull($receipt->fresh()->getAttribute($key));
        }
        $this->assertDatabaseCount('mobile_event_receipts', 1);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('sales_invoice_lines', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseMissing('stock_movements', ['source_type' => 'sales_invoice']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'quantity_base' => '110.000000']);
        $this->assertSixReconciliations();
    }

    public function test_repeated_line_cumulative_stock_inactive_unit_fractional_qty_and_expired_lot_rejection(): void
    {
        $url = "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash";

        // Add box unit (conversion_to_base = 6.000000) to product with 10 base units in stock
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $boxUnit = Unit::create([
            'company_id' => $this->company->id,
            'code' => 'box_test',
            'name_ar' => 'صندوق',
            'name_en' => 'Box',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);
        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->product->id,
            'unit_id' => $boxUnit->id,
            'conversion_to_base' => '6.000000',
            'is_base' => false,
            'is_default_sale' => false,
            'is_default_purchase' => false,
            'active' => true,
            'default_sale_price_base' => '300.000000',
        ]);
        auth()->forgetUser();
        app(CompanyContext::class)->clearSessionless();

        // 1. S1: Repeated lines (1 box = 6 + 5 piece = 5 -> cumulative 11 > 10)
        $seqBefore = DB::table('document_sequences')->where('company_id', $this->company->id)->get()->toArray();
        $e1 = (string) Str::uuid();
        $p1 = $this->salePayload($e1, quantity: '5.000000', amount: '638.000000');
        $p1['lines'] = [
            [
                'product_id' => $this->product->public_id,
                'product_unit_id' => $boxUnit->public_id,
                'conversion_to_base' => '6.000000',
                'quantity' => '1.000000',
                'unit_price' => '300.000000',
                'tax_rate_id' => $this->taxRate->public_id,
                'tax_rate' => '16.000000',
                'tax_inclusive' => false,
            ],
            [
                'product_id' => $this->product->public_id,
                'product_unit_id' => $this->baseUnit->public_id,
                'conversion_to_base' => '1.000000',
                'quantity' => '5.000000',
                'unit_price' => '50.000000',
                'tax_rate_id' => $this->taxRate->public_id,
                'tax_rate' => '16.000000',
                'tax_inclusive' => false,
            ],
        ];
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $p1)->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$e1}/status")
            ->assertOk()
            ->assertJsonPath('status', 'parked_conflict')
            ->assertJsonPath('conflict.conflict_code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('conflict.resolution_status', 'rejected')
            ->assertJsonPath('official_invoice', null);
        $this->assertEquals($seqBefore, DB::table('document_sequences')->where('company_id', $this->company->id)->get()->toArray());
        $this->assertDatabaseCount('sales_invoices', 0);

        // 2. S2: Deactivated Unit (units.active = false while product_units.active = true) -> typed rejection, NOT 500
        $boxUnit->update(['active' => false]);
        $e2 = (string) Str::uuid();
        $p2 = $this->salePayload($e2, quantity: '1.000000', amount: '348.000000');
        $p2['lines'][0]['product_unit_id'] = $boxUnit->public_id;
        $p2['lines'][0]['conversion_to_base'] = '6.000000';
        $p2['lines'][0]['unit_price'] = '300.000000';
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $p2)->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$e2}/status")
            ->assertOk()
            ->assertJsonPath('status', 'parked_conflict')
            ->assertJsonPath('conflict.conflict_code', 'INACTIVE_ENTITY')
            ->assertJsonPath('conflict.resolution_status', 'rejected');
        $this->assertDatabaseCount('sales_invoices', 0);
        // Restore unit active flag so InventoryReconciliationService::auditCompany() validates healthy catalog state.
        $boxUnit->update(['active' => true]);

        // 3. Fractional quantity on non-fractional unit -> QUANTITY_INVALID
        $e3 = (string) Str::uuid();
        $p3 = $this->salePayload($e3, quantity: '1.500000', amount: '87.000000');
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $p3)->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$e3}/status")
            ->assertOk()
            ->assertJsonPath('status', 'parked_conflict')
            ->assertJsonPath('conflict.conflict_code', 'QUANTITY_INVALID')
            ->assertJsonPath('conflict.resolution_status', 'rejected');
        $this->assertDatabaseCount('sales_invoices', 0);

        // 4. Expired FEFO lot downstream InsufficientStockException (precheck passes 10 >= 2, PostSalesInvoiceAction FEFO fails after draft + sequence)
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $expiryProduct = Product::create([
            'company_id' => $this->company->id,
            'base_unit_id' => $this->baseUnit->id,
            'name_ar' => 'منتج منتهي الصلاحية',
            'name_en' => 'Expiry Product',
            'sku' => 'EXP-'.Str::ulid(),
            'product_type' => 'stock',
            'track_stock' => true,
            'track_expiry' => true,
            'active' => true,
            'created_by' => $this->owner->id,
        ]);
        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $expiryProduct->id,
            'unit_id' => $this->baseUnit->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'is_default_sale' => true,
            'is_default_purchase' => true,
            'active' => true,
            'default_sale_price_base' => '50.000000',
        ]);
        $today = now($this->company->timezone ?: config('app.timezone'))->startOfDay();
        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $expiryProduct,
            warehouse: $this->warehouse,
            quantity: Quantity::of('9.000000'),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'open-exp-'.Str::ulid(),
            lotNumber: 'LOT-EXPIRED',
            expiryDate: $today->copy()->subDay()->toDateString(),
            movementDate: $today->copy()->subDays(5)->toDateString(),
        );
        app(PostOpeningStockAction::class)->execute(
            company: $this->company,
            product: $expiryProduct,
            warehouse: $this->warehouse,
            quantity: Quantity::of('1.000000'),
            unitCostBase: '10.000000',
            user: $this->owner,
            idempotencyKey: 'open-valid-'.Str::ulid(),
            lotNumber: 'LOT-VALID',
            expiryDate: $today->copy()->addDays(5)->toDateString(),
            movementDate: $today->copy()->subDays(5)->toDateString(),
        );
        auth()->forgetUser();
        app(CompanyContext::class)->clearSessionless();

        $e4 = (string) Str::uuid();
        $p4 = $this->salePayload($e4, quantity: '2.000000', amount: '116.000000');
        $p4['lines'][0]['product_id'] = $expiryProduct->public_id;

        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson($url, $p4)
            ->assertStatus(409)
            ->assertExactJson([
                'error' => [
                    'code' => 'CONFLICT',
                    'message' => 'Resource state conflict.',
                ],
            ]);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$e4}/status")
            ->assertOk()
            ->assertJsonPath('status', 'parked_conflict')
            ->assertJsonPath('conflict.conflict_code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('conflict.resolution_status', 'rejected')
            ->assertJsonPath('official_invoice', null);

        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('sales_invoice_lines', 0);
        $this->assertDatabaseCount('sales_invoice_lot_allocations', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseMissing('stock_movements', ['source_type' => 'sales_invoice']);
        $this->assertDatabaseMissing('posting_batches', ['source_type' => 'sales_invoice']);
        $this->assertEquals($seqBefore, DB::table('document_sequences')->where('company_id', $this->company->id)->get()->toArray());
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $expiryProduct->id, 'quantity_base' => '10.000000']);
        $this->assertSixReconciliations();
    }

    public function test_raw_savepoint_rollback_after_all_legs_preserves_transaction_level_1_and_cleans_scopes(): void
    {
        $seqBefore = DB::table('document_sequences')->where('company_id', $this->company->id)->get()->toArray();
        $batchesBefore = DB::table('posting_batches')->where('company_id', $this->company->id)->count();
        $linesBefore = DB::table('posting_lines')->where('company_id', $this->company->id)->count();
        $movementsBefore = StockMovement::withoutGlobalScopes()->where('company_id', $this->company->id)->count();

        $queries = [];
        $observedTxLevelDuringReceiptInsert = null;
        $observedNativeActiveDuringReceiptInsert = null;
        $observedCompositeActiveDuringReceiptInsert = null;
        $companyId = (int) $this->company->id;
        $staffId = (int) $this->staff->id;

        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        MobileEventReceipt::creating(static function () use (
            &$observedTxLevelDuringReceiptInsert,
            &$observedNativeActiveDuringReceiptInsert,
            &$observedCompositeActiveDuringReceiptInsert,
            $companyId,
            $staffId
        ): void {
            $observedTxLevelDuringReceiptInsert = DB::transactionLevel();
            $observedNativeActiveDuringReceiptInsert = MobileEventReceiptManager::isNativeExecutionContextActive();
            $observedCompositeActiveDuringReceiptInsert = CompositeFinancialExecutionScope::isActive($companyId, $staffId);
        });

        $wrapperAdapter = new class implements FinancialExecutionAdapterInterface
        {
            private NativeOnlineCashFinancialExecutionAdapter $inner;

            public function __construct()
            {
                $this->inner = app(NativeOnlineCashFinancialExecutionAdapter::class);
            }

            public function authorize(Company $company, User $actor, MobileDevice $device, string $operation, ?array $payload = null): void
            {
                $this->inner->authorize($company, $actor, $device, $operation, $payload);
            }

            public function execute(
                Company $company,
                User $actor,
                MobileDevice $device,
                array $payload,
                string $idempotencySuffix,
                ?NativeFinancialExecutionCapability $capability = null
            ): array {
                // Execute ALL 3 legs (draft, sequence, invoice post, stock, GL, payment, allocation)
                $this->inner->execute($company, $actor, $device, $payload, $idempotencySuffix, $capability);

                // Then fail with a typed business refusal inside the savepoint
                throw OnlineSaleBusinessRejectionException::insufficientStock();
            }
        };

        $this->app->instance(FinancialExecutionAdapterInterface::class, $wrapperAdapter);

        $eventId = (string) Str::uuid();
        $payload = $this->salePayload($eventId);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash", $payload);

        $response->assertStatus(409);
        $this->assertSame(1, $observedTxLevelDuringReceiptInsert);
        $this->assertFalse($observedNativeActiveDuringReceiptInsert);
        $this->assertFalse($observedCompositeActiveDuringReceiptInsert);
        $this->assertSame(0, DB::transactionLevel());

        $this->assertContains('SAVEPOINT mobile_v2_exec', $queries);
        $this->assertContains('ROLLBACK TO SAVEPOINT mobile_v2_exec', $queries);
        $this->assertContains('RELEASE SAVEPOINT mobile_v2_exec', $queries);

        // Zero leaked writes from draft, sequence, inventory, GL, or payment legs
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('sales_invoice_lines', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertSame($movementsBefore, StockMovement::withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertSame($batchesBefore, DB::table('posting_batches')->where('company_id', $this->company->id)->count());
        $this->assertSame($linesBefore, DB::table('posting_lines')->where('company_id', $this->company->id)->count());
        $this->assertEquals($seqBefore, DB::table('document_sequences')->where('company_id', $this->company->id)->get()->toArray());
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'quantity_base' => '10.000000']);

        $this->assertDatabaseHas('mobile_event_receipts', [
            'company_id' => $this->company->id,
            'client_event_id' => $eventId,
            'status' => 'rejected',
            'sales_invoice_id' => null,
            'customer_payment_id' => null,
        ]);
        $this->assertSixReconciliations();
    }

    #[TestWith(['after_draft'])]
    #[TestWith(['after_posting'])]
    #[TestWith(['after_payment'])]
    #[TestWith(['after_composite_completion'])]
    public function test_injected_stage_faults_roll_back_outer_transaction_without_terminal_row(string $stage): void
    {
        ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = $stage;

        $eventId = (string) Str::uuid();
        $payload = $this->salePayload($eventId);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash", $payload);
        ExecuteImmediateOnlineCashSaleAction::$simulatedFaultStage = null;

        $response->assertStatus(500);
        $this->assertDatabaseCount('mobile_event_receipts', 0);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);

        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$eventId}/status")
            ->assertOk()
            ->assertJsonPath('status', 'unknown')
            ->assertJsonPath('payload_digest', null);
    }

    public function test_non_allowlisted_exceptions_never_persist_terminal_receipt(): void
    {
        $url = "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash";

        foreach ([
            'security' => [new SecurityException('Forbidden capability state'), 500],
            'auth' => [new AuthorizationException('Forbidden action'), 403],
            'invalid_arg' => [new InvalidArgumentException('Non-allowlisted invalid argument'), 422],
            'inv_cross_company' => [InvalidInventoryMovementException::crossCompanyEntity('product', 99), 422],
            'model_not_found' => [(new ModelNotFoundException)->setModel(Company::class), 404],
        ] as [$exception, $expectedStatus]) {
            $adapter = new class($exception) implements FinancialExecutionAdapterInterface
            {
                public function __construct(private \Throwable $ex) {}

                public function authorize(Company $company, User $actor, MobileDevice $device, string $operation, ?array $payload = null): void {}

                public function execute(Company $company, User $actor, MobileDevice $device, array $payload, string $idempotencySuffix, ?NativeFinancialExecutionCapability $capability = null): array
                {
                    throw $this->ex;
                }
            };

            $this->app->instance(FinancialExecutionAdapterInterface::class, $adapter);

            $eventId = (string) Str::uuid();
            $payload = $this->salePayload($eventId);
            $this->withHeader('Authorization', 'Bearer '.$this->rawToken)->postJson($url, $payload)->assertStatus($expectedStatus);
            $this->assertDatabaseMissing('mobile_event_receipts', ['client_event_id' => $eventId]);
        }
    }

    public function test_savepoint_rollback_failure_aborts_outer_transaction_with_zero_terminal_row(): void
    {
        // Executor creates canonical draft+post writes, then sabotages the savepoint before throwing a business refusal
        $sabotagingAdapter = new class implements FinancialExecutionAdapterInterface
        {
            private NativeOnlineCashFinancialExecutionAdapter $inner;

            public function __construct()
            {
                $this->inner = app(NativeOnlineCashFinancialExecutionAdapter::class);
            }

            public function authorize(Company $company, User $actor, MobileDevice $device, string $operation, ?array $payload = null): void
            {
                $this->inner->authorize($company, $actor, $device, $operation, $payload);
            }

            public function execute(
                Company $company,
                User $actor,
                MobileDevice $device,
                array $payload,
                string $idempotencySuffix,
                ?NativeFinancialExecutionCapability $capability = null
            ): array {
                $this->inner->execute($company, $actor, $device, $payload, $idempotencySuffix, $capability);
                DB::connection()->unprepared('RELEASE SAVEPOINT mobile_v2_exec');

                throw OnlineSaleBusinessRejectionException::insufficientStock();
            }
        };

        $this->app->instance(FinancialExecutionAdapterInterface::class, $sabotagingAdapter);

        $eventId = (string) Str::uuid();
        $payload = $this->salePayload($eventId);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash", $payload);

        $response->assertStatus(500);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseCount('mobile_event_receipts', 0);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $this->product->id, 'quantity_base' => '10.000000']);
        $this->assertSixReconciliations();
    }

    public function test_offline_conflicts_retain_no_receipt_invariant(): void
    {
        config(['mobile.v2_offline_sales_enabled' => true]);
        Route::prefix('api/mobile/v2')
            ->middleware(MobileV2ApiBoundary::class)
            ->group(base_path('routes/mobile-v2.php'));

        CompanyMobileSetting::updateOrCreate(['company_id' => $this->company->id], [
            'walk_in_customer_id' => $this->customer->id,
            'default_warehouse_id' => $this->warehouse->id,
            'approved_cash_account_id' => $this->cashAccount->id,
            'default_tax_rate_id' => $this->taxRate->id,
            'offline_policy_enabled' => true,
            'offline_cash_only' => true,
            'max_offline_hours' => 1,
            'max_offline_sales_count' => 2,
            'max_offline_total_amount' => '2000.000000',
        ]);

        $lease = $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/offline-sale-lease", [
                'catalog_snapshot_version' => CatalogSnapshot::version($this->company),
            ])->assertOk()->json();

        $eventId = (string) Str::uuid();
        $event = [
            'client_event_id' => $eventId,
            'event_version' => 2,
            'company_id' => $this->company->public_id,
            'actor_id' => $this->staff->public_id,
            'device_id' => $this->device->device_id,
            'device_lease_id' => $lease['lease_id'],
            'captured_at' => $lease['issued_at'],
            'customer_id' => $this->customer->public_id,
            'currency' => 'ILS',
            'warehouse_id' => $this->warehouse->public_id,
            'cash_account_id' => $this->cashAccount->public_id,
            'catalog_snapshot_version' => $lease['catalog_snapshot_version'],
            'local_receipt_number' => 'OFF-1',
            'lines' => [[
                'product_id' => $this->product->public_id,
                'product_unit_id' => $this->baseUnit->public_id,
                'unit_id' => $this->baseUnit->public_id,
                'conversion_to_base' => '1.000000',
                'quantity' => '15.000000',
                'unit_price' => '50.000000',
                'tax_rate_id' => $this->taxRate->public_id,
                'tax_rate' => '16.000000',
                'tax_inclusive' => false,
                'tax_amount' => '120.000000',
                'line_total' => '870.000000',
            ]],
            'payment' => [
                'mode' => 'full',
                'payment_method' => 'cash',
                'cash_account_id' => $this->cashAccount->public_id,
                'amount_tendered' => '870.000000',
                'amount_settled' => '870.000000',
                'change_returned' => '0.000000',
            ],
        ];
        $wire = [
            'client_event_id' => $eventId,
            'device_id' => $this->device->device_id,
            'captured_at' => $lease['issued_at'],
            'event' => $event,
            'payload_digest' => CanonicalJsonSerializer::computeDigest($event),
        ];

        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/offline-events", $wire)
            ->assertStatus(409)
            ->assertJsonPath('error.conflict_evidence.reason', 'STOCK_UNAVAILABLE');

        $this->assertDatabaseCount('mobile_event_receipts', 0);
        $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
            ->withHeader('Accept', 'application/json')
            ->get("/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$eventId}/status")
            ->assertOk()
            ->assertJsonPath('status', 'unknown');
    }

    public function test_two_process_race_on_rejected_event_converges_and_status_waits_for_company_lock(): void
    {
        $schema = $this->requireIsolatedDisposableSchema();
        $directory = sys_get_temp_dir().'/mobile_receipt_race_'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        try {
            // 1. Two concurrent POST requests on E1 under low stock -> single rejected receipt, blocks restock replay
            $eventId1 = (string) Str::uuid();
            $payload1 = $this->salePayload($eventId1, quantity: '15.000000', amount: '870.000000');
            $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->rawToken];

            $workerA = $this->startWorkerProcess($schema, $directory, 'worker-a', [
                'mode' => 'http',
                'enable_cash_routes' => true,
                'hold_lock_table' => 'companies',
                'wait_for_file' => 'release-holder-1',
                'http' => [
                    'method' => 'POST',
                    'uri' => "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash",
                    'headers' => $headers + ['Content-Type' => 'application/json'],
                    'body' => $payload1,
                ],
            ]);
            touch($directory.'/go-worker-a');
            StrictBarrier::await(fn (): bool => is_file($directory.'/worker-a.locked'), fn (): bool => $workerA->isRunning());

            $workerB = $this->startWorkerProcess($schema, $directory, 'worker-b', [
                'mode' => 'http',
                'enable_cash_routes' => true,
                'http' => [
                    'method' => 'POST',
                    'uri' => "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash",
                    'headers' => $headers + ['Content-Type' => 'application/json'],
                    'body' => $payload1,
                ],
            ]);
            touch($directory.'/go-worker-b');
            $this->waitForWorkerWaitingOnCompaniesLock($directory, 'worker-b', $schema, $workerA, $workerB);

            touch($directory.'/release-holder-1');
            $this->assertSame(0, $workerA->wait(), $workerA->getErrorOutput().$workerA->getOutput());
            $this->assertSame(0, $workerB->wait(), $workerB->getErrorOutput().$workerB->getOutput());

            $outA = json_decode($workerA->getOutput(), true);
            $outB = json_decode($workerB->getOutput(), true);
            $this->assertSame(409, $outA['status']);
            $this->assertSame(409, $outB['status']);
            $this->assertSame('CONFLICT', $outA['body']['error']['code']);
            $this->assertSame('CONFLICT', $outB['body']['error']['code']);

            $this->assertSame(1, MobileEventReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->where('client_event_id', $eventId1)->count());
            $this->assertDatabaseHas('mobile_event_receipts', [
                'company_id' => $this->company->id,
                'client_event_id' => $eventId1,
                'status' => 'rejected',
                'sales_invoice_id' => null,
                'customer_payment_id' => null,
            ]);
            $this->assertDatabaseCount('sales_invoices', 0);

            // Restock and replay E1 -> still permanently rejected
            $this->actingAs($this->owner);
            app(CompanyContext::class)->setCompany($this->company, $this->owner);
            app(PostOpeningStockAction::class)->execute(
                company: $this->company,
                product: $this->product,
                warehouse: $this->warehouse,
                quantity: Quantity::of('50.000000'),
                unitCostBase: '20.000000',
                user: $this->owner,
                idempotencyKey: 'restock-race-'.Str::ulid(),
            );
            auth()->forgetUser();
            app(CompanyContext::class)->clearSessionless();

            $this->withHeader('Authorization', 'Bearer '.$this->rawToken)
                ->postJson("/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash", $payload1)
                ->assertStatus(409);
            $this->assertDatabaseCount('sales_invoices', 0);
        } finally {
            foreach ([$workerA ?? null, $workerB ?? null] as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop();
                }
            }
            if (is_dir($directory)) {
                @array_map('unlink', glob($directory.'/*') ?: []);
                @rmdir($directory);
            }
        }

        // 2. Concurrent POST E2 (failing stock, holding companies lock) vs GET /status E2 -> status waits and observes deterministic parked_conflict
        $directory2 = sys_get_temp_dir().'/mobile_receipt_race_'.bin2hex(random_bytes(8));
        mkdir($directory2, 0700);
        try {
            $eventId2 = (string) Str::uuid();
            $payload2 = $this->salePayload($eventId2, quantity: '99.000000', amount: '5742.000000');
            $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->rawToken];

            $postWorker = $this->startWorkerProcess($schema, $directory2, 'worker-a', [
                'mode' => 'http',
                'enable_cash_routes' => true,
                'hold_lock_table' => 'companies',
                'wait_for_file' => 'release-holder-2',
                'http' => [
                    'method' => 'POST',
                    'uri' => "/api/mobile/v2/companies/{$this->company->public_id}/sales/online-cash",
                    'headers' => $headers + ['Content-Type' => 'application/json'],
                    'body' => $payload2,
                ],
            ]);
            touch($directory2.'/go-worker-a');
            StrictBarrier::await(fn (): bool => is_file($directory2.'/worker-a.locked'), fn (): bool => $postWorker->isRunning());

            $statusWorker = $this->startWorkerProcess($schema, $directory2, 'worker-b', [
                'mode' => 'http',
                'enable_cash_routes' => true,
                'http' => [
                    'method' => 'GET',
                    'uri' => "/api/mobile/v2/companies/{$this->company->public_id}/offline-events/{$eventId2}/status",
                    'headers' => $headers,
                    'body' => '',
                ],
            ]);
            touch($directory2.'/go-worker-b');
            $this->waitForWorkerWaitingOnCompaniesLock($directory2, 'worker-b', $schema, $postWorker, $statusWorker);

            touch($directory2.'/release-holder-2');
            $this->assertSame(0, $postWorker->wait(), $postWorker->getErrorOutput().$postWorker->getOutput());
            $this->assertSame(0, $statusWorker->wait(), $statusWorker->getErrorOutput().$statusWorker->getOutput());

            $postOut = json_decode($postWorker->getOutput(), true);
            $statusOut = json_decode($statusWorker->getOutput(), true);

            $this->assertSame(409, $postOut['status']);
            $this->assertSame(200, $statusOut['status']);
            $this->assertSame('parked_conflict', $statusOut['body']['status']);
            $this->assertNull($statusOut['body']['official_invoice']);
            $this->assertSame('rejected', $statusOut['body']['conflict']['resolution_status']);
            $this->assertSame('INSUFFICIENT_STOCK', $statusOut['body']['conflict']['conflict_code']);
            $this->assertSame('sha256:'.hash('sha256', $this->canonicalBytes($payload2)), $statusOut['body']['payload_digest']);
            $this->assertSixReconciliations();
        } finally {
            foreach ([$postWorker ?? null, $statusWorker ?? null] as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop();
                }
            }
            if (is_dir($directory2)) {
                @array_map('unlink', glob($directory2.'/*') ?: []);
                @rmdir($directory2);
            }
        }
    }

    private function waitForWorkerWaitingOnCompaniesLock(
        string $directory,
        string $slot,
        DisposableMariaDbSchema $schema,
        Process $holder,
        Process $contender
    ): void {
        StrictBarrier::await(function () use ($directory, $slot, $schema): bool {
            $connectionPath = $directory.'/'.$slot.'.connection';
            if (! is_file($connectionPath)) {
                return false;
            }
            $id = trim((string) file_get_contents($connectionPath));
            if (! ctype_digit($id)) {
                return false;
            }
            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                $sql = strtolower((string) ($row->Info ?? ''));
                if ((string) $row->Id === $id && $row->db === $schema->schemaName()
                    && str_contains($sql, 'from `companies`') && str_contains($sql, 'for update')) {
                    return true;
                }
            }

            return false;
        }, fn (): bool => $holder->isRunning() && $contender->isRunning());
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function startWorkerProcess(DisposableMariaDbSchema $schema, string $directory, string $slot, array $input): Process
    {
        file_put_contents($directory.'/'.$slot.'.json', json_encode($input, JSON_THROW_ON_ERROR));
        chmod($directory.'/'.$slot.'.json', 0600);

        $settings = DisposableMariaDbSchema::testSettings();
        $env = array_replace([
            'APP_KEY' => (string) (config('app.key') ?: getenv('APP_KEY')),
            'PHASE8_ALLOW_DISPOSABLE_DB' => '1',
            'PHASE8_TEST_DB_HOST' => $settings['HOST'],
            'PHASE8_TEST_DB_PORT' => $settings['PORT'],
            'PHASE8_TEST_DB_USERNAME' => $settings['USERNAME'],
            'PHASE8_TEST_DB_PASSWORD' => $settings['PASSWORD'],
            'PHASE8_TEST_DB_EMPTY_PASSWORD' => $settings['PASSWORD'] === '' ? '1' : '0',
        ], $schema->environment());

        if ($input['enable_cash_routes'] ?? false) {
            $env['MOBILE_API_ENABLED'] = 'true';
            $env['MOBILE_MERCHANT_API_ENABLED'] = 'true';
            $env['MOBILE_V2_API_ENABLED'] = 'true';
            $env['MOBILE_V2_CASH_SLICE_ENABLED'] = 'true';
            $env['MOBILE_V2_OFFLINE_SALES_ENABLED'] = 'false';
        }

        $process = new Process([PHP_BINARY, base_path('tests/Support/mobile-receipt-worker.php'), $directory, $slot], base_path(), $env);
        $process->setTimeout(90)->start();

        $deadline = microtime(true) + 30;
        while (! is_file($directory.'/'.$slot.'.ready')) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $process->stop();
                $this->fail('Worker '.$slot.' failed to reach ready barrier: [err='.$process->getErrorOutput().'] [out='.$process->getOutput().']');
            }
            usleep(1000);
        }

        return $process;
    }
}
