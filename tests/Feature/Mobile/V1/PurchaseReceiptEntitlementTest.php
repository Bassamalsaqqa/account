<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile\V1;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\CreatePurchaseReturnDraftAction;
use App\Actions\Purchasing\EnsureCompanyInTransitWarehouseAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Models\Company;
use App\Models\CompanyPurchaseSetting;
use App\Models\Currency;
use App\Models\InventoryBalance;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class PurchaseReceiptEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Vendor $vendor;

    private Warehouse $warehouse;

    private Unit $unit;

    private Product $product;

    private string $deviceId;

    private string $token;

    private MobileAccessToken $accessToken;

    private MobileDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        app(CompanyContext::class)->clear();

        config([
            'mobile.enabled' => true,
            'mobile.merchant_api_enabled' => true,
        ]);

        Currency::updateOrCreate(['code' => 'ILS'], ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]);

        $this->user = User::factory()->create([
            'password' => Hash::make('secret-password-123'),
            'locale' => 'ar',
        ]);

        $this->company = app(CreateCompanyAction::class)->execute($this->user, [
            'name_ar' => 'شركة المشتريات والتوريد',
            'name_en' => 'Purchasing & Supply Co',
            'base_currency_code' => 'ILS',
        ]);

        $this->actingAs($this->user);
        app(CompanyContext::class)->setCompany($this->company, $this->user);
        setPermissionsTeamId($this->company->id);
        $this->user->unsetRelation('roles')->unsetRelation('permissions');

        $this->warehouse = Warehouse::where('company_id', $this->company->id)->firstOrFail();

        $pieceUnit = Unit::where('code', 'piece')->first();
        if ($pieceUnit === null) {
            $pieceUnit = Unit::create([
                'company_id' => $this->company->id,
                'code' => 'PCS',
                'name_ar' => 'قطعة',
                'allows_fraction' => false,
                'decimal_places' => 0,
                'active' => true,
            ]);
        }
        $this->unit = $pieceUnit;

        $this->product = app(ProductCatalogService::class)->createProduct($this->company, [
            'name_ar' => 'منتج تجريبي',
            'name_en' => 'Test Product',
            'sku' => 'SKU-TEST-1',
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => false,
            'default_sale_price_base' => '20.000000',
            'default_purchase_cost_base' => '10.000000',
            'base_unit_id' => $this->unit->id,
        ], $this->user->id);

        $this->vendor = app(VendorCatalogService::class)->save($this->company, $this->user, [
            'name_ar' => 'مورد رئيسي',
            'name_en' => 'Main Vendor',
            'default_currency_code' => 'ILS',
        ]);

        CompanyPurchaseSetting::updateOrCreate(
            ['company_id' => $this->company->id],
            ['default_receiving_warehouse_id' => $this->warehouse->id]
        );

        $this->deviceId = (string) Str::uuid();
        $this->device = MobileDevice::create([
            'device_id' => $this->deviceId,
            'device_name' => 'QA Physical Device',
            'user_id' => $this->user->id,
        ]);

        $this->token = 'st_m_'.bin2hex(random_bytes(32));
        $this->accessToken = MobileAccessToken::create([
            'token_hash' => hash('sha256', $this->token),
            'device_id' => $this->deviceId,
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
    private function authHeaders(string $idempotencyKey): array
    {
        return [
            'Authorization' => 'Bearer '.$this->token,
            'Idempotency-Key' => $idempotencyKey,
            'Accept' => 'application/json',
        ];
    }

    private function bindContext(): void
    {
        $this->actingAs($this->user);
        app(CompanyContext::class)->setCompany($this->company, $this->user);
        setPermissionsTeamId($this->company->id);
    }

    private function getStock(Warehouse $wh, Product $prod): string
    {
        $this->bindContext();
        $bal = InventoryBalance::where('company_id', $this->company->id)
            ->where('warehouse_id', $wh->id)
            ->where('product_id', $prod->id)
            ->value('quantity_base');

        return (string) ($bal ?? '0.000000');
    }

    public function test_purchase_view_alone_cannot_preview_return_costs(): void
    {
        $this->bindContext();
        $this->user->syncRoles([]);
        $this->user->syncPermissions(['purchasing.purchase.view', 'purchasing.return.view']);
        $this->assertFalse($this->user->hasPermissionTo('purchasing.cost.view'));
        app(CompanyContext::class)->clear();
        $this->withHeaders($this->authHeaders('restricted'))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/returns/preview", [])
            ->assertForbidden()->assertDontSee('unit_cost_ils')->assertDontSee('total_debit_ils');
    }

    public function test_direct_draft_has_no_receipt_or_commercial_return(): void
    {
        $this->bindContext();
        $draft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->user, [
            'vendor_id' => $this->vendor->id, 'warehouse_id' => $this->warehouse->id,
            'currency_code' => 'ILS', 'exchange_rate' => '1', 'purchase_date' => today()->toDateString(),
            'lines' => [[
                'product_id' => $this->product->id,
                'product_unit_id' => ProductUnit::where('product_id', $this->product->id)->firstOrFail()->id,
                'quantity' => '3', 'unit_cost' => '12', 'discount_type' => 'none', 'discount_value' => '0',
            ]],
        ]);
        $line = $draft->lines()->firstOrFail();
        app(CompanyContext::class)->clear();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/purchases";
        $this->withHeaders($this->authHeaders('list'))->getJson($url)->assertOk()->assertJsonPath('data.0.is_received', false);
        $this->withHeaders($this->authHeaders('detail'))->getJson("$url/{$draft->public_id}")->assertOk()
            ->assertJsonPath('receiving_status', 'pending')->assertJsonPath('lines.0.previously_received_quantity', '0.000000');
        $this->withHeaders($this->authHeaders('preview'))->postJson("$url/returns/preview", [
            'purchase_id' => $draft->public_id,
            'lines' => [['purchase_line_id' => $line->public_id, 'quantity' => '1']],
        ])->assertUnprocessable();
    }

    public function test_receipt_uses_original_pack_size_even_after_catalog_change(): void
    {
        $this->bindContext();
        $transit = app(EnsureCompanyInTransitWarehouseAction::class)->execute($this->company, $this->user);
        $unit = Unit::create(['company_id' => $this->company->id, 'code' => 'PACK6', 'name_ar' => 'عبوة', 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true]);
        $pack = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->product->id, 'unit_id' => $unit->id, 'conversion_to_base' => '6', 'is_base' => false, 'active' => true]);
        $draft = app(CreatePurchaseDraftAction::class)->execute($this->company, $this->user, [
            'vendor_id' => $this->vendor->id, 'warehouse_id' => $transit->id, 'currency_code' => 'ILS', 'exchange_rate' => '1', 'purchase_date' => today()->toDateString(),
            'lines' => [['product_id' => $this->product->id, 'product_unit_id' => $pack->id, 'quantity' => '3', 'unit_cost' => '12', 'discount_type' => 'none', 'discount_value' => '0']],
        ]);
        $draft->is_staged = true;
        $draft->save();
        $purchase = app(PostPurchaseAction::class)->execute($draft, $this->user);
        $line = $purchase->lines()->firstOrFail();
        DB::table('product_units')->where('id', $pack->id)->update(['conversion_to_base' => '4']);
        app(CompanyContext::class)->clear();
        foreach (['0.0000001', '1e0', true, '0.5'] as $i => $invalid) {
            $this->withHeaders($this->authHeaders('invalid-'.$i))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/{$purchase->public_id}/grn", [
                'destination_warehouse_id' => $this->warehouse->public_id,
                'lines' => [['purchase_line_id' => $line->public_id, 'quantity' => $invalid]],
            ])->assertUnprocessable();
        }
        foreach (['not-a-date', '2026-02-30', '2000-01-01'] as $i => $date) {
            $this->withHeaders($this->authHeaders('bad-date-'.$i))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/{$purchase->public_id}/grn", [
                'destination_warehouse_id' => $this->warehouse->public_id,
                'receipt_date' => $date,
                'lines' => [['purchase_line_id' => $line->public_id, 'quantity' => '1']],
            ])->assertUnprocessable();
        }
        $this->withHeaders($this->authHeaders('pack'))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/{$purchase->public_id}/grn", [
            'destination_warehouse_id' => $this->warehouse->public_id,
            'lines' => [['purchase_line_id' => $line->public_id, 'quantity' => '2']],
        ])->assertCreated()->assertJsonPath('lines.0.received_now', '12.000000');
        $this->withHeaders($this->authHeaders('pack-detail'))
            ->getJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/{$purchase->public_id}")
            ->assertOk()->assertJsonPath('lines.0.ordered_quantity', '3.000000')
            ->assertJsonPath('lines.0.previously_received_quantity', '2.000000')
            ->assertJsonPath('lines.0.remaining_quantity', '1.000000')
            ->assertJsonPath('lines.0.total_cost_ils', '36.00');
        // All three packs remain commercially returnable even though only two arrived.
        $this->withHeaders($this->authHeaders('preview'))->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/returns/preview", [
            'purchase_id' => $purchase->public_id,
            'lines' => [['purchase_line_id' => $line->public_id, 'quantity' => '3']],
        ])->assertOk()->assertJsonPath('total_debit_ils', '36.00');
        $this->assertDatabaseCount('purchase_returns', 0);
        $this->assertSame('12.000000', $this->getStock($this->warehouse, $this->product));
        $this->assertSame('6.000000', $this->getStock($transit, $this->product));
    }

    public function test_lot_selection_requires_unique_matching_snapshot(): void
    {
        $this->bindContext();

        $expUnit = Unit::firstOrCreate([
            'company_id' => $this->company->id,
            'code' => 'BOX',
        ], [
            'name_ar' => 'صندوق',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);

        $expProduct = Product::create([
            'company_id' => $this->company->id,
            'sku' => 'EXPIRY-ZERO-COST',
            'name_ar' => 'منتج بصلاحية وتكلفة صفرية',
            'base_unit_id' => $expUnit->id,
            'product_type' => Product::TYPE_STOCK,
            'track_stock' => true,
            'track_expiry' => true,
            'default_sale_price_base' => '50.000000',
            'default_purchase_cost_base' => '0.000000',
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $expProduct->id,
            'unit_id' => $expUnit->id,
            'conversion_to_base' => '1.000000',
            'is_base' => true,
            'is_default_sale' => true,
            'is_default_purchase' => true,
            'default_sale_price_base' => '50.000000',
            'active' => true,
        ]);

        app(CompanyContext::class)->clear();

        // Post staged purchase with expiry lot
        $postResponse = $this->withHeaders($this->authHeaders('post-purchase-exp-zero'))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases", [
                'supplier_id' => $this->vendor->public_id,
                'bill_number' => 'BILL-EXP-ZERO',
                'lines' => [
                    [
                        'product_id' => $expProduct->public_id,
                        'quantity' => '25',
                        'unit_cost_ils' => '2.00',
                        'lots' => [
                            [
                                'lot_number' => 'LOT-EXP-2026',
                                'expiry_date' => '2027-12-31',
                                'quantity' => '10',
                            ],
                            ['lot_number' => 'SECOND', 'expiry_date' => '2028-01-01', 'quantity' => '15'],
                        ],
                    ],
                ],
            ]);

        $postResponse->assertStatus(201);
        $purchasePublicId = $postResponse->json('id');
        $this->bindContext();
        $purchase = Purchase::where('public_id', $purchasePublicId)->firstOrFail();
        $line = $purchase->lines()->firstOrFail();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/purchases/{$purchasePublicId}/grn";
        $entry = ['purchase_line_id' => $line->public_id, 'quantity' => '1'];
        foreach ([[], ['lot_number' => 'UNKNOWN'], ['lot_number' => 'SECOND', 'expiry_date' => '2027-12-31'], ['lot_number' => false]] as $i => $selector) {
            $this->withHeaders($this->authHeaders('bad-'.$i))->postJson($url, ['destination_warehouse_id' => $this->warehouse->public_id, 'lines' => [$entry + $selector]])->assertUnprocessable();
        }
        $six = ['quantity' => '6', 'lot_number' => 'SECOND'] + $entry;
        $this->withHeaders($this->authHeaders('split'))->postJson($url, ['destination_warehouse_id' => $this->warehouse->public_id, 'lines' => [$six, $six, $six]])->assertUnprocessable()->assertJsonFragment(['code' => 'OVER_RECEIPT_LIMIT_EXCEEDED']);
        $this->assertDatabaseCount('goods_receipt_notes', 0);
        $this->withHeaders($this->authHeaders('unique'))->postJson($url, ['destination_warehouse_id' => $this->warehouse->public_id, 'lines' => [['expiry_date' => '2028-01-01'] + $entry]])->assertCreated();
        $this->bindContext();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', 'transit')
            ->assertSeeHtml('wire:model.live.change="lines.0.allocations.0.quantity"')
            ->set('lines.0.return_quantity', '3');
        $field = 'lines.0.allocations.0.quantity';
        $form->set($field, '3')->assertSet('returnTotal', '6.000000')
            ->set($field, '19')->assertSet('returnTotal', null)
            ->call('saveDraft')->assertHasErrors($field)
            ->set($field, '2')->assertSet('returnTotal', null)
            ->set($field, '3')->assertHasNoErrors()->assertSet('returnTotal', '6.000000');
        $this->bindContext();
        $lot = $line->lots()->where('lot_number', 'SECOND')->firstOrFail();
        $this->assertDatabaseHas('goods_receipt_note_lines', ['lot_id' => $lot->created_inventory_lot_id]);
        $draft = app(CreatePurchaseReturnDraftAction::class)->execute($this->company, $this->user, [
            'purchase_id' => $purchase->id,
            'reason' => 'Transit damage',
            'lines' => [[
                'purchase_line_id' => $line->id,
                'quantity' => '4',
                'allocations' => [[
                    'purchase_line_lot_id' => $lot->id,
                    'original_stock_movement_id' => $lot->stock_movement_id,
                    'quantity' => '4',
                ]],
            ]],
        ]);
        app(PostPurchaseReturnAction::class)->execute($draft, $this->user);
        app(CompanyContext::class)->clear();
        // SECOND has 15 ordered, one received and four directly returned.
        $this->withHeaders($this->authHeaders('excess'))->postJson($url, [
            'destination_warehouse_id' => $this->warehouse->public_id,
            'lines' => [['quantity' => '11', 'lot_number' => 'SECOND'] + $entry],
        ])->assertUnprocessable()->assertJsonFragment(['code' => 'OVER_RECEIPT_LIMIT_EXCEEDED']);
        $this->withHeaders($this->authHeaders('remaining'))->postJson($url, [
            'destination_warehouse_id' => $this->warehouse->public_id,
            'lines' => [['quantity' => 10, 'lot_number' => 'SECOND'] + $entry],
        ])->assertCreated()->assertJsonPath('lines.0.remaining_quantity', '10.000000');
    }

    public function test_list_and_detail_agree_after_direct_return(): void
    {
        // 1. Create staged purchase of 100 units
        $postResponse = $this->withHeaders($this->authHeaders('post-purchase-return-math'))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases", [
                'supplier_id' => $this->vendor->public_id,
                'bill_number' => 'BILL-RETURN-MATH',
                'lines' => [
                    ['product_id' => $this->product->public_id, 'quantity' => '100', 'unit_cost_ils' => '10.00'],
                ],
            ]);
        $purchasePublicId = $postResponse->json('id');
        $this->bindContext();
        $purchase = Purchase::where('public_id', $purchasePublicId)->firstOrFail();
        $line = $purchase->lines()->firstOrFail();
        $transitWh = Warehouse::where('company_id', $this->company->id)->where('is_transit', true)->firstOrFail();

        $preReturnResponse = $this->withHeaders($this->authHeaders('pre-receipt-ret-1'))
            ->postJson("/api/mobile/v1/companies/{$this->company->public_id}/purchases/returns", [
                'purchase_id' => $purchasePublicId,
                'warehouse_id' => $transitWh->public_id,
                'reason' => 'Vendor recalled defective items before store delivery',
                'lines' => [
                    ['purchase_line_id' => $line->public_id, 'quantity' => '100'],
                ],
            ]);
        $preReturnResponse->assertCreated();
        $url = "/api/mobile/v1/companies/{$this->company->public_id}/purchases";
        $this->withHeaders($this->authHeaders('detail'))->getJson("$url/$purchasePublicId")->assertOk()->assertJsonPath('receiving_status', 'received');
        $this->withHeaders($this->authHeaders('list'))->getJson($url)->assertOk()->assertJsonPath('data.0.is_received', true);
    }
}
