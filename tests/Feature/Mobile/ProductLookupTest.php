<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Models\Company;
use App\Models\InventoryBalance;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ProductLookupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private Unit $unitPiece;

    private Warehouse $warehouseMain;

    private Warehouse $warehouseBranch;

    private Warehouse $warehouseTransit;

    private Warehouse $warehouseInactive;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.enabled' => true]);

        $this->user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        $this->company = Company::factory()->create([
            'base_currency_code' => 'ILS',
            'status' => 'active',
        ]);

        $this->user->companies()->attach($this->company->id, ['status' => 'active', 'is_owner' => false]);
        app(CompanyRoleService::class)->ensurePermissionsExist();
        app(CompanyRoleService::class)->seedCompanyRoles($this->company);
        setPermissionsTeamId($this->company->id);
        $this->user->assignRole('Cashier');

        app(CompanyContext::class)->setCompany($this->company, $this->user);

        $this->warehouseMain = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WH-MAIN',
            'name_ar' => 'المستودع الرئيسي',
            'active' => true,
            'is_default' => true,
            'is_transit' => false,
            'created_by' => $this->user->id,
        ]);

        $this->warehouseBranch = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WH-BRANCH',
            'name_ar' => 'مستودع الفرع',
            'active' => true,
            'is_default' => false,
            'is_transit' => false,
            'created_by' => $this->user->id,
        ]);

        $this->warehouseTransit = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WH-TRANSIT',
            'name_ar' => 'مستودع قيد النقل',
            'active' => true,
            'is_default' => false,
            'is_transit' => true,
            'created_by' => $this->user->id,
        ]);

        $this->warehouseInactive = Warehouse::create([
            'company_id' => $this->company->id,
            'code' => 'WH-INACTIVE',
            'name_ar' => 'مستودع معطل',
            'active' => false,
            'is_default' => false,
            'is_transit' => false,
            'created_by' => $this->user->id,
        ]);

        $this->unitPiece = Unit::create([
            'company_id' => $this->company->id,
            'code' => 'PCS',
            'name_ar' => 'حبة',
            'name_en' => 'Piece',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);
    }

    private function issueToken(?User $user = null, ?Company $company = null): string
    {
        $actor = $user ?? $this->user;
        $tenant = $company ?? $this->company;

        $raw = 'st_m_'.bin2hex(random_bytes(32));
        $deviceId = (string) Str::uuid();
        MobileDevice::create(['device_id' => $deviceId, 'device_name' => 'POS-Tablet', 'user_id' => $actor->id]);

        MobileAccessToken::create([
            'token_hash' => hash('sha256', $raw),
            'device_id' => $deviceId,
            'user_id' => $actor->id,
            'company_id' => $tenant->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $actor->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);

        return $raw;
    }

    private function createProductWithBaseUnit(
        string $sku,
        string $price = '10.000000',
        bool $active = true,
        bool $trackStock = true,
        ?string $publicId = null
    ): Product {
        return CompanyScope::executeWithoutScope(function () use ($sku, $price, $active, $trackStock, $publicId): Product {
            $product = Product::create([
                'public_id' => $publicId,
                'company_id' => $this->company->id,
                'sku' => $sku,
                'name_ar' => 'منتج '.$sku,
                'name_en' => 'Product '.$sku,
                'product_type' => Product::TYPE_STOCK,
                'base_unit_id' => $this->unitPiece->id,
                'track_stock' => $trackStock,
                'default_sale_price_base' => $price,
                'active' => $active,
                'created_by' => $this->user->id,
            ]);

            ProductUnit::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'unit_id' => $this->unitPiece->id,
                'conversion_to_base' => '1.000000',
                'is_base' => true,
                'is_default_sale' => true,
                'default_sale_price_base' => $price,
                'active' => true,
            ]);

            return $product;
        });
    }

    private function assertSchemaValid(string $json): void
    {
        $validator = new Process([
            PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3',
            base_path('tests/Support/Mobile/validate-response.py'),
            'product-catalog-response',
        ]);
        $validator->setInput($json)->mustRun();
    }

    public function test_home_low_stock_counts_exact_physical_totals_and_respects_permission(): void
    {
        config(['mobile.merchant_api_enabled' => true]);
        $this->user->syncRoles([]);
        $this->user->givePermissionTo('inventory.stock.view');
        $product = $this->createProductWithBaseUnit('BOUNDARY');
        $product->update(['minimum_stock_base' => '1.375000']);
        foreach ([
            [$this->warehouseMain, '1.000000'],
            [$this->warehouseBranch, '0.375000'],
            [$this->warehouseInactive, '5.000000'],
        ] as [$warehouse, $quantity]) {
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'quantity_base' => $quantity,
            ]);
        }

        $url = "/api/mobile/v1/companies/{$this->company->public_id}/home";
        $token = $this->issueToken();
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('low_stock_count', 1);

        $product->update(['minimum_stock_base' => '1.374999']);
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('low_stock_count', 0);

        $this->createProductWithBaseUnit('NO-MINIMUM');
        $this->createProductWithBaseUnit('INACTIVE', active: false)->update(['minimum_stock_base' => '1']);
        $this->createProductWithBaseUnit('UNTRACKED', trackStock: false)->update(['minimum_stock_base' => '1']);
        $this->createProductWithBaseUnit('MISSING')->update(['minimum_stock_base' => '0']);
        CompanyScope::executeWithoutScope(function (): void {
            $other = Company::factory()->create();
            $unit = Unit::create(['company_id' => $other->id, 'code' => 'PCS', 'name_ar' => 'حبة']);
            Product::create([
                'company_id' => $other->id, 'base_unit_id' => $unit->id, 'sku' => 'FOREIGN',
                'name_ar' => 'منتج', 'product_type' => Product::TYPE_STOCK, 'track_stock' => true,
                'active' => true, 'minimum_stock_base' => '1', 'created_by' => $this->user->id,
            ]);
        });
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('low_stock_count', 1);

        setPermissionsTeamId($this->company->id);
        $this->user->revokePermissionTo('inventory.stock.view');
        $this->withToken($token)->getJson($url)->assertOk()
            ->assertJsonStructure(['low_stock_count'])->assertJsonPath('low_stock_count', null);
    }

    public function test_product_detail_matches_catalog_physical_stock_after_partial_receipt(): void
    {
        config(['mobile.merchant_api_enabled' => true]);
        $product = $this->createProductWithBaseUnit('SKU-PARTIAL');
        foreach ([
            [$this->warehouseMain, '1.000000'],
            [$this->warehouseBranch, '0.375000'],
            [$this->warehouseTransit, '0.625000'],
            [$this->warehouseInactive, '5.000000'],
        ] as [$warehouse, $quantity]) {
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'quantity_base' => $quantity,
            ]);
        }

        $token = $this->issueToken();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/products";
        $this->withToken($token)->getJson($url)->assertOk()
            ->assertJsonPath('products.0.available_quantity', '1.375000');
        $this->withToken($token)->getJson("{$url}/{$product->public_id}")->assertOk()
            ->assertJsonPath('available_quantity', '1.375000')
            ->assertJsonPath('stock_count', '1.375000');
    }

    public function test_legacy_requests_remain_unchanged_and_tolerate_unknown_params(): void
    {
        $product = $this->createProductWithBaseUnit('SKU-LEGACY-01', '25.000000');

        CompanyScope::executeWithoutScope(function () use ($product): void {
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouseMain->id,
                'quantity_base' => '15.000000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouseBranch->id,
                'quantity_base' => '25.500000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouseTransit->id,
                'quantity_base' => '100.000000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouseInactive->id,
                'quantity_base' => '200.000000',
            ]);
        });

        config(['mobile.merchant_api_enabled' => false]);
        $token = $this->issueToken();

        foreach ([
            "/api/mobile/v1/companies/{$this->company->public_id}/products",
            "/api/mobile/v1/companies/{$this->company->public_id}/products?legacy_ignored=1",
        ] as $uri) {
            $resp = $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson($uri)
                ->assertOk();

            $this->assertSchemaValid((string) $resp->getContent());

            $payload = $resp->json();
            $this->assertSame(
                ['company_id', 'catalog_snapshot_version', 'generated_at', 'next_cursor', 'has_more', 'products'],
                array_keys($payload)
            );
            $this->assertArrayNotHasKey('lookup_context', $payload);
            $this->assertSame('40.500000', $payload['products'][0]['available_quantity']);
        }
    }

    public function test_paged_search_and_warehouse_lookup_return_products_by_public_id_with_different_stock_scopes(): void
    {
        // Reverse insertion order and put a non-match between the two literal prefix matches.
        $last = $this->createProductWithBaseUnit('OIL_A', publicId: '01JCV8X9M8ZZZZZZZZZZZZZZZZ');
        $this->createProductWithBaseUnit('OIL-B', publicId: '01JCV8X9M7J2K3M4N5P6Q7R8S9');
        $first = $this->createProductWithBaseUnit('OIL_Z', publicId: '01JCV8X9M6A1B2C3D4E5F6G7H8');
        foreach ([[$this->warehouseMain, '1.250000'], [$this->warehouseBranch, '0.375000']] as [$warehouse, $quantity]) {
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $last->id,
                'warehouse_id' => $warehouse->id,
                'quantity_base' => $quantity,
            ]);
        }

        $token = $this->issueToken();
        $base = "/api/mobile/v1/companies/{$this->company->public_id}/products";
        $search = "{$base}?limit=1&search=OIL_";
        $page = $this->withToken($token)->getJson($search)->assertOk()
            ->assertJsonPath('company_id', $this->company->public_id)
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $first->public_id)
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('next_cursor', $first->public_id)
            ->assertJsonMissingPath('lookup_context');

        $cursor = $page->json('next_cursor');
        $snapshot = $page->json('catalog_snapshot_version');
        $this->assertNotEmpty($snapshot);
        $this->withToken($token)->getJson("{$search}&cursor={$cursor}&catalog_snapshot_version={$snapshot}")
            ->assertOk()
            ->assertJsonPath('catalog_snapshot_version', $snapshot)
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $last->public_id)
            ->assertJsonPath('products.0.available_quantity', '1.625000')
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('next_cursor', null)
            ->assertJsonMissingPath('lookup_context');

        $warehouseId = $this->warehouseBranch->public_id;
        $lookup = $this->withToken($token)
            ->getJson("{$base}?ids={$last->public_id}%2C{$first->public_id}&warehouse_id={$warehouseId}")
            ->assertOk()
            ->assertJsonPath('company_id', $this->company->public_id)
            ->assertJsonPath('lookup_context.warehouse_id', $warehouseId)
            ->assertJsonPath('lookup_context.requested_ids', [$last->public_id, $first->public_id])
            ->assertJsonPath('products.1.available_quantity', '0.375000')
            ->assertJsonMissingPath('catalog_snapshot_version')
            ->assertJsonMissingPath('next_cursor')
            ->assertJsonMissingPath('has_more');
        $this->assertSame([$first->public_id, $last->public_id], array_column($lookup->json('products'), 'id'));
    }

    public function test_lookup_query_validation_rejects_malformed_duplicate_array_conflicting_and_incomplete_params(): void
    {
        $token = $this->issueToken();
        $u1 = '01JCV8X9M6A1B2C3D4E5F6G7H8';
        $u2 = '01JCV8X9M7J2K3M4N5P6Q7R8S9';
        $wh = $this->warehouseMain->public_id;
        $base = "/api/mobile/v1/companies/{$this->company->public_id}/products";

        $thirtyOneIds = [];
        for ($i = 0; $i < 31; $i++) {
            $thirtyOneIds[] = sprintf('01JCV8X9M6A1B2C3D4E5F6%02d00', $i);
        }

        // Valid baseline 30-ID max check passes with exact 4-key envelope and empty products[]
        $thirtyIds = array_slice($thirtyOneIds, 0, 30);
        $thirtyResp = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($base.'?ids='.implode('%2C', $thirtyIds)."&warehouse_id={$wh}")
            ->assertOk();
        $this->assertSchemaValid((string) $thirtyResp->getContent());
        $this->assertSame(['company_id', 'generated_at', 'lookup_context', 'products'], array_keys($thirtyResp->json()));
        $this->assertSame([], $thirtyResp->json('products'));
        $this->assertSame($thirtyIds, $thirtyResp->json('lookup_context.requested_ids'));

        $invalidQueries = [
            // Missing pair partner
            "ids={$u1}",
            "warehouse_id={$wh}",
            // Raw QUERY_STRING duplicates (collapsed by normalized query bags)
            "ids={$u1}&ids={$u2}&warehouse_id={$wh}",
            "ids={$u1}&%69ds={$u2}&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id={$wh}&warehouse_id={$wh}",
            // Array syntax
            "ids[]={$u1}&warehouse_id={$wh}",
            "ids[0]={$u1}&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id[]={$wh}",
            "ids={$u1}&warehouse_id[0]={$wh}",
            "ids[]={$u1}",
            "warehouse_id[]={$wh}",
            // Empty / missing equals
            "ids=&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id=",
            "ids&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id",
            // Empty comma segments / whitespace / newlines / non-Crockford / UUID
            "ids=,{$u1}&warehouse_id={$wh}",
            "ids={$u1},&warehouse_id={$wh}",
            "ids={$u1},,{$u2}&warehouse_id={$wh}",
            "ids={$u1},%20{$u2}&warehouse_id={$wh}",
            "ids={$u1}+&warehouse_id={$wh}",
            "ids={$u1}%0A&warehouse_id={$wh}",
            'ids='.strtolower($u1)."&warehouse_id={$wh}",
            "ids=01JCV8X9M6A1B2C3D4E5F6G7I8&warehouse_id={$wh}", // 'I' invalid Crockford
            "ids=01JCV8X9M6A1B2C3D4E5F6G7L8&warehouse_id={$wh}", // 'L' invalid Crockford
            "ids=01JCV8X9M6A1B2C3D4E5F6G7O8&warehouse_id={$wh}", // 'O' invalid Crockford
            "ids=01JCV8X9M6A1B2C3D4E5F6G7U8&warehouse_id={$wh}", // 'U' invalid Crockford
            "ids=c1a2b3c4-d5e6-4f7a-8b9c-0d1e2f3a4b5c&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id=c1a2b3c4-d5e6-4f7a-8b9c-0d1e2f3a4b5c",
            "ids={$u1}&warehouse_id={$wh}%0A",
            // Duplicate IDs inside ids list
            "ids={$u1},{$u1}&warehouse_id={$wh}",
            "ids={$u1}%2C{$u1}&warehouse_id={$wh}",
            // Exceeds 30 IDs / decoded > 809 / raw > 867 / warehouse raw > 78
            'ids='.implode(',', $thirtyOneIds)."&warehouse_id={$wh}",
            'ids='.str_repeat('%30', 300)."&warehouse_id={$wh}",
            "ids={$u1}&warehouse_id=".str_repeat('%30', 27),
            // Conflicting catalog/snapshot parameters (even empty)
            "ids={$u1}&warehouse_id={$wh}&search=oil",
            "ids={$u1}&warehouse_id={$wh}&search=",
            "ids={$u1}&warehouse_id={$wh}&limit=10",
            "ids={$u1}&warehouse_id={$wh}&cursor={$u2}",
            "ids={$u1}&warehouse_id={$wh}&catalog_snapshot_version=snap1",
            // Unknown parameters & malformed empty segments
            "ids={$u1}&warehouse_id={$wh}&unknown=1",
            "ids={$u1}&warehouse_id={$wh}&",
            "ids={$u1}&&warehouse_id={$wh}",
        ];

        foreach ($invalidQueries as $qs) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("{$base}?{$qs}")
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonMissingPath('products');
        }
    }

    public function test_lookup_warehouse_validation_returns_uniform_422_without_existence_oracle(): void
    {
        $token = $this->issueToken();
        $product = $this->createProductWithBaseUnit('SKU-WH-TEST');

        $otherCompany = Company::factory()->create(['status' => 'active']);
        $foreignWarehouse = CompanyScope::executeWithoutScope(fn () => Warehouse::create([
            'company_id' => $otherCompany->id,
            'code' => 'WH-FOREIGN',
            'name_ar' => 'مستودع شركة أخرى',
            'active' => true,
            'is_default' => true,
            'is_transit' => false,
            'created_by' => $this->user->id,
        ]));

        $softDeletedWarehouse = CompanyScope::executeWithoutScope(function () {
            $wh = Warehouse::create([
                'company_id' => $this->company->id,
                'code' => 'WH-DELETED',
                'name_ar' => 'مستودع محذوف',
                'active' => true,
                'is_default' => false,
                'is_transit' => false,
                'created_by' => $this->user->id,
            ]);
            $wh->delete();

            return $wh;
        });

        $invalidWarehouseIds = [
            '01JCV8X9M9ZZZZZZZZZZZZZZZZ', // Nonexistent ULID
            $foreignWarehouse->public_id,
            $this->warehouseInactive->public_id,
            $this->warehouseTransit->public_id,
            $softDeletedWarehouse->public_id,
        ];

        $messages = [];
        foreach ($invalidWarehouseIds as $whId) {
            $resp = $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids={$product->public_id}&warehouse_id={$whId}")
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_FAILED');

            $messages[] = $resp->json('error.message');
        }

        // Uniform error message across nonexistent, foreign, inactive, transit, and deleted warehouses
        $this->assertCount(1, array_unique($messages));
    }

    public function test_lookup_scopes_stock_to_warehouse_preserves_unit_precision_redacts_costs_and_omits_unknown_foreign(): void
    {
        // Seed 35 products first so target product sits past page 1 of legacy GET /products
        for ($i = 1; $i <= 35; $i++) {
            $this->createProductWithBaseUnit(sprintf('SKU-PAGE1-%03d', $i));
        }

        [$targetProduct, $unstockedProduct, $inactiveProduct, $softDeletedProduct, $foreignProduct, $boxUnit, $halfUnit] = CompanyScope::executeWithoutScope(function (): array {
            $box = Unit::create([
                'company_id' => $this->company->id,
                'code' => 'BOX',
                'name_ar' => 'صندوق',
                'name_en' => 'Box',
                'allows_fraction' => false,
                'decimal_places' => 0,
                'active' => true,
            ]);

            $half = Unit::create([
                'company_id' => $this->company->id,
                'code' => 'HALF',
                'name_ar' => 'نصف',
                'name_en' => 'Half',
                'allows_fraction' => true,
                'decimal_places' => 3,
                'active' => true,
            ]);

            $oldUnit = Unit::create([
                'company_id' => $this->company->id,
                'code' => 'OLD',
                'name_ar' => 'قديم',
                'allows_fraction' => false,
                'decimal_places' => 0,
                'active' => true,
            ]);

            $target = Product::create([
                'company_id' => $this->company->id,
                'sku' => 'SKU-ZZZZ-TARGET',
                'name_ar' => 'المنتج المستهدف',
                'name_en' => 'Target Product',
                'product_type' => Product::TYPE_STOCK,
                'base_unit_id' => $this->unitPiece->id,
                'track_stock' => true,
                'default_sale_price_base' => '10.000000',
                'default_purchase_cost_base' => '19.123456',
                'active' => true,
                'created_by' => $this->user->id,
            ]);

            ProductUnit::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'unit_id' => $this->unitPiece->id,
                'conversion_to_base' => '1.000000',
                'is_base' => true,
                'is_default_sale' => false,
                'default_purchase_price_base' => '19.123456',
                'default_sale_price_base' => '10.000000',
                'active' => true,
            ]);
            ProductUnit::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'unit_id' => $box->id,
                'conversion_to_base' => '12.000000',
                'is_base' => false,
                'is_default_sale' => true,
                'default_purchase_price_base' => '180.654321',
                'default_sale_price_base' => null, // Fallback 10 * 12 = 120.000000
                'active' => true,
            ]);
            ProductUnit::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'unit_id' => $half->id,
                'conversion_to_base' => '0.500000',
                'is_base' => false,
                'is_default_sale' => false,
                'default_sale_price_base' => '5.250000',
                'active' => true,
            ]);
            // Inactive ProductUnit must be excluded
            ProductUnit::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'unit_id' => $oldUnit->id,
                'conversion_to_base' => '6.000000',
                'is_base' => false,
                'is_default_sale' => false,
                'default_sale_price_base' => '50.000000',
                'active' => false,
            ]);

            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'warehouse_id' => $this->warehouseMain->id,
                'quantity_base' => '10.500000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'warehouse_id' => $this->warehouseBranch->id,
                'quantity_base' => '50.250000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'warehouse_id' => $this->warehouseTransit->id,
                'quantity_base' => '99.000000',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $target->id,
                'warehouse_id' => $this->warehouseInactive->id,
                'quantity_base' => '77.000000',
            ]);

            $unstocked = $this->createProductWithBaseUnit('SKU-UNSTOCKED', '8.500000', true, true);
            $inactive = $this->createProductWithBaseUnit('SKU-INACTIVE', '8.500000', false, true);

            $deleted = $this->createProductWithBaseUnit('SKU-DELETED', '8.500000', true, true);
            $deleted->delete();

            $otherCompany = Company::factory()->create(['status' => 'active']);
            $otherUnit = Unit::create([
                'company_id' => $otherCompany->id,
                'code' => 'PCS',
                'name_ar' => 'حبة',
                'allows_fraction' => false,
                'decimal_places' => 0,
                'active' => true,
            ]);
            $foreign = Product::create([
                'company_id' => $otherCompany->id,
                'sku' => 'SKU-FOREIGN',
                'name_ar' => 'منتج أجنبي',
                'product_type' => Product::TYPE_STOCK,
                'base_unit_id' => $otherUnit->id,
                'track_stock' => true,
                'default_sale_price_base' => '99.000000',
                'active' => true,
                'created_by' => $this->user->id,
            ]);
            ProductUnit::create([
                'company_id' => $otherCompany->id,
                'product_id' => $foreign->id,
                'unit_id' => $otherUnit->id,
                'conversion_to_base' => '1.000000',
                'is_base' => true,
                'is_default_sale' => true,
                'default_sale_price_base' => '99.000000',
                'active' => true,
            ]);

            return [$target, $unstocked, $inactive, $deleted, $foreign, $box, $half];
        });

        // Grant Manager role (which includes inventory.cost.view) to prove cost is STILL redacted in Mobile V1 lookup
        setPermissionsTeamId($this->company->id);
        $this->user->syncRoles(['Manager']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $token = $this->issueToken();
        $nonexistentId = '01JCV8X9M9ZZZZZZZZZZZZZZZZ';
        $requestedIds = [
            $targetProduct->public_id,
            $unstockedProduct->public_id,
            $inactiveProduct->public_id,
            $softDeletedProduct->public_id,
            $foreignProduct->public_id,
            $nonexistentId,
        ];

        $respMain = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids=".implode('%2C', $requestedIds)."&warehouse_id={$this->warehouseMain->public_id}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');

        $rawJson = (string) $respMain->getContent();
        $this->assertSchemaValid($rawJson);

        // Strict cost redaction check even for Manager with inventory.cost.view
        $this->assertStringNotContainsString('19.123456', $rawJson);
        $this->assertStringNotContainsString('180.654321', $rawJson);
        $this->assertStringNotContainsString('default_purchase_cost_base', $rawJson);
        $this->assertStringNotContainsString('default_purchase_price_base', $rawJson);

        $data = $respMain->json();
        $this->assertSame(['company_id', 'generated_at', 'lookup_context', 'products'], array_keys($data));
        $this->assertSame([
            'mode' => 'exact_ids',
            'schema_version' => '1',
            'warehouse_id' => $this->warehouseMain->public_id,
            'requested_ids' => $requestedIds,
        ], $data['lookup_context']);

        // Only active same-company products returned; inactive, deleted, foreign, nonexistent omitted
        $returnedIds = collect($data['products'])->pluck('id')->all();
        $expectedSortedIds = [$targetProduct->public_id, $unstockedProduct->public_id];
        sort($expectedSortedIds, SORT_STRING);
        $this->assertSame($expectedSortedIds, $returnedIds);

        $targetDto = collect($data['products'])->firstWhere('id', $targetProduct->public_id);
        $this->assertSame('10.500000', $targetDto['available_quantity']);
        $this->assertSame('10.000000', $targetDto['unit_price']);
        $this->assertSame($boxUnit->public_id, $targetDto['default_unit']['unit_id']);
        $this->assertSame('12.000000', $targetDto['default_unit']['conversion_to_base']);
        $this->assertSame('120.000000', $targetDto['default_unit']['sale_price']);

        $unitsByCode = collect($targetDto['units'])->keyBy('code');
        $this->assertSame(['BOX', 'HALF', 'PCS'], collect($targetDto['units'])->pluck('code')->sort()->values()->all());
        $this->assertSame('0.500000', $unitsByCode['HALF']['conversion_to_base']);
        $this->assertSame('5.250000', $unitsByCode['HALF']['sale_price']);
        $this->assertSame($halfUnit->public_id, $unitsByCode['HALF']['unit_id']);

        // Tracked product with no balance row in warehouseMain reports 0.000000
        $unstockedDto = collect($data['products'])->firstWhere('id', $unstockedProduct->public_id);
        $this->assertSame('0.000000', $unstockedDto['available_quantity']);

        // Switching warehouse_id returns branch stock (50.250000) without mixing main/transit/inactive
        $respBranch = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids={$targetProduct->public_id}&warehouse_id={$this->warehouseBranch->public_id}")
            ->assertOk();
        $this->assertSchemaValid((string) $respBranch->getContent());
        $this->assertSame('50.250000', $respBranch->json('products.0.available_quantity'));
    }

    public function test_lookup_enforces_fresh_policy_compatibility_and_role_revocation(): void
    {
        $product = $this->createProductWithBaseUnit('SKU-AUTH-01');
        $token = $this->issueToken();
        $base = "/api/mobile/v1/companies/{$this->company->public_id}/products";
        $uri = "{$base}?ids={$product->public_id}&warehouse_id={$this->warehouseMain->public_id}";

        $this->getJson($uri)->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED')
            ->assertJsonMissingPath('products');

        // Existing ProductPolicy + WarehousePolicy compatible roles succeed without extra grants
        foreach (['Cashier', 'Sales', 'Warehouse', 'Viewer', 'Manager'] as $roleName) {
            setPermissionsTeamId($this->company->id);
            $this->user->syncRoles([$roleName]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson($uri)
                ->assertOk()
                ->assertJsonPath('products.0.id', $product->public_id);
        }

        // Revoking role/permissions immediately denies subsequent lookup on the same active token
        setPermissionsTeamId($this->company->id);
        $this->user->syncRoles([]);
        $this->user->syncPermissions([]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([$uri, "{$base}?search=SKU-AUTH&limit=1"] as $requestUri) {
            $this->withToken($token)->getJson($requestUri)
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'FORBIDDEN')
                ->assertJsonMissingPath('products');
        }

        // Re-grant role (restore team ID after MobileAuthenticate cleared CompanyContext), then suspend company membership -> immediate 403 FORBIDDEN_TENANT_MISMATCH
        setPermissionsTeamId($this->company->id);
        $this->user->syncRoles(['Cashier']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($uri)
            ->assertOk();

        // Cross-tenant company URL with valid token for own company -> immediate 403 FORBIDDEN_TENANT_MISMATCH
        $otherCompany = Company::factory()->create(['status' => 'active']);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$otherCompany->public_id}/products?ids={$product->public_id}&warehouse_id={$this->warehouseMain->public_id}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH');

        DB::table('company_user')
            ->where('company_id', $this->company->id)
            ->where('user_id', $this->user->id)
            ->update(['status' => 'suspended']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($uri)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_TENANT_MISMATCH');

        // Feature flag disabled fails closed with 404 MOBILE_API_DISABLED
        config(['mobile.enabled' => false]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($uri)
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'MOBILE_API_DISABLED');
    }

    public function test_lookup_rejects_missing_or_inactive_base_or_default_unit_with_409(): void
    {
        $token = $this->issueToken();

        $productInactiveBase = $this->createProductWithBaseUnit('SKU-BAD-BASE');
        $inactiveUnit = CompanyScope::executeWithoutScope(fn () => Unit::create([
            'company_id' => $this->company->id,
            'code' => 'OLD-BASE',
            'name_ar' => 'وحدة معطلة',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => false,
        ]));
        CompanyScope::executeWithoutScope(function () use ($productInactiveBase, $inactiveUnit): void {
            $productInactiveBase->update(['base_unit_id' => $inactiveUnit->id]);
        });

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids={$productInactiveBase->public_id}&warehouse_id={$this->warehouseMain->public_id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CONTRACT_INCOMPATIBLE');

        $productMissingDefaultSale = $this->createProductWithBaseUnit('SKU-NO-DEF-SALE');
        CompanyScope::executeWithoutScope(function () use ($productMissingDefaultSale): void {
            ProductUnit::where('company_id', $this->company->id)
                ->where('product_id', $productMissingDefaultSale->id)
                ->update(['is_default_sale' => false]);
        });

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids={$productMissingDefaultSale->public_id}&warehouse_id={$this->warehouseMain->public_id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CONTRACT_INCOMPATIBLE');
    }

    public function test_lookup_advisory_exactness_clamps_negative_zeroes_untracked_and_performs_no_economic_writes(): void
    {
        $token = $this->issueToken();

        $fractional = $this->createProductWithBaseUnit('SKU-FRAC-01', '12.345000', true, true);
        $negative = $this->createProductWithBaseUnit('SKU-NEG-01', '5.000000', true, true);
        $untracked = $this->createProductWithBaseUnit('SKU-UNTRACK-01', '7.250000', true, false);

        CompanyScope::executeWithoutScope(function () use ($fractional, $negative, $untracked): void {
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $fractional->id,
                'warehouse_id' => $this->warehouseMain->id,
                'quantity_base' => '12.345678',
            ]);
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $negative->id,
                'warehouse_id' => $this->warehouseMain->id,
                'quantity_base' => '-3.500000',
            ]);
            // Even if a stale balance row exists, untracked product must report 0.000000
            InventoryBalance::create([
                'company_id' => $this->company->id,
                'product_id' => $untracked->id,
                'warehouse_id' => $this->warehouseMain->id,
                'quantity_base' => '99.000000',
            ]);
        });

        $ids = [$fractional->public_id, $negative->public_id, $untracked->public_id];
        $resp = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/products?ids=".implode(',', $ids)."&warehouse_id={$this->warehouseMain->public_id}")
            ->assertOk();

        $this->assertSchemaValid((string) $resp->getContent());
        $byId = collect($resp->json('products'))->keyBy('id');
        $this->assertSame('12.345678', $byId[$fractional->public_id]['available_quantity']);
        $this->assertSame('0.000000', $byId[$negative->public_id]['available_quantity']);
        $this->assertSame('0.000000', $byId[$untracked->public_id]['available_quantity']);

        // Confirm advisory lookup performs zero financial/stock economic writes
        $this->assertSame(0, DB::table('stock_movements')->where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('inventory_lots')->where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('sales_invoices')->where('company_id', $this->company->id)->count());
        $this->assertSame(0, DB::table('posting_batches')->where('company_id', $this->company->id)->count());
    }

    public function test_lookup_1_10_30_ids_small_vs_10k_catalog_query_budget_and_payload_parity(): void
    {
        // Seed 30 target products with warehouse balances in main + branch
        $targetProducts = [];
        for ($i = 1; $i <= 30; $i++) {
            $p = $this->createProductWithBaseUnit(sprintf('SKU-BUDGET-%02d', $i), sprintf('%d.000000', 10 + $i));
            CompanyScope::executeWithoutScope(function () use ($p, $i): void {
                InventoryBalance::create([
                    'company_id' => $this->company->id,
                    'product_id' => $p->id,
                    'warehouse_id' => $this->warehouseMain->id,
                    'quantity_base' => sprintf('%d.000000', $i),
                ]);
                InventoryBalance::create([
                    'company_id' => $this->company->id,
                    'product_id' => $p->id,
                    'warehouse_id' => $this->warehouseBranch->id,
                    'quantity_base' => sprintf('%d.000000', 100 + $i),
                ]);
            });
            $targetProducts[] = $p;
        }

        $token = $this->issueToken();

        $clock = CarbonImmutable::now()->startOfSecond();

        $runMeasurement = function (array $ids) use ($token, &$clock): array {
            // Advance 2s deterministically per probe so token last_used_at update never depends on wall-clock second boundaries.
            $clock = $clock->addSeconds(2);
            CarbonImmutable::setTestNow($clock);

            $idsParam = implode(',', $ids);
            $uri = "/api/mobile/v1/companies/{$this->company->public_id}/products?ids={$idsParam}&warehouse_id={$this->warehouseMain->public_id}";

            DB::flushQueryLog();
            DB::enableQueryLog();
            $resp = $this->withHeader('Authorization', "Bearer {$token}")->getJson($uri);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $resp->assertOk();
            $payload = $resp->json();
            unset($payload['generated_at']);

            return [
                'query_count' => count($queries),
                'queries' => $queries,
                'payload' => $payload,
            ];
        };

        $ids1 = [$targetProducts[0]->public_id];
        $ids10 = array_map(static fn (Product $p): string => $p->public_id, array_slice($targetProducts, 0, 10));
        $ids30 = array_map(static fn (Product $p): string => $p->public_id, $targetProducts);

        try {
            // Warm authorization separately so cold permission-cache queries do not distort catalog scaling.
            $cold1 = $runMeasurement($ids1);
            $small1 = $runMeasurement($ids1);
            $small10 = $runMeasurement($ids10);
            $small30 = $runMeasurement($ids30);
            $this->assertSame($cold1['payload'], $small1['payload'], 'Authorization warmup must not alter the response.');

            // Now insert 10,000 unrelated active products into the SAME company
            $now = $clock->format('Y-m-d H:i:s');
            for ($offset = 0; $offset < 10000; $offset += 500) {
                $productRows = [];
                $skus = [];
                for ($j = 0; $j < 500; $j++) {
                    $seq = $offset + $j + 1;
                    $sku = sprintf('SKU-10K-%05d', $seq);
                    $skus[] = $sku;
                    $productRows[] = [
                        'public_id' => (string) Str::ulid(),
                        'company_id' => $this->company->id,
                        'sku' => $sku,
                        'name_ar' => 'منتج ضخمة '.$seq,
                        'name_en' => 'Bulk Product '.$seq,
                        'product_type' => Product::TYPE_STOCK,
                        'base_unit_id' => $this->unitPiece->id,
                        'track_stock' => true,
                        'default_sale_price_base' => '15.000000',
                        'active' => true,
                        'created_by' => $this->user->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('products')->insert($productRows);

                $insertedIds = DB::table('products')
                    ->where('company_id', $this->company->id)
                    ->whereIn('sku', $skus)
                    ->pluck('id');

                $unitRows = [];
                foreach ($insertedIds as $pid) {
                    $unitRows[] = [
                        'company_id' => $this->company->id,
                        'product_id' => $pid,
                        'unit_id' => $this->unitPiece->id,
                        'conversion_to_base' => '1.000000',
                        'is_base' => true,
                        'is_default_sale' => true,
                        'default_sale_price_base' => '15.000000',
                        'active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('product_units')->insert($unitRows);
            }

            $large1 = $runMeasurement($ids1);
            $large10 = $runMeasurement($ids10);
            $large30 = $runMeasurement($ids30);
        } finally {
            CarbonImmutable::setTestNow();
        }

        foreach ([
            [1, $small1, $large1],
            [10, $small10, $large10],
            [30, $small30, $large30],
        ] as [$count, $small, $large]) {
            // Identical bounded SQL query count regardless of 30 vs 10,030 catalog size
            $this->assertSame($small['query_count'], $large['query_count'], "Query count drifted at {$count} IDs.");
            // Bound the actual lookup reads separately from independently authorized middleware work.
            $domainQueries = array_filter($large['queries'], static fn (array $query): bool => preg_match('/from\s+[`"]?(?:warehouses|products|units|product_barcodes|inventory_balances|product_units)[`"]?(?:\s|$)/i', $query['query']) === 1
            );
            $this->assertLessThanOrEqual(8, count($domainQueries), "Bounded product/warehouse projection exceeded its eager-load budget at {$count} IDs.");

            // Identical returned products & lookup_context payload regardless of 10k unrelated products
            $this->assertSame($small['payload'], $large['payload'], "Payload drifted at {$count} IDs.");

            // Prove NO CatalogSnapshot::computeVersion O(n) 256-chunk scan ran
            $allSql = implode("\n", array_column($large['queries'], 'query'));
            $this->assertStringNotContainsString('limit 256', strtolower($allSql));
            $this->assertDoesNotMatchRegularExpression('/["`]id["`]\s*>\s*\?/i', $allSql);

            // Prove products query used indexed public_id IN (...) with bounded limit and warehouse-scoped balances
            $this->assertMatchesRegularExpression('/from\s+["`]products["`].*["`]public_id["`]\s+in\s*\(/i', $allSql);
            $this->assertMatchesRegularExpression('/from\s+["`]inventory_balances["`].*["`]warehouse_id["`]\s*=\s*\?/i', $allSql);
        }

        // On MariaDB/MySQL, verify query planner uses index rather than full 10k table scan
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $placeholders = implode(',', array_fill(0, 30, '?'));
            $explain = DB::select(
                "EXPLAIN SELECT id, public_id FROM products WHERE company_id = ? AND active = 1 AND deleted_at IS NULL AND public_id IN ({$placeholders}) ORDER BY public_id ASC LIMIT 30",
                array_merge([$this->company->id], $ids30)
            );
            $this->assertNotEmpty($explain);
            $first = (array) $explain[0];
            $this->assertNotSame('ALL', $first['type'] ?? null, 'Product lookup must use an index, not a full table scan.');
            $this->assertLessThanOrEqual(30, (int) ($first['rows'] ?? 0));
        }
    }
}
