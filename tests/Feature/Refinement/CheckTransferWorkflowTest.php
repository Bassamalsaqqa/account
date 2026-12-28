<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Money\PostMoneyTransferAction;
use App\Actions\Money\ReceiveCheckAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Livewire\Pages\Money\CheckDetail;
use App\Livewire\Pages\Money\CheckForm;
use App\Livewire\Pages\Money\CheckIndex;
use App\Livewire\Pages\Money\TransferDetail;
use App\Livewire\Pages\Money\TransferForm;
use App\Livewire\Pages\Money\TransferIndex;
use App\Models\Check;
use App\Models\MoneyTransfer;
use App\Models\PostingBatch;
use Carbon\Carbon;
use Dom\HTMLDocument;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Phase6\Phase6TestCase;

class CheckTransferWorkflowTest extends Phase6TestCase
{
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    private function transfer(): MoneyTransfer
    {
        return app(PostMoneyTransferAction::class)->execute($this->company, $this->owner, [
            'from_money_account_id' => $this->usdCashAccount->id, 'to_money_account_id' => $this->ilsCashAccount->id,
            'transfer_date' => '2026-10-03', 'from_amount' => '10.50', 'to_amount' => '37.80',
            'from_exchange_rate' => '3.50', 'to_exchange_rate' => '1', 'idempotency_key' => 'workflow-transfer',
        ]);
    }

    public function test_switching_accounts_keeps_same_currency_amounts_and_requests_fresh_foreign_rates(): void
    {
        $form = Livewire::test(TransferForm::class)
            ->assertDontSeeHtml(['wire:model="fromRate"', 'wire:model="toRate"'])
            ->set('fromId', $this->usdCashAccount->id)->set('toId', $this->ilsCashAccount->id)
            ->set('fromAmount', '7.30')->set('fromRate', '3.5012345678')->set('toAmount', '25.55')
            ->set('fromId', $this->usdBankAccount->id)
            ->assertSet('fromAmount', '7.30')->assertSet('fromRate', '')
            ->assertSet('toId', $this->ilsCashAccount->id)->assertSet('toAmount', '25.55')
            ->assertDontSee(__('money.amount_cleared_for_currency'))->assertSee(__('check_transfer.new_rate'))
            ->set('fromId', null)->set('fromId', $this->jodCashAccount->id)
            ->assertSet('fromAmount', '')->assertSet('fromRate', '')->assertSet('toAmount', '25.55')
            ->assertSee(__('money.amount_cleared_for_currency'))->assertSee('JOD')
            ->call('save')->assertHasErrors(['fromAmount', 'fromRate'])->assertSeeHtml('aria-invalid="true"');
        $this->assertSame(0, MoneyTransfer::count());

        $form->set('fromAmount', '5.325')->set('fromRate', '4.8000000001')->set('toRate', '9')
            ->call('save')->assertHasNoErrors();
        $transfer = MoneyTransfer::sole();
        $this->assertSame('5.325000', $transfer->from_amount);
        $this->assertSame('4.8000000001', $transfer->from_exchange_rate);
        $this->assertSame('25.550000', $transfer->to_amount);
        $this->assertSame('1.0000000000', $transfer->to_exchange_rate);
    }

