<?php

declare(strict_types=1);

namespace Tests\Feature\Phase5D;

use App\Actions\Purchasing\RecordPurchaseGoodsReceiptAction;
use App\Actions\Purchasing\RecordStagedPurchaseBillAction;
use App\Domain\Purchasing\DTO\GoodsReceiptLineCommand;
use App\Domain\Purchasing\DTO\RecordGoodsReceiptCommand;
use App\Livewire\Pages\Purchasing\PurchaseReturnDetail;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Models\GoodsReceiptNote;
use App\Models\InventoryBalance;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Accounting\AccountingReconciliationService;
use App\Services\Accounting\Phase7ReconciliationService;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Money\MoneyReconciliationService;
use App\Services\Purchasing\PayablesReconciliationService;
use App\Services\Sales\SalesReconciliationService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;

final class StagedPurchaseReturnUiTest extends Phase5DTestCase
{
    /** @return array{Purchase, GoodsReceiptNote} */
    private function stagedPurchaseWithReceipt(): array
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
            [['product_id' => $this->product->public_id, 'quantity' => '10', 'unit_cost' => '15']],
            (string) Str::uuid(), mobileToken: $token, mobileDevice: $device,
        );
        $purchase = Purchase::where('company_id', $this->company->id)->where('public_id', $bill['snapshot']['id'])->sole();
        $line = $purchase->lines()->sole();
        Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->assertSet('returnSource', 'transit');

        $receipt = app(RecordPurchaseGoodsReceiptAction::class)->execute(
            $this->company, $purchase, $this->owner,
            new RecordGoodsReceiptCommand(
                $this->company->id, $purchase->id, $this->warehouse->id, now()->toDateString(),
                [new GoodsReceiptLineCommand($line->id, $line->public_id, BigDecimal::of('3'))],
                (string) Str::uuid(), $this->owner->id,
            ), $token, $device,
        );

        return [$purchase, $receipt];
    }

    public function test_lost_receipt_confirmation_response_replays_one_partial_return(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', $receipt->public_id)
            ->set('lines.0.return_quantity', '1');
        $snapshot = $form->snapshot;
        $movements = StockMovement::count();
        $batches = DB::table('posting_batches')->count();
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $return = PurchaseReturn::sole();
        $this->assertTrue($return->isPosted());
        $this->assertSame($receipt->id, (int) $return->origin_goods_receipt_note_id);
        $this->assertSame('1.000000', $return->lines()->sole()->quantity);
        $this->assertSame('15.000000', $this->returnAccountNet($return, 'accounts_payable'));
        $this->assertDatabaseCount('posting_batches', $batches + 1);
        $this->assertDatabaseCount('stock_movements', $movements + 3); // Transfer out/in and one return issue.
        $this->assertSame('-1.000000', StockMovement::where('movement_type', StockMovement::TYPE_PURCHASE_RETURN)->sole()->quantity_delta_base);
        $this->assertSame('2.000000', InventoryBalance::where('warehouse_id', $receipt->warehouse_id)->sole()->quantity_base);
        $effects = $this->snapshotState();

        // Lose the response and submit the original form again with two units still available.
        $form->snapshot = $snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $this->assertDatabaseCount('purchase_returns', 1);
        $this->assertSame($effects, $this->snapshotState());
        $form->assertRedirect(route('purchase-returns.show', $return->public_id));
    }

    public function test_staged_confirmation_rejects_changed_source_or_quantity_but_allows_a_separate_return(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        $newForm = fn () => Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', $receipt->public_id);
        $form = $newForm()->set('lines.0.return_quantity', '1');
        $snapshot = $form->snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $effects = $this->snapshotState();

        $form->snapshot = $snapshot;
        $form->set('lines.0.return_quantity', '2')->call('saveAndConfirm')
            ->assertHasErrors('save')->assertSee(__('platform.retry_changed'));
        $form->snapshot = $snapshot;
        $form->call('selectSource', 'transit')->set('lines.0.return_quantity', '1')
            ->call('saveAndConfirm')->assertHasErrors('save')->assertSee(__('platform.retry_changed'));
        $this->assertSame($effects, $this->snapshotState());

        $newForm()->set('lines.0.return_quantity', '1')->call('saveAndConfirm')->assertHasNoErrors();
        $returns = PurchaseReturn::where('status', 'posted')->where('origin_goods_receipt_note_id', $receipt->id)->get();
        $this->assertCount(2, $returns);
        $this->assertCount(2, $returns->pluck('return_number')->unique());
        $this->assertCount(2, $returns->pluck('posting_batch_id')->unique());
        $this->assertSame('120.000000', (string) $purchase->calculateOutstanding());
        $this->assertSame('1.000000', InventoryBalance::where('warehouse_id', $receipt->warehouse_id)->sole()->quantity_base);
        $this->assertSame('7.000000', InventoryBalance::where('warehouse_id', $purchase->warehouse_id)->sole()->quantity_base);
        $this->assertTrue(app(AccountingReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(InventoryReconciliationService::class)->auditCompany($this->company)->isHealthy);
        $this->assertTrue(app(SalesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(PayablesReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(MoneyReconciliationService::class)->reconcile($this->company)->isHealthy);
        $this->assertTrue(app(Phase7ReconciliationService::class)->reconcile($this->company)->isHealthy);
    }

    public function test_interrupted_staged_post_keeps_the_draft_and_retries_without_recreating_it(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', $receipt->public_id)->set('lines.0.return_quantity', '1');
        $snapshot = $form->snapshot;
        $before = $this->snapshotState();
        $interrupt = true;
        DB::listen(function (QueryExecuted $query) use (&$interrupt) {
            if ($interrupt && str_starts_with($query->sql, 'insert into `posting_batches`')) {
                $interrupt = false;
                throw new RuntimeException('Interrupted posting');
            }
        });
        try {
            $form->call('saveAndConfirm');
            $this->fail('Posting was not interrupted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Interrupted posting', $exception->getMessage());
        }
        $this->assertDatabaseCount('purchase_returns', 1);
        $draft = PurchaseReturn::sole();
        $this->assertTrue($draft->isDraft());
        $after = $this->snapshotState();
        foreach (['posting_batches', 'posting_lines', 'stock_movements', 'inventory_balances', 'document_sequences'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $form->snapshot = $snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect(route('purchase-returns.show', $draft->public_id));
        $this->assertTrue($draft->refresh()->isPosted());
        $this->assertDatabaseCount('purchase_returns', 1);
    }

    public function test_staged_draft_can_be_confirmed_from_transit_and_replayed_after_exhausting_it(): void
    {
        [$purchase] = $this->stagedPurchaseWithReceipt();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', 'transit')->set('lines.0.return_quantity', '1');
        $create = $form->snapshot;
        $form->call('saveDraft')->assertHasNoErrors();
        $draft = PurchaseReturn::sole();
        $form->assertSet('returnPublicId', $draft->public_id)->set('lines.0.return_quantity', '7');
        $confirm = $form->snapshot;
        $form->call('saveAndConfirm')->assertHasNoErrors();
        $this->assertTrue($draft->refresh()->isPosted());
        $this->assertNull($draft->origin_goods_receipt_note_id);
        $this->assertSame('7.000000', $draft->lines()->sole()->quantity);
        $effects = $this->snapshotState();

        $form->snapshot = $create;
        $form->call('saveAndConfirm')->assertHasErrors('save');
        $form->snapshot = $confirm;
        $form->call('saveAndConfirm')->assertHasNoErrors()->assertRedirect(route('purchase-returns.show', $draft->public_id));
        $this->assertSame($effects, $this->snapshotState());
    }

    public function test_clerk_can_hand_off_a_physical_draft_without_triggering_a_transfer(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        $clerk = User::factory()->create(['locale' => 'ar']);
        $this->company->users()->attach($clerk->id, ['status' => 'active', 'is_owner' => false]);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Returns clerk', 'guard_name' => 'web']);
        $role->givePermissionTo(['purchasing.purchase.view', 'purchasing.return.manage', 'purchasing.cost.view']);
        $clerk->assignRole($role);
        $this->activate($clerk);
        $before = $this->snapshotState();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', 'transit')->assertSeeHtml('data-mobile-confirm')
            ->call('selectSource', $receipt->public_id)->assertSee(__('staged_return.handoff'))
            ->assertDontSeeHtml('data-mobile-confirm')->assertSee(__('purchasing.save_draft'))
            ->set('lines.0.return_quantity', '1')->call('saveAndConfirm')->assertHasErrors('save');
        $this->assertSame($before, $this->snapshotState());
        $form->call('saveDraft')->assertHasNoErrors();
        $draft = PurchaseReturn::where('company_id', $this->company->id)->sole();
        $this->assertTrue($draft->isDraft());
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $draft->public_id])
            ->assertSee(__('staged_return.handoff'))->assertDontSeeHtml('wire:click="post"');
        $after = $this->snapshotState();
        foreach (['posting_batches', 'posting_lines', 'stock_movements', 'inventory_balances'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }

        $this->activate($this->owner);
        Livewire::test(PurchaseReturnDetail::class, ['publicId' => $draft->public_id])
            ->assertDontSee(__('staged_return.handoff'))->assertSeeHtml('wire:click="post"');
    }

    public function test_source_choice_limits_preview_and_controls(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        $form = Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->assertSee($receipt->grn_number)
            ->assertSet('returnSource', '')
            ->assertSet('sourceReady', false)
            ->call('saveDraft')->assertHasErrors('return_source')
            ->call('selectSource', (string) Str::ulid())->assertHasErrors('return_source')
            ->call('selectSource', 'transit')->call('returnFullRemaining', 0);
        $this->assertTrue(BigDecimal::of($form->get('lines.0.return_quantity'))->isEqualTo('7'));

        $form->call('selectSource', $receipt->public_id)
            ->assertSet('lines.0.return_quantity', '')
            ->set('lines.0.return_quantity', '4')->assertSet('returnTotal', null)
            ->set('lines.0.remaining_quantity', '100')->call('saveDraft')->assertHasErrors('lines.0.return_quantity')
            ->call('returnFullRemaining', 0)->call('stepReturnQuantity', 0, 'up');
        $this->assertTrue(BigDecimal::of($form->get('lines.0.return_quantity'))->isEqualTo('3'));
        $this->assertSame(0, PurchaseReturn::where('company_id', $this->company->id)->count());

    }

    public function test_transit_draft_stays_in_transit_with_a_posted_receipt(): void
    {
        [$purchase] = $this->stagedPurchaseWithReceipt();
        Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', 'transit')
            ->set('lines.0.return_quantity', '1')->call('saveDraft')->assertHasNoErrors();

        $draft = PurchaseReturn::where('company_id', $this->company->id)->sole();
        $this->assertNull($draft->origin_goods_receipt_note_id);
        Livewire::test(PurchaseReturnForm::class, ['publicId' => $draft->public_id])
            ->assertSet('returnSource', 'transit')
            ->assertSet('sourceReady', true);
    }

    public function test_receipt_source_survives_save_reload_and_update(): void
    {
        [$purchase, $receipt] = $this->stagedPurchaseWithReceipt();
        Livewire::test(PurchaseReturnForm::class, ['publicId' => $purchase->public_id])
            ->call('selectSource', $receipt->public_id)
            ->set('lines.0.return_quantity', '3')->call('saveDraft')->assertHasNoErrors();
        $draft = PurchaseReturn::where('company_id', $this->company->id)->sole();
        $this->assertSame($receipt->id, (int) $draft->origin_goods_receipt_note_id);
        Livewire::test(PurchaseReturnForm::class, ['publicId' => $draft->public_id])
            ->assertSet('returnSource', $receipt->public_id)
            ->set('lines.0.return_quantity', '2')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame($receipt->id, (int) $draft->refresh()->origin_goods_receipt_note_id);
    }
}
