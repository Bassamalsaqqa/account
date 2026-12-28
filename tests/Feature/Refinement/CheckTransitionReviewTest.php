<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Money\TransitionCheckAction;
use App\Livewire\Pages\Money\CheckDetail;
use App\Models\PostingBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase6\Phase6TestCase;

class CheckTransitionReviewTest extends Phase6TestCase
{
    public function test_same_day_clearance_requires_a_fresh_return_confirmation_for_both_reversals(): void
    {
        $check = $this->check();
        $this->event($check, 'deposit');
        $date = '2026-10-03';
        $review = Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])
            ->set('eventDate', $date)->set('notes', 'Bank returned check')
            ->assertSee(__('money.deposited'))->assertSee(__('check_transfer.undo'))
            ->assertSeeHtml('wire:confirm="'.__('check_transfer.return_confirm').'"')
            ->assertDontSee(__('check_transfer.undo_cleared'));
        $key = $review->get('requestKey');

        $operator = $this->customActor(['money.check.view', 'money.check.incoming.manage']);
        $this->activate($operator);
        Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])
            ->set('eventDate', $date)->set('rate', '3.60')->call('recordTransition', 'clear')
            ->assertHasNoErrors()->assertSee(__('money.cleared'));
        $clear = $check->events()->where('event_type', 'clear')->sole();
        $this->assertSame($operator->id, $clear->actor_id);

        $this->activate($this->owner);
        $before = $this->history();
        $batches = PostingBatch::count();
        $review->call('recordTransition', 'return');
        $this->assertSame('cleared', $check->fresh()->status);
        $this->assertFalse($check->customerPayment()->sole()->is_reversed);
        $this->assertSame($before, $this->history());
        $review->assertHasErrors('check')->assertSee(__('check_transfer.status_changed'))
            ->assertSet('requestKey', $key)->assertSet('eventDate', $date)->assertSet('notes', 'Bank returned check')
            ->assertSee(__('check_transfer.undo_cleared'))
            ->assertSeeHtml('wire:confirm="'.__('check_transfer.return_cleared_confirm').'"')
            ->assertDontSeeHtml('wire:confirm="'.__('check_transfer.return_confirm').'"');

        $review->call('recordTransition', 'return')->assertHasNoErrors()->assertSee(__('money.returned'));
        $return = $check->events()->where('event_type', 'return')->sole();
        $receipt = $check->customerPayment()->sole();
        $this->assertSame('returned', $check->fresh()->status);
        $this->assertSame('cleared', $return->from_status);
        $this->assertSame($key, $return->idempotency_key);
        $this->assertTrue($receipt->is_reversed);
        $this->assertSame($batches + 2, PostingBatch::count());
        $this->assertSame($clear->posting_batch_id, PostingBatch::findOrFail($return->reversal_posting_batch_id)->reversal_of_id);
        $this->assertSame($receipt->posting_batch_id, PostingBatch::findOrFail($return->payment_reversal_posting_batch_id)->reversal_of_id);

        $after = $this->history();
        $replay = app(TransitionCheckAction::class)->execute($check->fresh(), $this->owner, [
            'event_type' => 'return', 'event_date' => $date, 'notes' => 'Bank returned check', 'idempotency_key' => $key,
        ], 'cleared');
        $this->assertSame($return->id, $replay->id);
        $this->assertSame($after, $this->history());
    }

    public function test_the_original_page_can_retry_an_exact_deposit_after_a_lost_response(): void
    {
        $check = $this->check();
        $page = Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])
            ->set('eventDate', '2026-10-03')->set('bankId', $this->usdBankAccount->id);
        $key = $page->get('requestKey');
        app(TransitionCheckAction::class)->execute($check, $this->owner, [
            'event_type' => 'deposit', 'event_date' => '2026-10-03', 'money_account_id' => $this->usdBankAccount->id,
            'idempotency_key' => $key,
        ]);

        $before = $this->history();
        $page->call('recordTransition', 'deposit')->assertHasNoErrors()->assertSee(__('money.deposited'));
        $this->assertNotSame($key, $page->get('requestKey'));
        $this->assertSame($before, $this->history());
    }

    public static function staleTransitions(): array
    {
        return [
            'deposit after deposit' => ['deposit', 'deposit'],
            'cancel after deposit' => ['cancel', 'deposit'],
            'clear after return' => ['clear', 'return'],
        ];
    }

    #[DataProvider('staleTransitions')]
    public function test_other_transitions_require_the_status_shown_on_the_page(string $requested, string $intervening): void
    {
        $check = $this->check();
        if ($requested === 'clear') {
            $this->event($check, 'deposit');
        }
        $page = Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])
            ->set('eventDate', '2026-10-03')->set('bankId', $this->usdBankAccount->id)->set('rate', '3.60');
        $this->event($check->fresh(), $intervening);
        $before = $this->history();
        $page->call('recordTransition', $requested)->assertHasErrors('check')->assertSee(__('check_transfer.status_changed'));
        $this->assertSame($before, $this->history());
    }

    public function test_review_is_checked_against_the_locked_check_even_if_the_supplied_model_still_matches(): void
    {
        $check = $this->check();
        $this->event($check, 'deposit');
        $reviewed = $check->fresh();
        $this->event($reviewed, 'clear');
        $this->assertSame('deposited', $reviewed->status);

        $before = $this->history();
        try {
            app(TransitionCheckAction::class)->execute($reviewed, $this->owner, [
                'event_type' => 'return', 'event_date' => '2026-10-03', 'idempotency_key' => 'stale-review',
            ], $reviewed->status);
            $this->fail('Clearance changed the effects of the reviewed return.');
        } catch (ValidationException $exception) {
            $this->assertSame(['check' => [__('check_transfer.status_changed')]], $exception->errors());
        }
        $this->assertSame($before, $this->history());
    }

    public function test_the_browser_cannot_replace_the_reviewed_status(): void
    {
        $page = Livewire::test(CheckDetail::class, ['publicId' => $this->check()->public_id]);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('reviewedStatus', 'cleared');
    }

    private function history(): array
    {
        $history = [];
        foreach (['checks', 'check_events', 'customer_payments', 'posting_batches', 'posting_lines', 'audit_events'] as $table) {
            $history[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $history;
    }
}