    public function test_shared_amount_and_rate_are_derived_only_for_matching_accounts_and_retries_are_safe(): void
    {
        $form = Livewire::test(TransferForm::class)
            ->set('fromId', $this->usdCashAccount->id)->set('toId', $this->usdBankAccount->id)
            ->assertSee(__('check_transfer.shared_amount'))->assertSee(__('check_transfer.fees'))
            ->assertDontSeeHtml(['wire:model="toAmount"', 'wire:model="toRate"'])
            ->set('fromAmount', '12.34')->set('fromRate', '3.5123456789')
            ->set('toId', $this->ilsCashAccount->id)
            ->assertSet('fromAmount', '12.34')->assertSet('toAmount', '')->assertSet('toRate', '1')
            ->assertSee(__('money.amount_cleared_for_currency'))->assertSeeHtml('wire:model="toAmount"')
            ->call('save')->assertHasErrors('toAmount')
            ->set('toId', $this->usdBankAccount->id)->assertHasNoErrors('toAmount')
            ->set('toAmount', '99.99')->set('toRate', '9')->call('save')->assertHasNoErrors();
        $transfer = MoneyTransfer::sole();
        $form->assertRedirect(route('money.transfers.show', $transfer->public_id));
        $this->assertSame('12.340000', $transfer->to_amount);
        $this->assertSame($transfer->from_amount, $transfer->to_amount);
        $this->assertSame('3.5123456789', $transfer->to_exchange_rate);
        $this->assertSame($transfer->from_exchange_rate, $transfer->to_exchange_rate);
        $before = PostingBatch::count();
        $form->call('save')->assertHasNoErrors()->assertRedirect(route('money.transfers.show', $transfer->public_id));
        $form->set('fromAmount', '12.35')->call('save')->assertHasErrors('transfer')
            ->assertSee(__('check_transfer.transfer_conflict'));
        $this->assertSame(1, MoneyTransfer::count());
        $this->assertSame($before, PostingBatch::count());
    }

    #[TestWith(['incoming', 'ar'])]
    #[TestWith(['outgoing', 'en'])]
    public function test_overlong_check_identity_is_preserved_until_corrected(string $direction, string $locale): void
    {
        app()->setLocale($locale);
        $intent = $this->checkIntent($direction);
        $form = Livewire::test(CheckForm::class, ['direction' => $direction])
            ->set('partyId', $intent['party_id'])->set('currency', $intent['currency_code'])
            ->set('bankId', $intent['money_account_id'])->set('amount', '100.00')->set('rate', $intent['exchange_rate']);
        $before = PostingBatch::count();
        $identity = ['number' => str_repeat('0', 99).'7', 'bankName' => str_repeat('ب', 200), 'drawer' => str_repeat('D', 200)];
        $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR, 'UTF-8');
        foreach ($identity as $field => $value) {
            $this->assertCount(1, $page->querySelectorAll("input#money-{$field}:not([maxlength])"));
            $form->set($field, 'X'.$value);
        }

