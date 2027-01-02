<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Livewire\Pages\Expenses\ExpenseDetail;
use App\Livewire\Pages\Money\TransferDetail;
use App\Livewire\Pages\Payroll\EmployeeDetail;
use App\Livewire\Pages\Sales\PaymentDetail;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

class StandaloneReversalReviewTest extends Phase7TestCase
{
    public function test_standalone_reversal_dispatch_is_not_a_public_livewire_action(): void
    {
        foreach ([
            PaymentDetail::class,
            \App\Livewire\Pages\Purchasing\PaymentDetail::class,
            TransferDetail::class,
            ExpenseDetail::class,
            EmployeeDetail::class,
        ] as $page) {
            $handler = new \ReflectionMethod($page, 'applyReviewedReversal');
            $this->assertTrue($handler->isProtected(), $page);
            $this->assertFalse($handler->isAbstract(), $page);
        }
    }

    public function test_expense_review_is_read_only_then_confirms_canonical_inverse(): void
    {
        $expense = app(PostExpenseAction::class)->execute($this->company, $this->owner, [
            'category_id' => $this->operatingCategory->id, 'expense_date' => '2026-10-02',
            'classification' => 'operating', 'description' => 'Review expense', 'currency_code' => 'ILS',
            'amount' => '80', 'exchange_rate' => '1', 'payment_method' => 'cash',
            'money_account_id' => $this->cashAccount->id, 'idempotency_key' => 'review-expense',
        ]);
        $page = Livewire::test(ExpenseDetail::class, ['publicId' => $expense->public_id])
            ->call('openReversalReview')->assertHasNoErrors()->assertSee('80.00')->assertDontSee('wire:confirm=', false);
        $this->assertSame('posted', $expense->fresh()->status);
        $page->set('reversalReason', 'Correct expense')->set('reversalDate', '2026-10-03')
            ->call('confirmReversalReview')->assertHasNoErrors();
        $this->assertSame('reversed', $expense->fresh()->status);
        $this->assertNotNull($expense->fresh()->reversal_posting_batch_id);
    }

