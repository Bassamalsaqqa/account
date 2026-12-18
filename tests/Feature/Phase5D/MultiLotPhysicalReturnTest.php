<?php

declare(strict_types=1);

namespace Tests\Feature\Phase5D;

use App\Actions\Purchasing\RecordPurchaseGoodsReceiptAction;
use App\Actions\Purchasing\RecordStagedPurchaseBillAction;
use App\Actions\Purchasing\VoidPurchaseReturnAction;
use App\Domain\Purchasing\DTO\GoodsReceiptLineCommand;
use App\Domain\Purchasing\DTO\RecordGoodsReceiptCommand;
use App\Domain\Purchasing\Exceptions\PurchasingReversalBlockedException;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\NativeCommandReceipt;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Services\Purchasing\PurchaseReturnPostedIntegrityValidator;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MultiLotPhysicalReturnTest extends Phase5DTestCase
{
    private function postedReturn(bool $repeated = false): PurchaseReturn
    {
        config(['mobile.enabled' => true, 'mobile.merchant_api_enabled' => true]);
        $device = MobileDevice::create([
            'device_id' => (string) Str::uuid(),
            'device_name' => 'Test',
            'user_id' => $this->owner->id,
        ]);
        $token = MobileAccessToken::create([
            'token_hash' => hash('sha256', random_bytes(32)),
            'device_id' => $device->device_id,
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'password_epoch' => 'epoch-'.substr(hash('sha256', (string) $this->owner->password), 0, 16),
            'expires_at' => now()->addDays(7),
        ]);
        $bill = app(RecordStagedPurchaseBillAction::class)->execute(
            $this->company, $this->owner, $this->vendor->public_id, 'SOURCE-1',
            $repeated ? array_fill(0, 2, ['product_id' => $this->product->public_id, 'quantity' => '3', 'unit_cost' => '15']) : [['product_id' => $this->expiryProduct->public_id, 'quantity' => '10', 'unit_cost' => '15', 'lots' => [
                ['lot_number' => 'A', 'quantity' => '5', 'expiry_date' => now()->addYear()->toDateString()],
                ['lot_number' => 'B', 'quantity' => '5', 'expiry_date' => now()->addYears(2)->toDateString()],
            ]]],
            (string) Str::uuid(), mobileToken: $token, mobileDevice: $device,
        );
        $purchase = Purchase::where('company_id', $this->company->id)->where('public_id', $bill['snapshot']['id'])->sole();
        $line = $purchase->lines()->firstOrFail();
        $receipt = app(RecordPurchaseGoodsReceiptAction::class)->execute(
            $this->company, $purchase, $this->owner,
            new RecordGoodsReceiptCommand(
                $this->company->id, $purchase->id, $this->warehouse->id, now()->toDateString(),
                $repeated ? $purchase->lines->map(fn ($item) => new GoodsReceiptLineCommand($item->id, $item->public_id, BigDecimal::of('3')))->all() : [
                    new GoodsReceiptLineCommand($line->id, $line->public_id, BigDecimal::of('2'), 'B'),
                    new GoodsReceiptLineCommand($line->id, $line->public_id, BigDecimal::of('4'), 'A'),
                    new GoodsReceiptLineCommand($line->id, $line->public_id, BigDecimal::of('3'), 'B'),
                ],
                (string) Str::uuid(), $this->owner->id,
            ), $token, $device,
        );
        if ($repeated) {
            return $this->postReturn($this->createReturnDraft($purchase, ['return_source' => $receipt->public_id]));
        }
        $allocations = [];
        foreach ($line->lots as $lot) {
            $allocations[] = [
                'original_stock_movement_id' => $lot->stock_movement_id,
                'purchase_line_lot_id' => $lot->id,
                'quantity' => $lot->lot_number === 'A' ? '3' : '4',
            ];
        }

        return $this->postReturn($this->createReturnDraft($purchase, [
            'return_source' => $receipt->public_id,
            'lines' => [['purchase_line_id' => $line->id, 'quantity' => '7', 'allocations' => $allocations]],
        ]));
    }

    public function test_equal_returns_on_distinct_lines_consume_two_transfer_pairs(): void
    {
        $return = $this->postedReturn(true);
        $this->assertCount(2, $return->lines);
        $action = app(VoidPurchaseReturnAction::class);
        $this->assertSame([], $action->inspectBlockers($return));
        $this->assertTrue($action->execute($return, $this->owner, 'Correct both lines')->isVoid());
        $this->assertSame('6.000000', DB::table('inventory_balances')->where('warehouse_id', $this->warehouse->id)->where('product_id', $this->product->id)->value('quantity_base'));
    }

    public function test_replay_uses_returns_active_when_the_line_was_posted(): void
    {
        $purchase = $this->createAndPostPurchase(['lines' => [[
            'quantity' => '3', 'discount_type' => 'fixed', 'discount_value' => '0.01',
        ]]]);
        $first = $this->postReturn($this->createReturnDraft($purchase));
        $second = $this->postReturn($this->createReturnDraft($purchase));
        $this->assertSame('0.010000', (string) $second->lines->sole()->line_discount);
        app(VoidPurchaseReturnAction::class)->execute($first, $this->owner, 'Earlier correction');
        $validator = app(PurchaseReturnPostedIntegrityValidator::class);
        $validator->validate($second->fresh());
        $third = $this->postReturn($this->createReturnDraft($purchase));
        $validator->validate($third);
        $this->assertSame('0.000000', (string) $third->lines->sole()->line_discount);
    }

    public function test_physical_preview_requires_transfer_permission(): void
    {
        $return = $this->postedReturn();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.stock.transfer');
        $this->owner->unsetRelation('roles')->unsetRelation('permissions');
        $this->assertSame('physical_return_permission', app(VoidPurchaseReturnAction::class)->inspectBlockers($return)[0]['code'] ?? null);
    }

    public function test_void_restores_both_lots_across_repeated_receipt_lines(): void
    {
        $return = $this->postedReturn();
        $action = app(VoidPurchaseReturnAction::class);
        $this->assertSame([], $action->inspectBlockers($return));
        $void = $action->execute($return, $this->owner, 'Correction');
        $this->assertTrue($void->isVoid());
        $this->assertNotNull($void->void_posting_batch_id);
        $balances = DB::table('inventory_lot_balances as b')
            ->join('inventory_lots as l', 'l.id', '=', 'b.lot_id')
            ->where('b.warehouse_id', $this->warehouse->id)->orderBy('l.lot_number')
            ->pluck('b.quantity_base', 'l.lot_number')->all();
        $this->assertSame(['A' => '4.000000', 'B' => '5.000000'], $balances);
        $restored = DB::table('stock_movements as m')
            ->join('inventory_operations as o', 'o.id', '=', 'm.inventory_operation_id')
            ->join('inventory_lots as l', 'l.id', '=', 'm.lot_id')
            ->where('o.idempotency_key', 'purchase_return_void_transfer_'.$return->id)
            ->where('m.warehouse_id', $this->warehouse->id)->orderBy('l.lot_number')
            ->pluck('m.value_delta_base', 'l.lot_number')->all();
        $this->assertSame(['A' => '45.000000', 'B' => '60.000000'], $restored);
        $this->assertSame('150.000000', DB::table('inventory_cost_states')->sole()->inventory_value_base);
        foreach (['accounting', 'inventory', 'sales', 'payables', 'money', 'phase7'] as $domain) {
            $this->artisan($domain.':reconcile', ['companyPublicId' => $this->company->public_id])->assertSuccessful();
        }
    }

    private function legacyKey(PurchaseReturn $return): string
    {
        $key = (string) Str::uuid();
        NativeCommandReceipt::create([
            'company_id' => $this->company->id, 'actor_id' => $this->owner->id,
            'device_id' => MobileDevice::sole()->device_id, 'command_type' => 'purchase_return',
            'idempotency_key' => $key, 'request_hash' => hash('sha256', $key),
            'entity_type' => 'purchase_return', 'entity_id' => $return->id,
            'entity_public_id' => $return->public_id, 'status' => 'completed',
            'payload' => [], 'response_snapshot' => [],
        ]);

        return 'return_transfer_'.hash('sha256', $key);
    }

    public function test_legacy_mobile_transfer_can_be_voided_once(): void
    {
        $return = $this->postedReturn();
        $key = $this->legacyKey($return);
        $current = 'purchase_return_'.$return->id.'_to_transit';
        DB::table('inventory_operations')->where('idempotency_key', $current)->update(['idempotency_key' => $key]);
        DB::table('stock_movements')->where('idempotency_key', 'like', $current.':%')->update(['idempotency_key' => DB::raw("REPLACE(idempotency_key, '$current', '$key')")]);
        $action = app(VoidPurchaseReturnAction::class);
        $this->assertTrue($action->execute($return, $this->owner, 'Correction')->isVoid());
        $before = $this->snapshotState();
        $action->execute($return, $this->owner, 'Correction');
        $this->assertSame($before, $this->snapshotState());
    }

    public function test_conflicting_legacy_and_current_operations_are_ambiguous(): void
    {
        $return = $this->postedReturn();
        $operation = DB::table('inventory_operations')->where('idempotency_key', 'purchase_return_'.$return->id.'_to_transit')->sole();
        unset($operation->id);
        $operation->idempotency_key = $this->legacyKey($return);
        DB::table('inventory_operations')->insert((array) $operation);
        $this->assertBlockedWithoutEffects($return, 'physical_return_provenance');
    }

    public function test_each_repeated_receipt_pair_is_verified(): void
    {
        $return = $this->postedReturn();
        $last = DB::table('goods_receipt_note_lines')->orderByDesc('id')->first();
        DB::table('stock_movements')->where('id', $last->transfer_in_movement_id)->update(['value_delta_base' => '1']);
        $this->assertBlockedWithoutEffects($return, 'physical_return_provenance');
    }

    public function test_changed_second_transfer_value_rolls_back_all_restoration(): void
    {
        $return = $this->postedReturn();
        $action = app(VoidPurchaseReturnAction::class);
        $this->assertSame([], $action->inspectBlockers($return));
        $id = DB::table('inventory_operations')->where('idempotency_key', 'purchase_return_'.$return->id.'_to_transit')->value('id');
        $second = DB::table('stock_movements')->where('inventory_operation_id', $id)->orderByDesc('id')->limit(2)->pluck('id');
        DB::table('stock_movements')->whereIn('id', $second)->update([
            'unit_cost_base' => '16', 'value_delta_base' => DB::raw('quantity_delta_base * 16'),
        ]);
        $this->assertBlockedWithoutEffects($return, 'physical_return_valuation');
    }

    private function assertBlockedWithoutEffects(PurchaseReturn $return, string $code): void
    {
        $before = $this->snapshotState();
        try {
            app(VoidPurchaseReturnAction::class)->execute($return, $this->owner, 'Correction');
            $this->fail('Expected physical return blocker');
        } catch (PurchasingReversalBlockedException $exception) {
            $this->assertSame($code, $exception->blockers[0]['code']);
        }
        $this->assertSame($before, $this->snapshotState());
    }
}