        $form->call('save')->assertHasErrors(['number' => 'max', 'bankName' => 'max', 'drawer' => 'max'])
            ->assertSeeHtml('data-form-attention');
        $errors = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR, 'UTF-8');
        $this->assertCount(1, $errors->querySelectorAll('details[open] #money-drawer'));
        foreach ($identity as $field => $value) {
            $form->assertSetStrict($field, 'X'.$value);
            $this->assertCount(1, $errors->querySelectorAll("#money-{$field}[aria-invalid=true][aria-describedby=money-{$field}-error]"));
            $this->assertCount(1, $errors->querySelectorAll("#money-{$field}-error[role=alert]"));
        }
        $this->assertSame(0, Check::count());
        $this->assertSame($before, PostingBatch::count());

        $form->set('number', $identity['number'])->set('bankName', $identity['bankName'])->set('drawer', $identity['drawer'])
            ->call('save')->assertHasNoErrors();
        $check = Check::sole();
        $this->assertSame($direction, $check->direction);
        $this->assertSame($identity['number'], $check->check_number);
        $this->assertSame($identity['bankName'], $check->bank_name);
        $this->assertSame($identity['drawer'], $check->drawer);
    }

    public function test_outgoing_check_retains_bank_and_allocations_until_currency_changes(): void
    {
        $purchase = $this->createAndPostPurchase(['currency_code' => 'USD', 'exchange_rate' => '3.50']);
        $field = 'allocations.'.$purchase->id.'.document';
        $form = Livewire::test(CheckForm::class, ['direction' => 'outgoing'])
            ->set('partyId', $this->vendor->id)->set('currency', 'USD')
            ->set('bankId', $this->usdBankAccount->id)->set('amount', '70.50')->set('rate', '3.5012345678')
            ->set('number', 'CHECK-ENTRY')->set('bankName', 'Bank')->set($field, '65.00')
            ->set('currency', 'USD')->set('partyId', $this->vendor->id)
            ->assertSet('bankId', $this->usdBankAccount->id)->assertSet('amount', '70.50')
            ->assertSet('rate', '3.5012345678')->assertSet($field, '65.00')
            ->assertDontSee(__('money.amount_cleared_for_currency'))
            ->set('currency', 'ILS')->assertSet('bankId', null)->assertSet('allocations', [])
            ->assertSet('amount', '')->assertSet('rate', '1')->assertDontSeeHtml('wire:model="rate"')
            ->assertSee(__('check_transfer.reset_outgoing'))
            ->assertSee(__('money.amount_cleared_for_currency'))->assertSet('partyId', $this->vendor->id)
            ->set('amount', '250.00')->set('currency', 'USD')->assertSet('amount', '')->assertSet('rate', '')
            ->assertSet('number', 'CHECK-ENTRY')->call('save')->assertHasErrors(['bankId', 'amount', 'rate']);
        $this->assertSame(0, Check::count());

        $form->set('bankId', $this->usdBankAccount->id)->set('amount', '70.50')->set('rate', '3.60')
            ->set($field, '65.00')->call('save')->assertHasNoErrors();
        $this->assertSame('3.6000000000', Check::sole()->exchange_rate);
    }

    #[DataProvider('locales')]
    public function test_registers_and_details_show_frozen_directional_facts_without_writes(string $locale): void
    {
        app()->setLocale($locale);
        $transfer = $this->transfer();
        $check = $this->check('outgoing');
        $from = $this->usdCashAccount->displayName();
        $to = $this->ilsCashAccount->displayName();
        $this->usdCashAccount->update(['name_ar' => 'اسم جديد', 'name_en' => 'New account name']);
        $before = PostingBatch::count();
        foreach ([Livewire::test(TransferIndex::class), Livewire::test(TransferDetail::class, ['publicId' => $transfer->public_id])] as $page) {
            $page->assertSee($transfer->transfer_number)->assertSee(__('money.posted'))
                ->assertSeeHtmlInOrder([__('money.from_account'), $from, '10.50 USD', __('money.to_account'), $to, '37.80 ILS'])
                ->assertDontSee($this->usdCashAccount->displayName());
        }
        $query = ['q' => $check->check_number, 'flow' => 'outgoing', 'per_page' => '100'];
        $register = Livewire::test(CheckIndex::class)->set('search', $check->check_number)
            ->set('direction', 'outgoing')->set('perPage', 100);
        $register->assertSeeHtml('href="'.e(route('money.checks.show', ['publicId' => $check->public_id] + $query)).'"');
        $detail = Livewire::withQueryParams($query)->test(CheckDetail::class, ['publicId' => $check->public_id]);
        $detail->assertSeeHtml('href="'.e(route('money.checks.index', $query)).'#money-'.$check->public_id.'"')
            ->assertSee($this->usdBankAccount->displayName())->assertSee(__('check_transfer.clear_outgoing'));
        foreach ([$register, $detail] as $page) {
            $page->assertSee([$check->partyDisplayName(), __('money.outgoing'), __('money.issued'), '2026-10-03'])
                ->assertSeeHtml('<bdi dir="ltr" class="font-mono tabular-nums">100.00 USD</bdi>');
        }
        $this->assertSame($before, PostingBatch::count());
    }

    public function test_check_deposit_is_separate_from_settlement_and_only_clearance_moves_the_bank(): void
    {
        $bank = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'ILS', 'name_ar' => 'بنك الشيكل',
        ]);
        $check = app(ReceiveCheckAction::class)->execute($this->company, $this->owner,
            array_replace($this->checkIntent(), ['currency_code' => 'ILS', 'exchange_rate' => '1']));
        $before = PostingBatch::count();
        $detail = Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])
            ->assertSeeHtml('wire:confirm="'.__('check_transfer.deposit_confirm').'"')
            ->assertSeeHtml('href="'.route('payments.show', $check->customerPayment()->sole()->public_id).'"')
            ->set('eventDate', '2026-10-02')->set('bankId', $bank->id)->call('recordTransition', 'deposit')
            ->assertHasNoErrors()->assertSee(__('money.deposited'))->assertSee($bank->displayName())
            ->assertDontSeeHtml('wire:model="rate"')->assertSee(__('check_transfer.clear_incoming'))
            ->call('recordTransition', 'clear')->assertHasErrors('eventDate');
        $this->assertSame($before, PostingBatch::count());
        $detail->set('eventDate', '2026-10-03')->set('rate', '8')->call('recordTransition', 'clear')
            ->assertHasNoErrors()->assertSee(__('money.cleared'))->assertSee(__('check_transfer.undo_cleared'))
            ->assertDontSeeHtml("recordTransition('cancel')");
        $this->assertSame('1.0000000000', $check->events()->where('event_type', 'clear')->sole()->exchange_rate);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public function test_read_only_access_excludes_unpermitted_sources_actions_and_financial_results(): void
    {
        $transfer = $this->transfer();
        $check = $this->check();
        $outgoing = $this->check('outgoing');
        $receipt = $check->customerPayment()->sole();
        $this->event($check, 'deposit');
        $this->activate($this->customActor(['money.transfer.view', 'money.check.view']));

        Livewire::test(CheckIndex::class)->assertSee($check->check_number)->assertDontSee($outgoing->check_number)
            ->assertDontSeeHtml(route('money.checks.create', 'incoming'));
        Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])->assertDontSeeHtml($receipt->public_id)
            ->assertDontSee($this->usdBankAccount->displayName())
            ->assertDontSeeHtml('recordTransition')->call('recordTransition', 'cancel')->assertForbidden();
        Livewire::test(CheckDetail::class, ['publicId' => $outgoing->public_id])->assertForbidden();
        Livewire::test(TransferIndex::class)->assertDontSeeHtml(route('money.transfers.create'));
        Livewire::test(TransferDetail::class, ['publicId' => $transfer->public_id])
            ->assertDontSee(__('money.realized_fx'))->assertDontSeeHtml('openReversalReview')
            ->call('openReversalReview')->assertForbidden();
        Livewire::test(TransferForm::class)->assertForbidden();
        Livewire::test(CheckForm::class, ['direction' => 'incoming'])->assertForbidden();
        $this->assertFalse($transfer->fresh()->is_reversed);
        $this->assertSame('deposited', $check->fresh()->status);
    }

    public function test_transfer_reversal_requires_the_existing_review_and_preserves_original_direction(): void
    {
        $this->travelTo(Carbon::parse('2026-10-04 12:00:00', $this->company->timezone));
        $transfer = $this->transfer();
        $detail = Livewire::test(TransferDetail::class, ['publicId' => $transfer->public_id])
            ->assertSeeHtml('wire:click="openReversalReview"')->call('openReversalReview')
            ->assertSee(__('standalone.effect_transfer'))->assertSeeHtml('wire:submit="confirmReversalReview"');
        $this->assertFalse($transfer->fresh()->is_reversed);
        $detail->call('confirmReversalReview')->assertHasNoErrors()->assertSee(__('money.reversed'))
            ->assertSee(__('check_transfer.reversal_date'))->assertDontSeeHtml('wire:click="openReversalReview"')
            ->assertSeeHtmlInOrder(['10.50 USD', '37.80 ILS']);
        $this->assertTrue($transfer->fresh()->is_reversed);
    }

    public function test_create_only_operator_can_correct_an_invalid_transfer_without_opening_restricted_history(): void
    {
        $this->activate($this->customActor(['money.transfer.create']));
        $form = Livewire::test(TransferForm::class)
            ->assertDontSeeHtml(route('money.transfers.index').'"')
            ->set('fromId', $this->usdCashAccount->id)->set('toId', $this->usdCashAccount->id)
            ->set('fromAmount', '4.555')->set('fromRate', '3.50')
            ->call('save')->assertHasErrors(['toId', 'fromAmount'])
            ->assertSet('fromAmount', '4.555')->assertSee(__('check_transfer.different_accounts'));
        $this->assertSame(0, MoneyTransfer::count());

        $form->set('toId', $this->usdBankAccount->id)->set('fromAmount', '4.55')
            ->call('save')->assertHasNoErrors()->assertNoRedirect()->assertSee(__('check_transfer.recorded'))
            ->assertDontSeeHtml('wire:submit="save"')->assertDontSeeHtml(MoneyTransfer::sole()->public_id);
    }
}
