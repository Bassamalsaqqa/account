<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Inventory\PostOpeningStockAction;
use App\Application\AI\Records\StockTransferForm;
use App\Domain\Inventory\DTO\StockTransferCommand;
use App\Domain\Inventory\DTO\StockTransferLineCommand;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryMovementService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStockTransfersTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private Warehouse $destination;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->destination = Warehouse::create(['company_id' => $this->company->id, 'code' => 'SHOP',
            'name_ar' => 'المحل', 'name_en' => 'Shop', 'active' => true, 'created_by' => $this->owner->id]);
    }

    /** @return array<string,string|null> */
    private function form(): array
    {
        return ['product' => 'ST-302', 'source' => $this->warehouse->code, 'destination' => 'SHOP',
            'unit_code' => 'test-notebook', 'quantity' => '2', 'lot_number' => null, 'reason' => 'Restock shop'];
    }

    /** @param array<string,mixed> $input */
    private function sendInventory(string $verb, array $input = []): TestResponse
    {
        return $this->api('inventory/'.$verb, ['inventory_version' => 1] + $input);
    }

    /**
     * @param  array<string,mixed>  $changes
     * @param  array<string,mixed>  $parent
     */
    private function reviewTransfer(array $changes = [], array $parent = []): TestResponse
    {
        return $this->sendInventory($parent ? 'revise' : 'prepare', ['action' => 'stock.transfer',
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
        $input = ['protocol_version' => 1, 'inventory_version' => 1,
            'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event): TestResponse
    {
        return $this->sendInventory('status', ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    private function revoke(string $permission): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo($permission);
    }

    public function test_strict_form_preserves_exact_decimal_strings_and_requires_all_seven_fields(): void
    {
        $form = $this->form();
        foreach (['0.000001', '99999999999999.999999'] as $quantity) {
            self::assertSame($quantity, StockTransferForm::normalize(['quantity' => $quantity] + $form)['quantity']);
        }
        $invalid = [Arr::except($form, 'lot_number'), ['cost' => '2'] + $form, ['reason' => ''] + $form,
            ['lot_number' => false] + $form, ['source' => 'WH-TRANSIT'] + $form, ['destination' => 'Wh-Transit'] + $form,
            ['source' => 'shop'] + $form, ['unit_code' => "b\u{061c}x"] + $form, ['reason' => "\u{200b}Restock"] + $form,
            ['reason' => "\u{1d159}Restock"] + $form, ['unit_code' => "A\u{1d176}"] + $form,
            ['source' => "\u{e0020}A"] + $form, ['destination' => "Shop\u{2060}"] + $form,
            ['reason' => "a\u{202e}b"] + $form, ['source' => "a\nb"] + $form,
            ['reason' => "restock\u{00a0}"] + $form, ['unit_code' => str_repeat('x', 33)] + $form,
            ['product' => str_repeat('x', 101)] + $form, ['reason' => str_repeat('x', 201)] + $form];
        foreach ([0, 2, '0', '0.000000', '.5', '01', '-1', '+2', '١', '1e2', '2.', '1.0000001', '100000000000000'] as $quantity) {
            $invalid[] = ['quantity' => $quantity] + $form;
        }
        foreach ($invalid as $input) {
            try {
                StockTransferForm::normalize($input);
                self::fail('Invalid stock transfer accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_review_revision_and_recovery_prove_one_conserving_pair_without_cost_access(): void
    {
        $this->revoke('inventory.cost.view');
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '5']);
        $costs = DB::table('inventory_cost_states')->orderBy('id')->get()->toJson();
        $journals = DB::table('posting_batches')->count();
        config(['assistant_platform.inventory_enabled' => false]);
        $this->sendInventory('capabilities')->assertNotFound();
        config(['assistant_platform.inventory_enabled' => true]);
        $this->sendInventory('capabilities')->assertOk()->assertJsonPath('actions', ['stock.transfer']);
        $original = $this->reviewTransfer()->assertOk()->json();
        $review = $this->reviewTransfer(['unit_code' => 'test-box'], $original)->assertOk()
            ->assertJsonPath('terms.source_after', '40.000000')->assertJsonPath('terms.destination_after', '10.000000')
            ->assertJsonPath('terms.conversion_to_base', '5.000000')->assertJsonPath('terms.quantity_base', '10.000000')
            ->assertJsonPath('terms.product.id', $this->products[1]->public_id)->assertJsonPath('terms.lot', null)
            ->assertJsonMissingPath('private')->assertDontSee('cost')->assertDontSee('value_delta')->json();
        self::assertEqualsCanonicalizing(['form', 'movement_date', 'product', 'source', 'destination', 'unit',
            'base_unit', 'conversion_to_base', 'quantity_base', 'source_after', 'destination_after', 'lot'], array_keys($review['terms']));
        $this->sendInventory('confirm', $this->event($original))->assertConflict();
        $event = $this->event($review);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
        $receipt = $this->sendInventory('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonPath('state', 'saved')->assertJsonMissingPath('terms')->assertJsonMissingPath('private')
            ->assertDontSee('cost')->assertDontSee('value_delta')->json();
        $operation = DB::table('inventory_operations')->where('idempotency_key', 'assistant-record:'.$event['request_key'])->sole();
        self::assertSame('transfer', $operation->operation_type);
        $pair = DB::table('stock_movements')->where('inventory_operation_id', $operation->id)->orderBy('id')->get();
        self::assertSame(['transfer_out', 'transfer_in'], $pair->pluck('movement_type')->all());
        self::assertSame(['-10.000000', '10.000000'], $pair->pluck('quantity_delta_base')->all());
        self::assertSame(['-40.000000', '40.000000'], $pair->pluck('value_delta_base')->all());
        self::assertSame([$this->warehouse->id, $this->destination->id], $pair->pluck('warehouse_id')->all());
        self::assertEquals(['id' => $pair[0]->public_id, 'incoming_id' => $pair[1]->public_id, 'number' => null], $receipt['record']);
        self::assertNotSame($pair[0]->public_id, $pair[1]->public_id);
        $this->revoke('inventory.stock.transfer');
        config(['assistant_platform.inventory_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($receipt);
        $this->sendInventory('confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        self::assertSame(2, DB::table('stock_movements')->whereIn('movement_type', ['transfer_out', 'transfer_in'])->count());
        self::assertSame($costs, DB::table('inventory_cost_states')->orderBy('id')->get()->toJson());
        self::assertSame($journals, DB::table('posting_batches')->count());
        DB::table('stock_movements')->where('id', $pair[1]->id)->update(['value_delta_base' => '39.999999']);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->sendInventory('confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->revoke('inventory.stock.view');
        $this->lookup($event)->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_exact_company_selections_and_current_transfer_permission_are_required(): void
    {
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        Warehouse::create(['company_id' => $other->id, 'code' => 'ELSEWHERE', 'name_ar' => 'آخر',
            'name_en' => 'Other', 'active' => true, 'created_by' => $this->owner->id]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        foreach ([['product' => 'st-302'], ['product' => 'College notebook'], ['destination' => 'ELSEWHERE'],
            ['destination' => 'WH-TRANSIT'], ['destination' => $this->warehouse->code], ['destination' => 'shop'],
            ['unit_code' => 'test-box'], ['quantity' => '51'], ['quantity' => '0.1'], ['lot_number' => 'X'],
            ['quantity' => 1], ['unit_cost' => '1']] as $changes) {
            $this->reviewTransfer($changes)->assertUnprocessable()->assertJsonMissingPath('terms');
        }
        $event = $this->event($this->reviewTransfer()->assertOk()->json());
        $this->revoke('inventory.stock.transfer');
        $this->sendInventory('confirm', $event)->assertForbidden()->assertJsonMissingPath('record');
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
    }

    public function test_insufficient_company_snapshot_cannot_offer_a_transfer_even_with_enough_warehouse_stock(): void
    {
        $event = $this->event($this->reviewTransfer()->assertOk()->json());
        DB::table('inventory_cost_states')->where('company_id', $this->company->id)
            ->where('product_id', $this->products[1]->id)->update(['quantity_base' => '1.999999']);
        $this->reviewTransfer()->assertUnprocessable()->assertJsonMissingPath('terms');
        $this->sendInventory('confirm', $event)->assertConflict()->assertJsonMissingPath('record');
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
    }

    public function test_a_competing_transfer_invalidates_both_revision_and_confirmation(): void
    {
        $review = $this->reviewTransfer()->assertOk()->json();
        $other = $this->reviewTransfer(['quantity' => '1'])->assertOk()->json();
        $this->sendInventory('confirm', $this->event($other))->assertOk();
        $this->reviewTransfer(['reason' => 'Refill'], $review)->assertConflict();
        $this->sendInventory('confirm', $this->event($review))->assertConflict();
        self::assertSame(1, DB::table('inventory_operations')->where('operation_type', 'transfer')->count());
    }

    public function test_a_warehouse_cannot_share_an_identity_with_the_transferred_item(): void
    {
        DB::table('warehouses')->where('id', $this->destination->id)->update(['public_id' => $this->products[1]->public_id]);
        $this->reviewTransfer()->assertUnprocessable()->assertJsonMissingPath('terms');
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
    }

    public function test_an_existing_operation_key_cannot_be_adopted_by_a_first_confirmation(): void
    {
        $event = $this->event($this->reviewTransfer()->assertOk()->json());
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $other = $this->products[2];
        app(InventoryMovementService::class)->transfer(new StockTransferCommand(
            $this->company->id, $this->warehouse->id, $this->destination->id, now($this->company->timezone)->toDateString(),
            [new StockTransferLineCommand($other->id, Quantity::of(1), $other->base_unit_id)],
            'assistant-record:'.$event['request_key'], $this->owner->id,
        ));
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown');
        $this->sendInventory('confirm', $event)->assertConflict()->assertJsonMissingPath('record');
        $this->assertDatabaseMissing('stock_movements', ['movement_type' => 'transfer_out', 'product_id' => $this->products[1]->id]);
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
    }

    public function test_stray_movement_evidence_cannot_authorize_a_retry(): void
    {
        $review = $this->reviewTransfer()->assertOk()->json();
        $event = $this->event($review);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        // Simulate a damaged import inside this rolled back, synthetic fixture.
        $movement = DB::table('stock_movements')->where('company_id', $this->company->id)->firstOrFail();
        DB::table('stock_movements')->where('id', $movement->id)
            ->update(['idempotency_key' => 'assistant-record:'.$event['request_key'].':out']);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown');
        $this->sendInventory('confirm', $event)->assertConflict()->assertJsonMissingPath('record');
        $this->sendInventory('cancel', ['request_key' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision']))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown');
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
    }

    public function test_retaining_a_unit_code_cannot_replace_its_reviewed_conversion(): void
    {
        $mapping = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '5']);
        $selection = ['unit_code' => 'test-box'];
        $review = $this->reviewTransfer($selection)->assertOk()->json();
        DB::table('product_units')->where('id', $mapping->id)->update(['conversion_to_base' => '6']);
        $this->reviewTransfer(['quantity' => '3'] + $selection, $review)->assertConflict();
        $this->sendInventory('confirm', $this->event($review))->assertConflict();
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
    }

    public function test_lot_must_be_unexpired_and_sufficient_and_moves_on_both_sides(): void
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
        foreach ([['lot_number' => null], ['lot_number' => 'OLD'], ['lot_number' => 'new'], ['quantity' => '4']] as $change) {
            $this->reviewTransfer($change + $selection)->assertUnprocessable();
        }
        $review = $this->reviewTransfer($selection)->assertOk()->assertJsonPath('terms.source_after', '4.000000')
            ->assertJsonPath('terms.lot.expiry_date', $today->copy()->addDays(30)->toDateString())->json();
        $this->sendInventory('confirm', $this->event($review))->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $lot = DB::table('inventory_lots')->where('public_id', $review['terms']['lot']['id'])->sole();
        foreach ([$this->warehouse->id => '1.000000', $this->destination->id => '2.000000'] as $warehouse => $amount) {
            $this->assertDatabaseHas('inventory_lot_balances', ['warehouse_id' => $warehouse, 'lot_id' => $lot->id, 'quantity_base' => $amount]);
        }
    }

    public function test_failed_delivery_rolls_back_both_sides_and_same_confirmation_can_retry(): void
    {
        $event = $this->event($this->reviewTransfer()->assertOk()->json());
        $before = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->sendInventory('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($before, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->assertDatabaseMissing('inventory_operations', ['operation_type' => 'transfer']);
        $this->assertDatabaseMissing('stock_movements', ['movement_type' => 'transfer_out']);
        $this->assertDatabaseMissing('stock_movements', ['movement_type' => 'transfer_in']);
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->sendInventory('confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
    }
}
