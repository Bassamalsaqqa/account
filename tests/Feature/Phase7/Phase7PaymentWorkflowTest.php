<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Actions\Payroll\PostSalaryEntryAction;
use App\Livewire\Pages\Expenses\ExpenseForm;
use App\Livewire\Pages\Money\CheckDetail;
use App\Livewire\Pages\Payroll\EmployeeAdvanceForm;
use App\Livewire\Pages\Payroll\EmployeeDetail;
use App\Livewire\Pages\Payroll\SalaryPaymentForm;
use App\Models\Check;
use App\Models\Expense;
use App\Models\PostingBatch;
use App\Models\PostingLine;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\Phase7\Phase7History;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;

final class Phase7PaymentWorkflowTest extends Phase7TestCase
{
    private function paymentOperator(): User
    {
        $user = User::factory()->create();
        $this->company->users()->attach($user->id, ['status' => 'active', 'is_owner' => false]);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Payment operator', 'guard_name' => 'web']);
        $role->givePermissionTo(['money.expense.manage', 'employees.view', 'payroll.salary.view', 'payroll.salary.pay', 'payroll.advance.manage']);
        $user->assignRole($role);

        return $user;
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_payment_options_follow_outgoing_check_authority(string $locale): void
    {
        app()->setLocale($locale);
        $operator = $this->paymentOperator();
        foreach ([ExpenseForm::class, EmployeeAdvanceForm::class, SalaryPaymentForm::class] as $component) {
            $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
            $this->actingAs($this->owner);
            Livewire::test($component, $params)->assertSeeHtml('value="check"');
            $this->actingAs($operator);
            Livewire::test($component, $params)->assertSeeHtml('value="cash"')->assertSeeHtml('value="bank"')
                ->assertDontSeeHtml('value="check"')->set('paymentMethod', 'check')->assertForbidden();
        }
        $this->assertSame(0, Check::count());
    }

    #[DataProvider('locales')]
    public function test_deactivated_category_preserves_expense_for_correction(string $locale): void
    {
        app()->setLocale($locale);
        $before = PostingLine::count();
        $form = Livewire::test(ExpenseForm::class)->set('categoryId', $this->operatingCategory->id)
            ->set('description', 'Utility bill')->set('expenseDate', '2026-10-02')->set('amount', '12.50')
            ->set('currencyCode', 'ILS')->set('paymentMethod', 'cash')->set('moneyAccountId', $this->cashAccount->id);
        $this->operatingCategory->update(['active' => false]);
        $form->call('save')->assertHasErrors('categoryId')->assertHasNoErrors('payment')
            ->assertSee(__('expenses.category_unavailable', [], $locale))->assertSet('description', 'Utility bill')->assertSet('amount', '12.50');
        $this->assertSame(0, Expense::count());
        $this->assertSame($before, PostingLine::count());
    }

    public static function checkRoles(): iterable
    {
        foreach ([ExpenseForm::class, EmployeeAdvanceForm::class, SalaryPaymentForm::class] as $component) {
            foreach (['en', 'ar'] as $locale) {
                foreach ([false, true] as $view) {
                    yield [$component, $locale, $view];
                }
            }
        }
    }

    #[DataProvider('checkRoles')]
    public function test_check_completion_respects_view_permission(string $component, string $locale, bool $view): void
    {
        app()->setLocale($locale);
        $operator = $this->paymentOperator();
        $role = $operator->roles()->sole();
        $role->givePermissionTo('money.check.outgoing.manage');
        if ($view) {
            $role->givePermissionTo('money.check.view');
            if ($component === ExpenseForm::class) {
                $role->givePermissionTo('money.expense.view');
            }
        }
        if ($component === SalaryPaymentForm::class) {
            $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, ['employee_id' => $this->employee->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'recognition_date' => '2026-10-01', 'currency_code' => 'USD', 'exchange_rate' => '3.5', 'base_salary' => '100', 'idempotency_key' => 'ui-salary']);
        }
        $before = PostingBatch::count();
        $this->actingAs($operator);
        $form = Livewire::test($component, $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id])
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5')->set('paymentMethod', 'check')
            ->set('checkNumber', 'QA-ISSUE')->set('bankName', 'QA Bank')->set('dueDate', '2026-10-03')->set('drawnMoneyAccountId', $this->usdBankAccount->id);
        if ($component === ExpenseForm::class) {
            $form->set('categoryId', $this->operatingCategory->id)->set('description', 'Utilities')->set('payeeName', 'Provider')->set('expenseDate', '2026-10-02')->set('amount', '50');
        } elseif ($component === EmployeeAdvanceForm::class) {
            $form->set('advanceDate', '2026-10-02')->set('amount', '50');
        } else {
            $form->set('paymentDate', '2026-10-02')->set('entryAllocations.'.$entry->id, '50');
        }
        if ($component !== ExpenseForm::class) {
            $form->set('exchangeRate', '3.51234567891')->call('save')->assertHasErrors('exchangeRate')
                ->assertSee(__('payroll.rate_precision', ['scale' => 10], $locale));
            $this->assertSame(0, Check::count());
            $this->assertSame($before, PostingBatch::count());
            $form->set('exchangeRate', '.5123456789');
        }
        $form->call('save')->assertHasNoErrors();
        $check = Check::sole();
        if ($component !== ExpenseForm::class) {
            $this->assertSame('0.5123456789', $check->exchange_rate);
        }
        $this->assertSame($before + 1, PostingBatch::count());
        $url = route('money.checks.show', $check->public_id);
        if ($view) {
            $form->assertRedirect($url);

            return;
        }
        Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])->assertForbidden();
        [$route, $label] = match ($component) {
            ExpenseForm::class => ['expenses.create', 'expenses.create_expense'],
            EmployeeAdvanceForm::class => ['payroll.advances.create', 'payroll.create_advance'],
            SalaryPaymentForm::class => ['payroll.salary-payments.create', 'payroll.create_salary_payment'],
        };
        $form->assertNoRedirect()->assertSee(__('money.check_recorded', [], $locale))
            ->assertSeeHtml('href="'.route($route).'"')->assertSee(__($label, [], $locale))
            ->assertDontSee(__('money.record_another_check', [], $locale))
            ->assertDontSee($check->public_id)->assertDontSee('QA-ISSUE')->assertDontSeeHtml('wire:submit');
        $form->call('save')->assertNoRedirect()->assertHasNoErrors();
        $this->assertSame(1, Check::count());
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public static function methods(): array
    {
        return [['cash'], ['bank'], ['check']];
    }

    #[DataProvider('methods')]
    public function test_expense_operator_without_expense_view_can_finish_without_seeing_the_record(string $method): void
    {
        $operator = $this->paymentOperator();
        $operator->roles()->sole()->givePermissionTo(['money.check.outgoing.manage', 'money.check.view']);
        $this->actingAs($operator);
        $before = PostingBatch::count();
        $form = Livewire::test(ExpenseForm::class)->assertSeeHtml('href="'.route('dashboard').'"')
            ->assertDontSeeHtml('href="'.route('expenses.index').'"')
            ->set('categoryId', $this->operatingCategory->id)->set('description', 'Utilities')
            ->set('payeeName', 'Provider')->set('expenseDate', '2026-10-02')->set('amount', '50')
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5')->set('paymentMethod', $method);
        if ($method === 'check') {
            $form->set('checkNumber', 'QA-ISSUE')->set('bankName', 'QA Bank')->set('dueDate', '2026-10-03')
                ->set('drawnMoneyAccountId', $this->usdBankAccount->id);
        } else {
            $form->set('moneyAccountId', ($method === 'cash' ? $this->usdCashAccount : $this->usdBankAccount)->id);
        }
        $form->call('save')->assertHasNoErrors()->assertNoRedirect()
            ->assertSee(__($method === 'check' ? 'money.check_recorded' : 'expenses.created_successfully'))
            ->assertSeeHtml('href="'.route('expenses.create').'"')->assertDontSeeHtml('wire:submit')
            ->assertDontSee(Expense::sole()->public_id);
        $this->get(route('expenses.create'))->assertOk();
        $form->call('save')->assertNoRedirect()->assertHasNoErrors();
        $this->assertSame(1, Expense::count());
        $this->assertSame($method === 'check' ? 1 : 0, Check::count());
        $this->assertSame($before + 1, PostingBatch::count());
    }

    #[DataProvider('methods')]
    public function test_salary_form_posts_partial_payment_in_each_method_then_reverses_coherently(string $method): void
    {
        $entry = app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, ['employee_id' => $this->employee->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'recognition_date' => '2026-10-01', 'currency_code' => 'USD', 'exchange_rate' => '3.5', 'base_salary' => '100', 'idempotency_key' => 'ui-salary']);
        $account = $method === 'cash' ? $this->usdCashAccount : $this->usdBankAccount;
        $form = Livewire::test(SalaryPaymentForm::class, ['employee' => $this->employee->public_id])->set('currencyCode', 'USD')->set('exchangeRate', '3.6')->set('paymentDate', '2026-10-02')->set('paymentMethod', $method)->set('moneyAccountId', $account->id)->set('entryAllocations.'.$entry->id, '50');
        if ($method === 'check') {
            $form->set('checkNumber', 'UI-SALARY')->set('bankName', 'QA Bank')->set('dueDate', '2026-10-03')->set('drawnMoneyAccountId', $account->id);
        }
        $form->call('save')->assertHasNoErrors();
        $payment = SalaryPayment::sole();
        $this->assertSame('50.000000', $payment->amount);
        $this->assertSame('180.000000', $payment->base_amount);
        $this->assertSame($method, $payment->payment_method);
        $this->assertSame('50.000000', (string) $entry->fresh()->getRemainingPayableAmount());
        $allocation = $payment->allocations()->sole();
        $this->assertSame('175.000000', $allocation->salary_book_relief_base);
        $this->assertSame('5.000000', $allocation->realized_fx_gain_loss_base);
        app(Phase7History::class)->validate($payment);
        Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])->set('tab', 'statement')->assertDontSee('money.reverse')->assertDontSee('expenses.reverse');
        if ($method === 'check') {
            $check = Check::sole();
            $url = route('money.checks.show', $check->public_id);
            foreach (['en', 'ar'] as $locale) {
                app()->setLocale($locale);
                Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])->set('tab', 'statement')
                    ->assertSeeHtml('href="'.$url.'"')->assertSee('UI-SALARY')->assertSee(__('money.issued', [], $locale))
                    ->assertDontSee(__('payroll.reverse_payment'));
            }
            $this->actingAs($this->paymentOperator());
            Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])->set('tab', 'statement')
                ->assertSee($payment->payment_number)->assertDontSee($check->public_id)->assertDontSee('UI-SALARY');
            $this->actingAs($this->owner);
            Livewire::test(CheckDetail::class, ['publicId' => $check->public_id])->set('eventDate', '2026-10-03')->set('notes', 'Cancel salary check')->call('recordTransition', 'cancel')->assertHasNoErrors();
            $this->assertSame('cancelled', $check->fresh()->status);
            Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])->set('tab', 'statement')
                ->assertSeeHtml('href="'.$url.'"')->assertSee(__('money.cancelled'));
        } else {
            Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])->set('reversalReason', 'Correct salary payment')->set('reversalDate', '2026-10-03')->call('openReversalReview', 'salary_payment', $payment->id)->call('confirmReversalReview')->assertHasNoErrors();
        }
        $this->assertSame('reversed', $payment->fresh()->status);
        $this->assertSame('100.000000', (string) $entry->fresh()->getRemainingPayableAmount());
        app(Phase7History::class)->validate($payment->fresh());
    }

    public function test_rejected_expense_upload_leaves_no_private_or_financial_orphan(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf');
        $before = PostingLine::count();
        Livewire::test(ExpenseForm::class)->set('categoryId', $this->operatingCategory->id)->set('description', 'Invalid precision receipt')->set('expenseDate', '2026-10-02')->set('amount', '1.001')->set('currencyCode', 'ILS')->set('paymentMethod', 'cash')->set('moneyAccountId', $this->cashAccount->id)->set('attachment', $file)->call('save')->assertHasErrors('payment');
        $this->assertSame(0, Expense::count());
        $this->assertSame($before, PostingLine::count());
        $this->assertSame([], Storage::disk('local')->allFiles('expenses/'.$this->company->id));
    }
}
