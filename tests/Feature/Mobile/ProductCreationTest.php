<?php

declare(strict_types=1);

namespace Tests\Feature\Mobile;

use App\Actions\Company\CreateCompanyAction;
use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\MoneyAccount;
use App\Models\NativeCommandReceipt;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Mobile\Receipt\NativeCommandReceiptManager;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ProductCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $company;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.enabled' => true, 'mobile.merchant_api_enabled' => true]);
        Currency::updateOrCreate(['code' => 'ILS'], ['name' => 'Shekel', 'symbol' => 'ILS', 'minor_units' => 2, 'active' => true]);
        $this->owner = User::factory()->create();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'متجر', 'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->url = "/api/mobile/v1/companies/{$this->company->public_id}/products";
        $this->useDevice($this->owner);
    }

    private function useDevice(User $actor, ?Company $company = null): void
    {
        $device = (string) Str::uuid();
        $token = 'st_m_'.bin2hex(random_bytes(32));
        MobileDevice::create(['device_id' => $device, 'device_name' => 'Phone', 'user_id' => $actor->id]);
        MobileAccessToken::create([
            'token_hash' => hash('sha256', $token), 'device_id' => $device, 'user_id' => $actor->id,
            'company_id' => ($company ?? $this->company)->id, 'password_epoch' => $actor->refresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour(),
        ]);
        $this->withToken($token);
    }

    public function test_android_can_create_with_a_real_bootstrap_unit_and_read_the_result_in_the_catalog(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'نقدي', 'status' => 'active', 'created_by' => $this->owner->id]);
        CompanyMobileSetting::updateOrCreate(['company_id' => $this->company->id], [
            'walk_in_customer_id' => $customer->id,
            'approved_cash_account_id' => MoneyAccount::where('account_type', MoneyAccount::TYPE_CASH)->where('currency_code', 'ILS')->firstOrFail()->id,
            'default_warehouse_id' => Warehouse::where('is_default', true)->firstOrFail()->id,
        ]);
        $unit = Unit::where('active', true)->orderBy('id')->skip(1)->firstOrFail();
        $id = $this->getJson("/api/mobile/v1/companies/{$this->company->public_id}/bootstrap")
            ->assertOk()->assertJsonPath('units.1.id', $unit->public_id)->json('units.1.id');
        $key = (string) Str::uuid();
        $body = ['name_ar' => 'قهوة', 'name_en' => '', 'barcode' => '001234', 'price_ils' => '19.90', 'cost_ils' => '8.75', 'base_unit_id' => $id];
        $created = $this->postJson($this->url, $body, ['Idempotency-Key' => $key])
            ->assertCreated()->assertHeader('Idempotency-Key', $key);
        $this->assertTrue(Str::isUlid($created->json('id')));
        $this->assertNotEmpty($created->json('sku'));
        $created->assertExactJson([
            'id' => $created->json('id'), 'name' => 'قهوة', 'sku' => $created->json('sku'),
            'price_ils' => '19.90', 'stock_count' => '0.0000',
        ]);
        $receipt = NativeCommandReceipt::where('idempotency_key', $key)->sole();
        $this->assertSame('product_create', $receipt->command_type);
        $this->assertSame($created->json('id'), $receipt->entity_public_id);
        $created->assertExactJson($receipt->response_snapshot);
        $this->assertDatabaseHas('products', [
            'id' => $receipt->entity_id, 'public_id' => $created->json('id'), 'company_id' => $this->company->id,
            'created_by' => $this->owner->id, 'base_unit_id' => $unit->id, 'name_ar' => 'قهوة', 'name_en' => null,
            'default_sale_price_base' => '19.900000', 'default_purchase_cost_base' => '8.750000',
        ]);
        $this->assertDatabaseHas('product_units', [
            'product_id' => $receipt->entity_id, 'unit_id' => $unit->id, 'conversion_to_base' => '1.000000',
            'is_base' => true, 'is_default_sale' => true, 'is_default_purchase' => true, 'active' => true,
        ]);
        $this->assertDatabaseHas('product_barcodes', [
            'product_id' => $receipt->entity_id, 'unit_id' => $unit->id, 'barcode' => '001234', 'is_primary' => true, 'type' => 'CODE128',
        ]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('products.0.id', $created->json('id'))
            ->assertJsonPath('products.0.sku', $created->json('sku'))->assertJsonPath('products.0.default_unit.unit_id', $id)
            ->assertJsonPath('products.0.barcode', '001234')->assertJsonPath('products.0.unit_price', '19.900000')
            ->assertDontSee('8.75');
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('posting_batches', 0);
    }

    public function test_equivalent_legacy_command_replays_original_snapshot_and_changed_intent_conflicts(): void
    {
        $first = Unit::where('active', true)->orderBy('id')->firstOrFail();
        $headers = ['Idempotency-Key' => 'retry-create'];
        $original = $this->postJson($this->url, [
            'name' => ' شاي ', 'sku' => 'TEA', 'barcode' => '', 'default_sale_price_base' => '12.500000', 'default_purchase_cost_base' => '0.000000',
        ], ['X-Idempotency-Key' => 'retry-create'])->assertCreated()->assertJsonPath('sku', 'TEA')->assertJsonPath('price_ils', '12.50');
        $this->assertDatabaseHas('products', [
            'name_ar' => 'شاي', 'name_en' => null, 'base_unit_id' => $first->id, 'default_purchase_cost_base' => '0.000000',
        ]);
        $editUrl = $this->url.'/'.$original->json('id');
        $edit = [
            'catalog_edit' => ['unit_id' => $first->public_id, 'name_ar' => ['previous' => 'شاي', 'value' => 'شاي أخضر']],
        ];
        $this->putJson($editUrl, $edit, $headers)->assertConflict()->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');
        $this->putJson($editUrl, $edit, ['Idempotency-Key' => 'later-edit'])->assertOk();
        $retry = ['cost_ils' => '0', 'price_ils' => '12.5', 'sku' => 'TEA', 'name_ar' => 'شاي'];
        $this->postJson($this->url, $retry, $headers)->assertOk()->assertHeader('X-Idempotent-Replay', 'true')
            ->assertExactJson($original->json());
        foreach (['name_ar' => 'آخر', 'sku' => 'OTHER', 'barcode' => '001', 'price_ils' => '12.51', 'cost_ils' => '0.01', 'base_unit_id' => $first->public_id] as $field => $value) {
            $this->postJson($this->url, [$field => $value] + $retry, $headers)
                ->assertConflict()->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_CONFLICT');
        }
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_barcodes', 0);
        $this->assertDatabaseHas('products', ['sku' => 'TEA', 'name_ar' => 'شاي أخضر']);
    }

    public function test_a_key_is_scoped_to_the_authorized_company(): void
    {
        $body = ['name_en' => 'Rice', 'sku' => 'RICE', 'price_ils' => '99999999999999.99'];
        $headers = ['Idempotency-Key' => 'shared-key'];
        $original = $this->postJson($this->url, $body, $headers)->assertCreated()->assertJsonPath('price_ils', '99999999999999.99');
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'متجر آخر', 'base_currency_code' => 'ILS']);
        $url = "/api/mobile/v1/companies/{$other->public_id}/products";
        $this->postJson($url, $body, $headers)->assertForbidden();
        $this->useDevice($this->owner, $other);
        $second = $this->postJson($url, $body, $headers)->assertCreated();
        $this->assertNotSame($original->json('id'), $second->json('id'));
        $this->assertDatabaseHas('products', ['company_id' => $other->id, 'public_id' => $second->json('id')]);
        $this->assertDatabaseCount('native_command_receipts', 2);
    }

    public function test_replay_requires_the_same_actor_and_device_and_current_product_and_cost_grants(): void
    {
        $staff = User::factory()->create();
        $staff->companies()->attach($this->company->id, ['status' => 'active', 'is_owner' => false]);
        $staff->givePermissionTo(['inventory.product.manage', 'inventory.cost.view']);
        $this->useDevice($staff);
        $body = ['name_en' => 'Coffee', 'cost_ils' => '0.00'];
        $key = ['Idempotency-Key' => 'cost'];
        $this->postJson($this->url, $body, $key)->assertCreated()->assertJsonMissingPath('cost_ils');
        app(CompanyContext::class)->setCompany($this->company, $staff);
        $staff->revokePermissionTo('inventory.cost.view');
        $this->postJson($this->url, $body, $key)->assertForbidden();
        foreach (['cost_ils', 'default_purchase_cost_base'] as $field) {
            $this->postJson($this->url, ['name_en' => 'Tea', $field => '0'], ['Idempotency-Key' => $field])->assertForbidden();
        }
        $plain = ['name_en' => 'Tea', 'price_ils' => '0.00'];
        $this->postJson($this->url, $plain, ['Idempotency-Key' => 'plain'])->assertCreated()->assertJsonPath('price_ils', '0.00');
        $this->assertDatabaseHas('products', ['name_en' => 'Tea', 'name_ar' => null, 'default_purchase_cost_base' => null]);
        app(CompanyContext::class)->setCompany($this->company, $staff);
        $staff->revokePermissionTo('inventory.product.manage');
        $this->postJson($this->url, $plain, ['Idempotency-Key' => 'plain'])->assertForbidden();
        $this->postJson($this->url, $plain, ['Idempotency-Key' => 'new'])->assertForbidden();
        $this->useDevice($this->owner);
        $this->postJson($this->url, $body, $key)->assertForbidden();
        app(CompanyContext::class)->setCompany($this->company, $staff);
        $staff->givePermissionTo(['inventory.product.manage', 'inventory.cost.view']);
        $this->useDevice($staff);
        $this->postJson($this->url, $body, $key)->assertForbidden();
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('native_command_receipts', 2);
    }

    public function test_a_supplied_unit_must_be_an_active_local_public_id_and_never_falls_back(): void
    {
        $inactive = Unit::firstOrFail();
        $inactive->update(['active' => false]);
        $other = Company::factory()->create();
        $foreign = CompanyScope::executeWithoutScope(fn () => Unit::create([
            'company_id' => $other->id, 'code' => 'PCS', 'name_ar' => 'قطعة', 'active' => true,
        ]));
        $active = Unit::where('active', true)->firstOrFail();
        $headers = ['Idempotency-Key' => 'unit'];
        foreach ([$inactive->public_id, $foreign->public_id, (string) Str::ulid(), $active->id, (string) $active->id, strtolower($active->public_id), '', null, []] as $id) {
            $this->postJson($this->url, ['name' => 'Item', 'base_unit_id' => $id], $headers)
                ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonStructure(['error' => ['details' => ['base_unit_id']]])->assertDontSee($foreign->public_id);
        }
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('native_command_receipts', 0);
        $this->postJson($this->url, ['name' => 'Item', 'base_unit_id' => $active->public_id], $headers)->assertCreated();
    }

    public function test_rejects_ambiguous_unsupported_and_inexact_input_before_writing_anything(): void
    {
        $body = ['name_en' => 'Rice'];
        $this->postJson($this->url, $body)->assertUnprocessable()->assertJsonPath('error.code', 'MISSING_IDEMPOTENCY_KEY');
        $this->postJson($this->url, $body, ['Idempotency-Key' => str_repeat('x', 129)])->assertUnprocessable();
        $headers = ['Idempotency-Key' => 'validate'];
        $server = $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']);
        $this->call('POST', $this->url, server: $server, content: '{"name":"Rice","price_ils":"1","price_ils":"2"}')
            ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');
        foreach (['price_ils', 'cost_ils', 'default_sale_price_base', 'default_purchase_cost_base'] as $field) {
            foreach (['1.001', '-1', '1e2', '100000000000000.00', 'free', true, [], 1, 1.25] as $bad) {
                $this->postJson($this->url, [$field => $bad] + $body, $headers)
                    ->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED')->assertDontSee('SQLSTATE');
            }
        }
        foreach ([
            ['name_en' => '  '], ['name_en' => []], ['name_ar' => str_repeat('x', 256)], ['barcode' => str_repeat('1', 129)],
            ['sku' => str_repeat('x', 129)], ['name_ar' => 'A', 'name' => 'B'], ['public_id' => (string) Str::ulid()],
            ['company_id' => 1], ['created_by' => 1], ['stock_count' => '10'], ['active' => false],
            ['price_ils' => '1.000'], ['cost_ils' => '1.000'],
            ['price_ils' => '1.00', 'default_sale_price_base' => '2'], ['cost_ils' => '1', 'default_purchase_cost_base' => '2'],
        ] as $invalid) {
            $this->postJson($this->url, $invalid + $body, $headers)->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('native_command_receipts', 0);
    }

    public function test_duplicate_sku_or_barcode_is_actionable_and_leaves_no_partial_product_or_receipt(): void
    {
        $this->postJson($this->url, ['name' => 'First', 'sku' => 'ONE', 'barcode' => '001'], ['Idempotency-Key' => 'one'])->assertCreated();
        $headers = ['Idempotency-Key' => 'two'];
        foreach (['sku' => 'ONE', 'barcode' => '001'] as $field => $value) {
            $this->postJson($this->url, ['name' => 'Second', $field => $value], $headers)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['details' => [$field]]])
                ->assertDontSee('SQLSTATE')->assertDontSee('Duplicate entry')->assertDontSee($value);
        }
        foreach (['products', 'product_units', 'product_barcodes', 'native_command_receipts'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        $this->postJson($this->url, ['name' => 'Second', 'sku' => 'TWO', 'barcode' => '002'], $headers)->assertCreated();
    }

    public function test_receipt_failure_rolls_back_the_whole_create_and_the_same_key_can_retry(): void
    {
        $headers = ['Idempotency-Key' => 'rollback'];
        $body = ['name_en' => 'Tea', 'barcode' => '007'];
        NativeCommandReceiptManager::$failBeforeReceiptInsertForTesting = true;
        try {
            $this->postJson($this->url, $body, $headers)->assertStatus(500)->assertDontSee('Injected failure');
        } finally {
            NativeCommandReceiptManager::$failBeforeReceiptInsertForTesting = false;
        }
        foreach (['products', 'product_units', 'product_barcodes', 'native_command_receipts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->postJson($this->url, $body, $headers)->assertCreated()->assertJsonPath('price_ils', null);
    }
}
