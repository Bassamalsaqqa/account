<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Warehouse;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStockCorrectionsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Hebron')->setTime(23, 59, 50)->utc());
        $this->startWebAssistant();
        config(['assistant_platform.corrections_enabled' => true, 'assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,string|null> */
    private function form(): array
    {
        return ['product' => 'ST-302', 'warehouse' => $this->warehouse->code, 'expiry_date' => null,
            'unit_code' => 'test-notebook', 'quantity' => '2', 'lot_number' => null, 'reason' => 'Counted twice', 'unit_cost_base' => null];
    }

    /** @param array<string,mixed> $input */
    private function correction(string $verb, array $input = []): TestResponse
    {
        return $this->api('corrections/'.$verb, ['correction_version' => 1] + $input);
    }

    /**
     * @param  array<string,mixed>  $changes
     * @param  array<string,mixed>  $parent
     */
    private function reviewCorrection(string $action, array $changes = [], array $parent = []): TestResponse
    {
        return $this->correction($parent ? 'revise' : 'prepare', ['action' => $action,
            'request_key' => (string) Str::uuid(), 'form' => $changes + $this->form()]
            + Arr::only($parent, ['operation_ref', 'review_ref', 'revision']));
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function event(array $review): array
    {
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $input = ['protocol_version' => 1, 'correction_version' => 1,
            'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event): TestResponse
    {
        return $this->correction('status', ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    private function revoke(string $permission): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo($permission);
    }

    public function test_review_revise_post_and_recover_without_cost_access(): void
    {
        $this->revoke('inventory.cost.view');
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '5']);
        $this->correction('capabilities')->assertOk()->assertJsonPath('actions',
            ['stock.increase', 'stock.decrease', 'stock.damage', 'stock.dispose']);
        $this->reviewCorrection('stock.increase_priced', ['unit_cost_base' => '0.00'])->assertForbidden();
        $first = $this->reviewCorrection('stock.increase')->assertOk()->json();
        $this->reviewCorrection('stock.damage', [], $first)->assertConflict();
        $review = $this->reviewCorrection('stock.increase', ['unit_code' => 'test-box'], $first)->assertOk()
            ->assertJsonPath('terms.warehouse_after', '60.000000')->assertJsonPath('terms.quantity_base', '10.000000')
            ->assertJsonPath('terms.form.unit_cost_base', null)->assertJsonPath('terms.currency', 'ILS')
            ->assertJsonMissingPath('private')->assertDontSee('average_cost')->assertDontSee('value_delta')->json();
        self::assertEqualsCanonicalizing(['form', 'movement_date', 'product', 'warehouse', 'unit', 'base_unit',
            'conversion_to_base', 'quantity_base', 'warehouse_after', 'lot', 'lot_after', 'currency'], array_keys($review['terms']));
        $this->correction('confirm', $this->event($first))->assertConflict();
        $event = $this->event($review);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $receipt = $this->correction('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertDontSee('cost')->assertDontSee('batch')->json();
        $key = 'assistant-record:'.$event['request_key'];
        $movement = DB::table('stock_movements')->where('idempotency_key', $key.':inv')->sole();
        self::assertEquals(['id' => $movement->public_id, 'number' => null], $receipt['record']);
        self::assertSame('40.000000', $movement->value_delta_base);
        $batch = DB::table('posting_batches')->where('idempotency_key', $key.':gl')->sole();
        self::assertSame($movement->id, $batch->source_id);
        $this->postCorrection('stock.damage');
        DB::table('products')->where('id', $this->products[1]->id)->update(['sku' => 'RENAMED']);
        $this->revoke('inventory.stock.adjust');
        config(['assistant_platform.corrections_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->lookup($event)->assertOk()->assertExactJson($receipt);
        $this->correction('confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('assistant_delivery_intents', 2);
        DB::table('posting_lines')->where('posting_batch_id', $batch->id)->where('line_number', 2)
            ->update(['transaction_amount' => '39.999999']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->correction('confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->revoke('inventory.stock.view');
        $this->lookup($event)->assertForbidden();
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    private function postCorrection(string $action, array $changes = []): array
    {
        $event = $this->event($this->reviewCorrection($action, $changes)->assertOk()->json());
        $this->correction('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonPath('state', 'saved')->assertJsonMissingPath('private')->assertDontSee('unit_cost_base');

        return $event;
    }

    public function test_unpriced_increase_in_an_empty_shop_uses_the_company_average(): void
    {
        $shop = Warehouse::create(['company_id' => $this->company->id, 'code' => 'SHOP',
            'name_ar' => 'المحل', 'name_en' => 'Shop', 'active' => true, 'created_by' => $this->owner->id]);
        $this->revoke('inventory.cost.view');
        $review = $this->reviewCorrection('stock.increase', ['warehouse' => $shop->code])->assertOk()
            ->assertJsonPath('terms.warehouse_after', '2.000000')->assertDontSee('average_cost')->json();
        $event = $this->event($review);
        $this->correction('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseHas('stock_movements', ['warehouse_id' => $shop->id,
            'idempotency_key' => 'assistant-record:'.$event['request_key'].':inv',
            'unit_cost_base' => '4.000000', 'value_delta_base' => '8.000000', 'quantity_after_product_company' => '52.000000']);
        $this->lookup($event)->assertOk()->assertJsonMissingPath('terms');
    }

    public function test_zero_cost_and_full_depletion_use_the_exact_residual(): void
    {
        $zero = $this->postCorrection('stock.increase_priced', ['quantity' => '1', 'unit_cost_base' => '0.00']);
        $this->assertDatabaseMissing('posting_batches', ['idempotency_key' => 'assistant-record:'.$zero['request_key'].':gl']);
        $event = $this->postCorrection('stock.decrease', ['quantity' => '51']);
        $this->assertDatabaseHas('stock_movements', ['idempotency_key' => 'assistant-record:'.$event['request_key'].':inv',
            'unit_cost_base' => '3.921569', 'value_delta_base' => '-200.000000', 'average_cost_after' => '0.000000']);
        $this->reviewCorrection('stock.increase')->assertUnprocessable();
        $this->postCorrection('stock.increase_priced', ['unit_cost_base' => '0.00']);
        $this->postCorrection('stock.damage');
        $this->lookup($zero)->assertOk();
        $this->lookup($event)->assertOk();
        DB::table('stock_movements')->where('idempotency_key', 'assistant-record:'.$event['request_key'].':inv')
            ->update(['unit_cost_base' => '3.921568']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_form_is_closed_and_selections_are_exact(): void
    {
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        Warehouse::create(['company_id' => $other->id, 'code' => 'ELSEWHERE', 'name_ar' => 'آخر',
            'name_en' => 'Other', 'active' => true, 'created_by' => $this->owner->id]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->reviewCorrection('stock.increase', ['warehouse' => 'ELSEWHERE'])->assertUnprocessable();
        $this->correction('prepare', ['action' => 'stock.decrease', 'request_key' => (string) Str::uuid(),
            'form' => Arr::except($this->form(), 'expiry_date')])->assertUnprocessable();
        foreach ([['product' => 'st-302'], ['warehouse' => 'WH-TRANSIT'], ['unit_code' => 'test-box'],
            ['quantity' => '51'], ['quantity' => '0.5'], ['quantity' => '1.0000001'], ['quantity' => 2],
            ['lot_number' => 'A'], ['expiry_date' => '2031-01-01'], ['unit_cost_base' => '0.00'],
            ['reason' => ''], ['cost' => '0.00']] as $change) {
            $this->reviewCorrection('stock.decrease', $change)->assertUnprocessable()->assertJsonMissingPath('terms');
        }
        foreach ([null, 0, '01.00', '-0.01', '1.001', '1', '1.0'] as $cost) {
            $this->reviewCorrection('stock.increase_priced', ['unit_cost_base' => $cost])->assertUnprocessable();
        }
        $this->reviewCorrection('stock.dispose')->assertUnprocessable();
        DB::table('warehouses')->where('id', $this->warehouse->id)->update(['public_id' => $this->products[1]->public_id]);
        $this->reviewCorrection('stock.increase')->assertUnprocessable();
    }

    public function test_midnight_invalidates_approval_and_pending_work_can_be_cancelled_during_stop(): void
    {
        $review = $this->reviewCorrection('stock.damage')->assertOk()
            ->assertHeader('X-Assistant-Shop-Date', now($this->company->timezone)->toDateString())->json();
        $event = $this->event($review);
        $this->travel(20)->seconds();
        $this->reviewCorrection('stock.damage', ['quantity' => '1'], $review)->assertConflict();
        $this->correction('confirm', $event)->assertConflict();
        config(['assistant_platform.corrections_enabled' => false]);
        $this->correction('capabilities')->assertNotFound();
        $this->correction('cancel', ['request_key' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision']))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
    }

    public function test_price_permission_is_current_and_private_valuation_changes_invalidate_reviews(): void
    {
        $priced = $this->reviewCorrection('stock.increase_priced', ['unit_cost_base' => '3.50'])->assertOk()->json();
        $this->revoke('inventory.cost.view');
        $this->correction('confirm', $this->event($priced))->assertForbidden();
        $review = $this->reviewCorrection('stock.damage')->assertOk()->json();
        $state = DB::table('inventory_cost_states')->where('product_id', $this->products[1]->id);
        $state->update(['average_cost_base' => '5', 'inventory_value_base' => '250']);
        $this->correction('confirm', $this->event($review))->assertConflict();
        $state->update(['quantity_base' => '1']);
        $this->reviewCorrection('stock.damage')->assertUnprocessable();
    }

    public function test_priced_receipt_recovery_needs_only_stock_view_and_valid_command_hash(): void
    {
        $event = $this->postCorrection('stock.increase_priced', ['unit_cost_base' => '7.25']);
        $this->revoke('inventory.cost.view');
        $this->revoke('inventory.stock.adjust');
        $this->lookup($event)->assertOk()->assertDontSee('7.25')->assertDontSee('unit_cost_base');
        DB::table('inventory_operations')->where('idempotency_key', 'assistant-record:'.$event['request_key'].':inv')
            ->update(['request_hash' => str_repeat('0', 64)]);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_revision_cannot_adopt_competing_balances_or_new_conversion(): void
    {
        $mapping = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '5']);
        $review = $this->reviewCorrection('stock.damage', ['unit_code' => 'test-box'])->assertOk()->json();
        DB::table('product_units')->where('id', $mapping->id)->update(['conversion_to_base' => '6']);
        $this->reviewCorrection('stock.damage', ['unit_code' => 'test-box'], $review)->assertConflict();
        $review = $this->reviewCorrection('stock.damage')->assertOk()->json();
        $this->postCorrection('stock.decrease');
        $this->reviewCorrection('stock.damage', ['quantity' => '3'], $review)->assertConflict();
        $this->correction('confirm', $this->event($review))->assertConflict();
    }

    public function test_expired_lots_only_allow_disposal_and_new_lots_require_explicit_dates(): void
    {
        $unit = $this->products[1]->base_unit_id;
        $product = Product::create(['company_id' => $this->company->id, 'sku' => 'LOT', 'name_ar' => 'صنف',
            'name_en' => 'Tracked', 'product_type' => 'stock', 'base_unit_id' => $unit, 'track_stock' => true,
            'track_expiry' => true, 'active' => true, 'created_by' => $this->owner->id]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
            'unit_id' => $unit, 'is_base' => true, 'conversion_to_base' => '1']);
        $today = now($this->company->timezone);
        foreach (['OLD' => -1, 'NEW' => 30] as $number => $days) {
            app(PostOpeningStockAction::class)->execute($this->company, $product, $this->warehouse, Quantity::of(3),
                '4', $this->owner, (string) Str::ulid(), $unit, $number, $today->copy()->addDays($days)->toDateString(),
                $today->copy()->subDays(5)->toDateString());
        }
        $selection = ['product' => 'LOT', 'lot_number' => 'NEW'];
        $expired = ['lot_number' => 'OLD'] + $selection;
        $new = ['lot_number' => 'FRESH', 'expiry_date' => $today->toDateString()] + $selection;
        $this->reviewCorrection('stock.dispose', $selection)->assertUnprocessable();
        $this->reviewCorrection('stock.damage', $expired)->assertUnprocessable();
        $this->reviewCorrection('stock.increase', $expired)->assertUnprocessable();
        $this->reviewCorrection('stock.decrease', ['quantity' => '4'] + $selection)->assertUnprocessable();
        $this->reviewCorrection('stock.increase', ['lot_number' => 'new'] + $new)->assertUnprocessable();
        $this->reviewCorrection('stock.increase', ['expiry_date' => '2031-02-29'] + $new)->assertUnprocessable();
        $this->reviewCorrection('stock.increase', ['expiry_date' => $today->toDateString()] + $selection)->assertUnprocessable();
        $disposed = $this->postCorrection('stock.dispose', $expired);
        $review = $this->reviewCorrection('stock.increase', $new)->assertOk()->assertJsonPath('terms.lot.id', null)
            ->assertJsonPath('terms.lot_after', '2.000000')->json();
        $event = $this->event($review);
        $this->correction('confirm', $event)->assertOk();
        $this->reviewCorrection('stock.increase', $new)->assertUnprocessable();
        $this->postCorrection('stock.increase', ['expiry_date' => null] + $new);
        $this->lookup($event)->assertOk();
        $this->lookup($disposed)->assertOk();
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'expiry_disposal', 'value_delta_base' => '-8.000000']);
    }

    public function test_stray_suffixed_evidence_prevents_a_new_write(): void
    {
        $review = $this->reviewCorrection('stock.damage')->assertOk()->json();
        $event = $this->event($review);
        $key = 'assistant-record:'.$event['request_key'];
        foreach (['stock_movements' => ':inv:3', 'inventory_operations' => ':inv', 'posting_batches' => ':gl'] as $table => $suffix) {
            $row = DB::table($table)->firstOrFail();
            DB::table($table)->where('id', $row->id)->update(['idempotency_key' => $key.$suffix]);
            $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown');
            $this->correction('confirm', $event)->assertConflict();
            DB::table($table)->where('id', $row->id)->update(['idempotency_key' => $row->idempotency_key]);
        }
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
        DB::table('posting_batches')->where('id', $row->id)->update(['idempotency_key' => $key.':gl']);
        $this->correction('cancel', ['request_key' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision']))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown')->assertJsonMissingPath('record');
        DB::table('posting_batches')->where('id', $row->id)->update(['idempotency_key' => $row->idempotency_key]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'cancelled');
    }

    public function test_contradictory_root_keys_and_inbound_reversals_block_both_forms_of_receipt_recovery(): void
    {
        $event = $this->postCorrection('stock.damage');
        $key = 'assistant-record:'.$event['request_key'];
        foreach (['stock_movements' => ':inv', 'inventory_operations' => ':inv', 'posting_batches' => ':gl'] as $table => $suffix) {
            $rows = DB::table($table)->where('company_id', $this->company->id);
            $original = (clone $rows)->where('idempotency_key', $key.$suffix)->sole();
            $other = (clone $rows)->where('id', '<>', $original->id)->firstOrFail();
            $conflicts = ['idempotency_key' => $key];
            if ($table !== 'inventory_operations') {
                $conflicts['reversal_of_id'] = $original->id;
            }
            foreach ($conflicts as $field => $value) {
                DB::table($table)->where('id', $other->id)->update([$field => $value]);
                $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
                $this->correction('confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
                DB::table($table)->where('id', $other->id)->update([$field => $other->{$field}]);
                $this->lookup($event)->assertOk()->assertJsonPath('state', 'saved');
            }
        }
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    public function test_failed_delivery_rolls_back_stock_and_accounting_then_allows_exact_retry(): void
    {
        $this->assertDeliveryRollback(['unit_cost_base' => '1.25']);
    }

    public function test_failed_delivery_rolls_back_new_lot_and_exact_retry_creates_one_lot(): void
    {
        $unit = $this->products[1]->base_unit_id;
        $product = Product::create(['company_id' => $this->company->id, 'sku' => 'NEW-LOT', 'name_ar' => 'صنف',
            'name_en' => 'Tracked', 'product_type' => 'stock', 'base_unit_id' => $unit, 'track_stock' => true,
            'track_expiry' => true, 'active' => true, 'created_by' => $this->owner->id]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
            'unit_id' => $unit, 'is_base' => true, 'conversion_to_base' => '1']);
        $this->assertDeliveryRollback(['unit_cost_base' => '1.25', 'product' => 'NEW-LOT', 'lot_number' => 'TEST-01',
            'expiry_date' => now($this->company->timezone)->addMonth()->toDateString()]);
        self::assertSame(1, DB::table('inventory_lots')->where('product_id', $product->id)->count());
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    /** @param array<string,string> $form */
    private function assertDeliveryRollback(array $form): void
    {
        $event = $this->event($this->reviewCorrection('stock.increase_priced', $form)->assertOk()->json());
        $tables = ['inventory_balances', 'inventory_cost_states', 'inventory_lots', 'inventory_lot_balances',
            'stock_movements', 'inventory_operations', 'posting_batches', 'posting_lines', 'assistant_delivery_intents'];
        $snapshot = static fn () => array_map(static fn ($table) => DB::table($table)->orderBy($table === 'assistant_delivery_intents' ? 'operation_ref' : 'id')->get()->toJson(), $tables);
        $before = $snapshot();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->correction('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($before, $snapshot());
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->correction('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
    }
}