    public function test_salary_payment_in_another_tab_blocks_the_open_review(): void
    {
        $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'recognition_date' => '2026-09-30',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'currency_code' => 'USD',
            'exchange_rate' => '3.5', 'base_salary' => '100', 'idempotency_key' => 'unpaid-salary',
        ]);
        $page = Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])
            ->call('openReversalReview', 'salary', $entry->id)
            ->assertSet('reversalReview.blocked', false)->assertSee(__('standalone.fields.salary_decrease'));
        $payment = app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'payment_date' => '2026-10-03',
            'currency_code' => 'USD', 'amount' => '25', 'exchange_rate' => '3.5',
            'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id,
            'allocations' => [['salary_entry_id' => $entry->id, 'allocated_amount' => '25']],
            'idempotency_key' => 'partial-salary',
        ]);
        $page->call('$refresh')->assertSet('reversalReview.blocked', true)
            ->assertSee(__('payroll.cannot_reverse_entry_has_payments'))->assertDontSee(__('standalone.fields.salary_decrease'))
            ->assertSee(__('standalone.fields.payroll_applied'))->assertSee('25.00 USD')
            ->assertDontSeeHtml('wire:submit="confirmReversalReview"')
            ->call('confirmReversalReview')->assertHasErrors('review');
        $this->assertSame('posted', $entry->fresh()->status);

        $page->call('openReversalReview', 'salary', $entry->id);
        $rows = $page->get('reversalReview.rows');
        $this->assertSame([$entry->salary_number], array_column($rows, 'salary_number'));
        $this->assertSame([$payment->payment_number], array_column($rows, 'payment_number'));
        $this->assertCount(1, array_column($rows, 'allocated_amount'));
        $this->assertSame('active', collect($rows)->firstWhere('payment_number', $payment->payment_number)['allocation_status']);

        $page->call('openReversalReview', 'salary_payment', $payment->id)
            ->assertSee(__('standalone.fields.allocation_status'))->assertSee('25.00 USD');
        $rows = $page->get('reversalReview.rows');
        $this->assertSame([$payment->payment_number], array_column($rows, 'payment_number'));
        $this->assertSame([$entry->salary_number], array_column($rows, 'salary_number'));
        $this->assertCount(1, array_column($rows, 'allocated_amount'));
    }

    public function test_salary_review_lists_advance_and_releases_it_before_advance_reversal(): void
    {
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'advance_date' => '2026-09-15', 'currency_code' => 'USD',
            'amount' => '20', 'exchange_rate' => '3.5', 'payment_method' => 'cash',
            'money_account_id' => $this->usdCashAccount->id, 'idempotency_key' => 'review-advance',
        ]);
        $olderTab = Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])
            ->call('openReversalReview', 'advance', $advance->id)
            ->assertSet('reversalReview.blocked', false)
            ->set('reversalReason', 'Correct advance')
            ->set('reversalDate', '2026-10-03');
        $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'recognition_date' => '2026-09-30',
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'currency_code' => 'USD',
            'exchange_rate' => '3.5', 'base_salary' => '100',
            'advances' => [['advance_id' => $advance->id, 'allocated_amount' => '20']], 'idempotency_key' => 'review-salary',
        ]);
        $originalDigest = $olderTab->get('reversalReview.digest');
        $olderTab->call('$refresh')->assertSet('reversalReview.blocked', true)
            ->assertSet('reversalReview.digest', $originalDigest)
            ->assertSee(__('standalone.blocked'))->assertDontSee(__('standalone.fields.account_increase'))
            ->call('confirmReversalReview')->assertHasErrors('review')->assertSee(__('standalone.stale'))
            ->assertSet('reversalReview.blocked', true);
        $this->assertSame('posted', $advance->fresh()->status);

        $page = Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])
            ->call('openReversalReview', 'advance', $advance->id)->assertSet('reversalReview.blocked', true)
            ->call('confirmReversalReview')->assertHasErrors('review');
        $this->assertSame('posted', $advance->fresh()->status);
        $rows = $page->get('reversalReview.rows');
        $this->assertSame([$advance->advance_number], array_column($rows, 'advance_number'));
        $this->assertSame([$entry->salary_number], array_column($rows, 'salary_number'));
        $page->call('openReversalReview', 'salary', $entry->id)
            ->set('reversalDate', '2026-10-04')
            ->call('confirmReversalReview')->assertHasErrors('reversalReason')
            ->assertSet('reversalDate', '2026-10-04')
            ->set('reversalReason', 'Cancelled salary correction')
            ->call('closeReversalReview')->assertSet('reversalReason', '')->assertSet('reversalDate', '')
            ->call('openReversalReview', 'advance', $advance->id)
            ->assertSet('reversalReason', '')
            ->assertSet('reversalDate', now($this->company->timezone)->toDateString())
            ->set('reversalReason', 'Different record');
        $secondTab = Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])
            ->call('openReversalReview', 'salary', $entry->id)
            ->assertSet('reversalReview.blocked', false);
        $page->call('openReversalReview', 'salary', $entry->id)->assertSee($advance->advance_number)
            ->assertSet('reversalReason', '')
            ->assertSee($entry->salary_number)->assertSet('reversalReview.blocked', false);
        $rows = $page->get('reversalReview.rows');
        $this->assertSame([$entry->salary_number], array_column($rows, 'salary_number'));
        $this->assertSame([$advance->advance_number], array_column($rows, 'advance_number'));
        $page->set('reversalReason', 'Correct salary')->set('reversalDate', '2026-10-03')
            ->call('confirmReversalReview')->assertHasNoErrors();
        $this->assertSame('reversed', $entry->fresh()->status);
        $batch = $entry->fresh()->reversal_posting_batch_id;
        $secondTab->call('$refresh')->assertSet('reversalReview.blocked', true)
            ->assertSee(__('standalone.already_reversed'))->assertDontSee(__('standalone.blocked'))
            ->assertDontSee(__('standalone.fields.salary_decrease'))->assertDontSeeHtml('id="review-reason"')
            ->assertDontSeeHtml('wire:submit="confirmReversalReview"')
            ->call('confirmReversalReview')->assertHasErrors('review')->assertSee(__('standalone.already_reversed'))
            ->assertDontSee(__('standalone.stale'));
        $this->assertNotNull($batch);
        $this->assertSame($batch, $entry->fresh()->reversal_posting_batch_id);
        $page->call('openReversalReview', 'advance', $advance->id)->assertSet('reversalReview.blocked', false)
            ->set('reversalReason', 'Correct advance')->call('confirmReversalReview')->assertHasNoErrors();
        $this->assertSame('reversed', $advance->fresh()->status);

        $page->call('openReversalReview', 'advance', $advance->id)
            ->assertSee($entry->salary_number)->assertSee(__('standalone.fields.allocation_reversed_at'));
        $linked = collect($page->get('reversalReview.rows'))->firstWhere('salary_number', $entry->salary_number);
        $this->assertSame((string) $entry->fresh()->reversed_at, $linked['reversed_at']);
        $this->assertSame((string) $entry->advanceAllocations()->sole()->reversed_at, $linked['allocation_reversed_at']);

        $this->owner->roles()->firstOrFail()->revokePermissionTo('payroll.salary.view');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $page->call('$refresh')->assertSee($advance->advance_number)->assertDontSee($entry->salary_number);
        $this->assertSame([], array_column($page->get('reversalReview.rows'), 'salary_number'));
        $this->assertStringNotContainsString($entry->salary_number, json_encode($page->snapshot, JSON_THROW_ON_ERROR));
    }
}
