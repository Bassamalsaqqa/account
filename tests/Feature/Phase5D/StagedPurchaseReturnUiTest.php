<?php

declare(strict_types=1);

namespace Tests\Feature\Phase5D;

use App\Actions\Purchasing\RecordPurchaseGoodsReceiptAction;
use App\Actions\Purchasing\RecordStagedPurchaseBillAction;
use App\Domain\Purchasing\DTO\GoodsReceiptLineCommand;
use App\Domain\Purchasing\DTO\RecordGoodsReceiptCommand;
use App\Livewire\Pages\Purchasing\PurchaseReturnForm;
use App\Models\GoodsReceiptNote;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use Livewire\Livewire;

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
