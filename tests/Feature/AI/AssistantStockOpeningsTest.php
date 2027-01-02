<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStockOpeningsTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
    use RefreshDatabase;

    private Warehouse $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        $this->tenant();
        $this->shop = Warehouse::create(['company_id' => $this->company->id, 'code' => 'SHOP',
            'name_ar' => 'المحل', 'name_en' => 'Shop', 'active' => true, 'created_by' => $this->owner->id]);
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
            'assistant_platform.corrections_enabled' => false, 'assistant_platform.stock_openings_enabled' => true]);
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @param array<string,mixed> $fields */
    private function opening(array $fields = []): TestResponse
    {
        return $this->review('stock_openings', 'stock.opening', $fields + [
            'product' => 'ST-302', 'warehouse' => $this->shop->code, 'unit_code' => 'test-notebook',
            'quantity' => '2', 'lot_number' => null, 'expiry_date' => null,
            'unit_cost_base' => '3.25', 'reason' => 'First physical count',
        ]);
    }

    public function test_first_count_posts_exact_inventory_and_opening_equity_only_once(): void
    {
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '5']);
        $this->api('stock_openings/capabilities', ['stock_opening_version' => 1])->assertOk()->assertJsonPath('actions', ['stock.opening']);
        $this->api('corrections/capabilities', ['correction_version' => 1])->assertNotFound();
        $other = $this->opening()->assertOk()->json();
        $review = $this->opening(['unit_code' => 'test-box'])->assertOk()->assertJsonPath('terms.quantity_base', '10.000000')
            ->assertJsonPath('terms.warehouse_after', '10.000000')->assertJsonMissingPath('private')->json();
        $event = $this->event($review, 'stock_openings');
        $this->lookup($event, 'stock_openings')->assertOk()->assertJsonPath('state', 'known_absent');
        $key = 'assistant-record:'.$event['request_key'];
        $receipt = $this->api('stock_openings/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertDontSee('unit_cost_base')->json();
        $this->api('stock_openings/confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->api('stock_openings/confirm', $this->event($other, 'stock_openings'))->assertConflict();
        $this->opening()->assertUnprocessable();

        $movement = DB::table('stock_movements')->where('warehouse_id', $this->shop->id)->sole();
        self::assertSame($key.':inv', $movement->idempotency_key);
        self::assertSame('opening_stock', $movement->source_type);
        self::assertSame($receipt['record']['id'], $movement->public_id);
        self::assertSame('10.000000', $movement->quantity_delta_base);
        self::assertSame('32.500000', $movement->value_delta_base);
        $batch = DB::table('posting_batches')->where('idempotency_key', $key.':gl')->sole();
        self::assertSame('opening_stock', $batch->source_type);
        self::assertSame($movement->id, $batch->source_id);
        $lines = DB::table('posting_lines as l')->join('ledger_accounts as a', 'a.id', '=', 'l.ledger_account_id')
            ->where('l.posting_batch_id', $batch->id)->orderBy('l.line_number')->get(['a.system_key', 'l.debit_base', 'l.credit_base']);
        self::assertSame(['inventory', 'opening_balance_equity'], $lines->pluck('system_key')->all());
        self::assertSame(['32.500000', '0.000000'], $lines->pluck('debit_base')->all());
        self::assertSame(['0.000000', '32.500000'], $lines->pluck('credit_base')->all());
        $this->tenant();
        self::assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        self::assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        config(['assistant_platform.inventory_enabled' => false]);
        $this->lookup($event, 'stock_openings')->assertOk()->assertExactJson($receipt);
        // A receipt cannot stand in for missing canonical inventory evidence.
        DB::table('inventory_operations')->where('idempotency_key', $key.':inv')->update(['request_hash' => str_repeat('0', 64)]);
        $this->lookup($event, 'stock_openings')->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_tiny_positive_cost_records_only_stock_when_the_value_rounds_to_zero(): void
    {
        DB::table('units')->where('id', $this->products[1]->base_unit_id)
            ->update(['allows_fraction' => true, 'decimal_places' => 6]);
        $this->opening(['quantity' => '9999999999999', 'unit_cost_base' => '100.00'])->assertUnprocessable();
        $review = $this->opening(['quantity' => '0.000001', 'unit_cost_base' => '0.49'])
            ->assertOk()->assertJsonPath('terms.quantity_base', '0.000001')->json();
        $before = DB::table('posting_batches')->count();
        $this->api('stock_openings/confirm', $this->event($review, 'stock_openings'))->assertOk();
        $this->assertDatabaseCount('posting_batches', $before);
        $this->assertDatabaseHas('stock_movements', ['warehouse_id' => $this->shop->id,
            'quantity_delta_base' => '0.000001', 'value_delta_base' => '0.000000']);
    }

    public function test_tracked_opening_requires_a_new_dated_lot_and_explicit_zero_posts_no_empty_journal(): void
    {
        $unit = $this->products[1]->base_unit_id;
        $product = Product::create(['company_id' => $this->company->id, 'sku' => 'LOT', 'name_ar' => 'صنف',
            'name_en' => 'Tracked', 'product_type' => 'stock', 'base_unit_id' => $unit, 'track_stock' => true,
            'track_expiry' => true, 'active' => true, 'created_by' => $this->owner->id]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
            'unit_id' => $unit, 'is_base' => true, 'conversion_to_base' => '1']);
        $day = now($this->company->timezone);
        $fields = ['product' => 'LOT', 'lot_number' => '00007', 'expiry_date' => $day->toDateString(), 'unit_cost_base' => '0.00'];
        $this->opening(['expiry_date' => null] + $fields)->assertUnprocessable();
        $this->opening(['expiry_date' => $day->copy()->subDay()->toDateString()] + $fields)->assertUnprocessable();
        $review = $this->opening($fields)->assertOk()->assertJsonPath('terms.lot.id', null)
            ->assertJsonPath('terms.lot_after', '2.000000')->json();
        $event = $this->event($review, 'stock_openings');
        $before = DB::table('posting_batches')->count();
        $receipt = $this->api('stock_openings/confirm', $event)->assertOk()->json();
        $this->assertDatabaseCount('posting_batches', $before);
        $this->assertDatabaseHas('inventory_lots', ['product_id' => $product->id, 'lot_number' => '00007',
            'source_type' => 'opening_stock', 'expiry_date' => $fields['expiry_date']]);
        $this->opening(['warehouse' => $this->warehouse->code] + $fields)->assertUnprocessable();
        $this->lookup($event, 'stock_openings')->assertOk()->assertExactJson($receipt);
        $this->tenant();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $this->lookup($event, 'stock_openings')->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_opening_cannot_substitute_an_adjustment_or_lose_cost_authority(): void
    {
        $this->opening(['warehouse' => $this->warehouse->code])->assertUnprocessable();
        $this->opening(['unit_cost_base' => null])->assertUnprocessable();
        $this->opening(['unit_cost_base' => '0.001'])->assertUnprocessable();
        $review = $this->opening()->assertOk()->json();
        $event = $this->event($review, 'stock_openings');
        $this->tenant();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $this->api('stock_openings/capabilities', ['stock_opening_version' => 1])->assertOk()->assertJsonPath('actions', []);
        $this->api('stock_openings/confirm', $event)->assertForbidden();
        $this->assertDatabaseMissing('stock_movements', ['warehouse_id' => $this->shop->id]);
        config(['assistant_platform.inventory_enabled' => false, 'assistant_platform.corrections_enabled' => true]);
        $this->api('stock_openings/capabilities', ['stock_opening_version' => 1])->assertNotFound();
    }

    public function test_revoking_new_work_still_allows_withdrawal_and_status_after_an_edit(): void
    {
        $original = $this->opening()->assertOk()->json();
        $form = ['quantity' => '3'] + $original['terms']['form'];
        $edited = $this->api('stock_openings/revise', ['stock_opening_version' => 1, 'request_key' => (string) Str::uuid(),
            'action' => 'stock.opening', 'form' => $form] + Arr::only($original, ['operation_ref', 'review_ref', 'revision']))
            ->assertOk()->assertJsonPath('terms.quantity_base', '3.000000')->json();
        $this->api('stock_openings/confirm', $this->event($original, 'stock_openings'))->assertConflict();
        config(['assistant_platform.stock_openings_enabled' => false]);
        $this->api('stock_openings/cancel', ['stock_opening_version' => 1, 'request_key' => (string) Str::uuid()]
            + Arr::only($edited, ['operation_ref', 'review_ref', 'revision']))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->lookup($this->event($edited, 'stock_openings'), 'stock_openings')->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseMissing('stock_movements', ['warehouse_id' => $this->shop->id]);
    }
}
