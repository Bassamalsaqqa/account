<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Actions\Payroll\PostSalaryEntryAction;
use App\Actions\Payroll\PostSalaryPaymentAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Livewire\Pages\Expenses\ExpenseDetail;
use App\Livewire\Pages\Expenses\ExpenseForm;
use App\Livewire\Pages\Payroll\EmployeeAdvanceForm;
use App\Livewire\Pages\Payroll\EmployeeDetail;
use App\Livewire\Pages\Payroll\EmployeeForm;
use App\Livewire\Pages\Payroll\SalaryEntryForm;
use App\Livewire\Pages\Payroll\SalaryPaymentForm;
use App\Models\Check;
use App\Models\EmployeeAdvance;
use App\Models\Expense;
use App\Models\MoneyAccount;
use App\Models\PostingBatch;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use Dom\HTMLDocument;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase7\Phase7TestCase;

final class ExpensePayrollWorkflowTest extends Phase7TestCase
{
    public static function outgoingForms(): array
    {
        return [[ExpenseForm::class], [EmployeeAdvanceForm::class], [SalaryPaymentForm::class]];
    }

    #[DataProvider('outgoingForms')]
    public function test_compatible_account_and_exact_inputs_survive_until_currency_changes(string $component): void
    {
        $secondBank = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'حساب ثانٍ',
        ]);
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $amount = $component === SalaryPaymentForm::class ? 'entryAllocations.'.$this->salary()->id : 'amount';
        $before = PostingBatch::count();

        $form = Livewire::test($component, $params)
            ->set('currencyCode', 'USD')->set('paymentMethod', 'bank')
            ->set('moneyAccountId', $secondBank->id)->set($amount, '24.50')->set('exchangeRate', '3.4567890123')
            ->set('paymentMethod', 'check')->assertSet('drawnMoneyAccountId', $secondBank->id)->assertSet('moneyAccountId', null)
            ->set('paymentMethod', 'bank')->assertSet('drawnMoneyAccountId', null)
            ->set('currencyCode', 'USD')->assertSet('moneyAccountId', $secondBank->id)
            ->assertSet($amount, '24.50')->assertSet('exchangeRate', '3.4567890123')
            ->set('paymentMethod', 'cash')->assertSet('moneyAccountId', $this->usdCashAccount->id)
            ->set('currencyCode', 'JOD')->assertSet('moneyAccountId', $this->jodCashAccount->id)
            ->assertSet('exchangeRate', '')->assertSee(__('expenses.renew_rate'));

        if ($component === SalaryPaymentForm::class) {
            $form->assertSet('entryAllocations', [])->assertSee(__('payroll.choose_allocations'));
        } else {
            $form->assertSet('amount', '24.50')->assertSee(__('expenses.review_currency'));
        }
        $form->call('save')->assertHasErrors(['exchangeRate' => 'required'])
            ->set('currencyCode', 'ILS')->assertSet('exchangeRate', '1')
            ->assertDontSeeHtml('wire:model="exchangeRate"')->assertHasNoErrors('exchangeRate');
        $this->assertSame($before, PostingBatch::count());
    }

    #[DataProvider('outgoingForms')]
    public function test_a_batched_bank_choice_for_a_check_cannot_be_replaced_with_the_first_eligible_account(string $component): void
    {
        $bank = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'بنك المحل',
        ]);
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $batch = ['paymentMethod' => 'check', 'drawnMoneyAccountId' => $bank->id];
        foreach ([$batch, array_reverse($batch, true)] as $changes) {
            Livewire::test($component, $params)->set('currencyCode', 'USD')
                ->set('paymentMethod', 'cash')->set('moneyAccountId', $this->usdCashAccount->id)
                ->update([], $changes)->assertSetStrict('drawnMoneyAccountId', $bank->id)
                ->assertSetStrict('moneyAccountId', null)
                ->update([], ['moneyAccountId' => null, 'paymentMethod' => 'bank'])
                ->assertSetStrict('moneyAccountId', null)->assertSetStrict('drawnMoneyAccountId', null)
                ->update([], ['paymentMethod' => 'check', 'drawnMoneyAccountId' => $this->usdCashAccount->id])
                ->assertSetStrict('drawnMoneyAccountId', null);
        }
    }

    #[DataProvider('outgoingForms')]
    public function test_a_bundled_save_waits_for_a_suggested_bank_and_never_picks_between_banks(string $component): void
    {
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $form = Livewire::test($component, $params)->set('currencyCode', 'USD')->set('exchangeRate', '3.5')
            ->assertSet('paymentMethod', 'cash')->assertSet('moneyAccountId', $this->usdCashAccount->id);
        if ($component === SalaryPaymentForm::class) {
            $form->set('paymentDate', '2026-10-02')->set('entryAllocations.'.$this->salary()->id, '24.50');
        } elseif ($component === EmployeeAdvanceForm::class) {
            $form->set('advanceDate', '2026-10-02')->set('amount', '24.50');
        } else {
            $form->set('expenseDate', '2026-10-02')->set('amount', '24.50')
                ->set('categoryId', $this->operatingCategory->id)->set('description', 'Shop electricity');
        }
        $before = PostingBatch::count();
        $key = $form->get('requestKey');
        $save = [['method' => 'save', 'params' => []]];
        $form->update($save, ['paymentMethod' => 'bank'])->assertNoRedirect()
            ->assertSet('moneyAccountId', $this->usdBankAccount->id)->assertHasErrors('moneyAccountId')
            ->assertSee(__('expenses.review_payment'));

        $other = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'حساب ثانٍ',
        ]);
        $form->set('paymentMethod', 'cash')->update($save, ['paymentMethod' => 'bank'])
            ->assertNoRedirect()->assertSetStrict('moneyAccountId', null)->assertHasErrors(['moneyAccountId' => 'required'])
            ->assertSet('requestKey', $key)->assertSet('exchangeRate', '3.5');
        $this->assertSame($before, PostingBatch::count());

        $form->set('moneyAccountId', $other->id)->call('save')->assertHasNoErrors();
        $posted = match ($component) {
            SalaryPaymentForm::class => SalaryPayment::sole(),
            EmployeeAdvanceForm::class => EmployeeAdvance::sole(),
            default => Expense::sole(),
        };
        $this->assertSame($other->id, $posted->money_account_id);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public static function outgoingCheckLimits(): iterable
    {
        foreach (self::outgoingForms() as [$component]) {
            yield [$component, 'ar', str_repeat('ب', 200)];
            yield [$component, 'en', ''];
        }
    }

    #[DataProvider('outgoingCheckLimits')]
    public function test_outgoing_check_limits_name_each_field_and_allow_correction(string $component, string $locale, string $correctedBank): void
    {
        app()->setLocale($locale);
        session()->put('locale', $locale);
        $form = $this->outgoingCheck($component);
        $before = PostingBatch::count();
        $key = $form->get('requestKey');
        $number = str_repeat('7', 64);
        $tooLong = str_repeat('ب', 201);
        $numberError = __('validation.max.string', ['attribute' => __('money.check_number'), 'max' => 64], $locale);
        $bankError = __('validation.max.string', ['attribute' => __('money.bank_name'), 'max' => 200], $locale);

        // Native maxlength can discard the end of a paste before Livewire sees it.
        $dom = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR, 'UTF-8');
        $this->assertNotNull($dom->querySelector('input[id$="-check-number"][type="text"][dir="ltr"][required]:not([maxlength])'));
        $this->assertNotNull($dom->querySelector('input[id$="-bank-name"][type="text"]:not([required]):not([maxlength])'));

        $form->set('bankName', $tooLong)->call('save')->assertNoRedirect()
            ->assertOnlyHasErrors(['bankName' => 'max'])->assertSee($bankError)
            ->assertSetStrict('bankName', $tooLong)->assertSet('requestKey', $key)
            ->set('checkNumber', $number.'8')->call('save')->assertNoRedirect()
            ->assertOnlyHasErrors(['bankName' => 'max', 'checkNumber' => 'max'])
            ->assertSetStrict('checkNumber', $number.'8')->assertSetStrict('bankName', $tooLong);

        $dom = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR, 'UTF-8');
        foreach (['check-number' => $numberError, 'bank-name' => $bankError] as $field => $message) {
            $input = $dom->querySelector('input[id$="-'.$field.'"][aria-invalid="true"]:not([maxlength])');
            $this->assertNotNull($input);
            $errorId = $input->getAttribute('id').'-error';
            $this->assertSame($errorId, $input->getAttribute('aria-describedby'));
            $this->assertSame($message, $dom->querySelector('#'.$errorId.'[role="alert"]')?->textContent);
        }

        $form->set('bankName', $correctedBank)->call('save')->assertNoRedirect()
            ->assertOnlyHasErrors(['checkNumber' => 'max'])->assertSee($numberError)
            ->assertSetStrict('checkNumber', $number.'8')->assertSet('requestKey', $key);
        $this->assertSame(0, Check::count());
        $this->assertSame($before, PostingBatch::count());

        $form->set('checkNumber', $number)->call('save')->assertHasNoErrors();
        $check = Check::sole();
        $this->assertSame($correctedBank === '' ? 'Bank' : $correctedBank, $check->bank_name);
        $this->assertSame($number, $check->check_number);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    #[DataProvider('outgoingForms')]
    public function test_outgoing_check_errors_clear_and_hidden_details_do_not_block_cash(string $component): void
    {
        $form = $this->outgoingCheck($component);
        $before = PostingBatch::count();
        $form->set('bankName', str_repeat('B', 201))->set('checkNumber', str_repeat('7', 65))
            ->call('save')->assertOnlyHasErrors(['bankName' => 'max', 'checkNumber' => 'max'])
            ->set('paymentMethod', 'cash')->assertHasNoErrors(['bankName', 'checkNumber'])
            ->call('save')->assertHasNoErrors();
        $this->assertSame(0, Check::count());
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public static function checkReviewLocales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('checkReviewLocales')]
    public function test_check_review_reports_allocation_and_instrument_errors_before_a_fresh_confirmation(string $locale): void
    {
        app()->setLocale($locale);
        session()->put('locale', $locale);
        $form = $this->outgoingCheck(SalaryPaymentForm::class);
        $entry = SalaryEntry::sole();
        $allocation = 'entryAllocations.'.$entry->id;
        $other = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'حساب ثانٍ',
        ]);
        $key = $form->get('requestKey');
        $before = PostingBatch::count();
        $form->update([['method' => 'save', 'params' => []]], [
            $allocation => '-5', 'checkNumber' => '', 'bankName' => str_repeat('ب', 201),
            'checkBankConfirmed' => true, 'drawnMoneyAccountId' => $other->id,
        ])->assertNoRedirect()->assertSetStrict('checkBankConfirmed', false)
            ->assertOnlyHasErrors([
                $allocation => 'gte', 'checkNumber' => 'required', 'bankName' => 'max',
                'drawnMoneyAccountId', 'checkBankConfirmed',
            ])
            ->assertSee(__('validation.gte.numeric', ['attribute' => __('payroll.allocate_payment', [], $locale), 'value' => 0], $locale))
            ->assertSee(__('expenses.review_check_bank', [], $locale))
            ->assertSee(__('expenses.confirm_check_bank', [], $locale));

        $dom = HTMLDocument::createFromString($form->html(false), LIBXML_NOERROR, 'UTF-8');
        $id = 'salary-payment-check-bank-confirmed';
        $this->assertSame(1, $dom->querySelectorAll('#'.$id)->length);
        $this->assertNotNull($dom->querySelector('input#'.$id.'[type="checkbox"][required]'));
        $label = $dom->querySelector('label.min-h-11[for="'.$id.'"]');
        $this->assertNotNull($label);
        $this->assertSame(__('expenses.confirm_check_bank', [], $locale), trim($label->textContent));
        $this->assertNotNull($dom->querySelector('#salary-payment-drawn-bank[aria-describedby="'.$id.'-error"]'));
        foreach (['salary-payment-entry-'.$entry->id, 'salary-payment-check-number', 'salary-payment-bank-name', $id] as $control) {
            $this->assertNotNull($dom->querySelector('#'.$control.'[aria-invalid="true"][aria-describedby="'.$control.'-error"]'));
            $this->assertSame(1, $dom->querySelectorAll('#'.$control.'-error[role="alert"]')->length);
        }

        $form->set($allocation, '24.50')->set('checkNumber', 'CHECK-42')->set('bankName', '')
            ->call('save')->assertNoRedirect()->assertOnlyHasErrors(['drawnMoneyAccountId', 'checkBankConfirmed'])
            ->assertSet('requestKey', $key)->assertSetStrict('drawnMoneyAccountId', $other->id);
        $this->assertSame(0, Check::count());
        $this->assertSame($before, PostingBatch::count());

        $form->set('checkBankConfirmed', true)->call('save')->assertHasNoErrors();
        $this->assertSame($other->id, Check::sole()->drawn_money_account_id);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    #[DataProvider('outgoingForms')]
    public function test_check_review_keeps_suggested_accounts_blocked_alongside_field_errors(string $component): void
    {
        $form = $this->outgoingCheck($component)->set('paymentMethod', 'cash');
        $before = PostingBatch::count();
        $form->update([['method' => 'save', 'params' => []]], [
            'paymentMethod' => 'check', 'checkNumber' => '', 'bankName' => 'Retained', 'checkBankConfirmed' => true,
        ])->assertNoRedirect()->assertSetStrict('drawnMoneyAccountId', $this->usdBankAccount->id)
            ->assertSetStrict('checkBankConfirmed', false)
            ->assertHasErrors(['checkNumber' => 'required', 'drawnMoneyAccountId', 'checkBankConfirmed'])
            ->assertSee(__('expenses.review_payment'))->assertSee(__('expenses.review_check_bank'))
            ->set('paymentMethod', 'cash')->assertHasNoErrors(['drawnMoneyAccountId', 'checkBankConfirmed', 'checkNumber'])
            ->assertDontSeeHtml('wire:model="checkBankConfirmed"');
        $this->assertSame(0, Check::count());
        $this->assertSame($before, PostingBatch::count());
    }

    #[DataProvider('outgoingForms')]
    public function test_retained_check_details_need_review_for_the_displayed_bank_before_issue(string $component): void
    {
        $other = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'حساب ثانٍ',
        ]);
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $form = Livewire::test($component, $params)->set('currencyCode', 'USD')->set('exchangeRate', '3.5');
        if ($component === SalaryPaymentForm::class) {
            $form->set('paymentDate', '2026-10-02')->set('entryAllocations.'.$this->salary()->id, '24.50');
        } elseif ($component === EmployeeAdvanceForm::class) {
            $form->set('advanceDate', '2026-10-02')->set('amount', '24.50');
        } else {
            $form->set('expenseDate', '2026-10-02')->set('amount', '24.50')->set('payeeName', 'Provider')
                ->set('categoryId', $this->operatingCategory->id)->set('description', 'Shop electricity');
        }
        $before = PostingBatch::count();
        $key = $form->get('requestKey');
        $save = [['method' => 'save', 'params' => []]];
        $form->set('paymentMethod', 'check')->set('drawnMoneyAccountId', $this->usdBankAccount->id)
            ->set('checkNumber', 'REVIEW-39')->set('dueDate', '2026-10-05')->set('bankName', 'Original bank')
            ->set('paymentMethod', 'bank')->set('moneyAccountId', $other->id)
            ->update($save, ['paymentMethod' => 'check'])->assertNoRedirect()
            ->assertHasErrors('drawnMoneyAccountId')->assertSetStrict('drawnMoneyAccountId', $other->id)
            ->assertSeeHtml('wire:model="checkBankConfirmed"')->assertSee(__('expenses.confirm_check_bank'))
            ->assertSet('checkNumber', 'REVIEW-39')->assertSet('bankName', 'Original bank')
            ->assertSet('dueDate', '2026-10-05')->assertSet('requestKey', $key)
            ->call('$refresh')->call('save')->assertHasErrors('drawnMoneyAccountId');

        // A confirmation for one bank cannot travel with a new selection, in either update order.
        foreach ([
            ['checkBankConfirmed' => true, 'drawnMoneyAccountId' => $this->usdBankAccount->id],
            ['drawnMoneyAccountId' => $other->id, 'checkBankConfirmed' => true],
        ] as $changes) {
            $form->update($save, $changes)->assertNoRedirect()->assertHasErrors('drawnMoneyAccountId')
                ->assertSetStrict('checkBankConfirmed', false);
        }

        $form->set('checkBankConfirmed', true)->set('paymentMethod', 'cash')
            ->assertDontSeeHtml('wire:model="checkBankConfirmed"')->assertSet('moneyAccountId', $this->usdCashAccount->id)
            ->set('paymentMethod', 'bank')->set('moneyAccountId', $this->usdBankAccount->id)
            ->set('paymentMethod', 'check')->assertSee(__('expenses.confirm_check_bank'))
            ->call('save')->assertHasErrors('drawnMoneyAccountId')
            ->set('checkBankConfirmed', true)->set('drawnMoneyAccountId', $other->id)
            ->assertSetStrict('checkBankConfirmed', false)->call('save')->assertHasErrors('drawnMoneyAccountId');
        $this->assertSame(0, Check::count());
        $this->assertSame($before, PostingBatch::count());

        $form->update($save, ['bankName' => 'Reviewed bank', 'checkBankConfirmed' => true])->assertHasNoErrors();
        $check = Check::sole();
        $this->assertSame($other->id, $check->drawn_money_account_id);
        $this->assertSame('REVIEW-39', $check->check_number);
        $this->assertSame('2026-10-05', $check->due_date->toDateString());
        $this->assertSame($before + 1, PostingBatch::count());
    }

    #[DataProvider('outgoingForms')]
    public function test_check_review_distinguishes_deferred_edits_from_an_untouched_due_date(string $component): void
    {
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $other = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'bank', 'currency_code' => 'USD', 'name_ar' => 'حساب ثانٍ',
        ]);
        foreach (['dueDate' => '2035-05-05', 'checkNumber' => 'Deferred', 'bankName' => 'Original bank'] as $field => $value) {
            Livewire::test($component, $params)->set('currencyCode', 'USD')
                ->set('paymentMethod', 'bank')->set('moneyAccountId', $this->usdBankAccount->id)
                ->assertSeeHtml('wire:model="moneyAccountId"')->set('paymentMethod', 'check')
                ->assertSeeHtml('wire:model.live="drawnMoneyAccountId"')->assertDontSeeHtml('wire:model="checkBankConfirmed"')
                ->update([], ['drawnMoneyAccountId' => $other->id, $field => $value])
                ->assertSeeHtml('wire:model="checkBankConfirmed"')->assertSet($field, $value);
        }
    }

    public function test_salary_preview_separates_payment_and_remainder_without_moving_money(): void
    {
        $entry = $this->salary();
        $before = PostingBatch::count();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(SalaryPaymentForm::class, ['employee' => $this->employee->public_id])
                ->assertSeeHtml('href="'.route('employees.show', $this->employee->public_id).'"')
                ->set('entryAllocations.'.$entry->id, '24.50')->assertSee(__('payroll.after_payment'))
                ->assertSee('75.50 USD')->assertSee('24.50 USD')->assertSee('100.00 USD')
                ->set('entryAllocations.'.$entry->id, '100.01')->assertSee(__('payroll.overpaid'))
                ->assertSeeHtml('aria-describedby="salary-payment-entry-'.$entry->id.'-error"')
                ->assertDontSee('-0.01 USD')->assertViewHas('totalAllocated', fn ($total) => $total === null)
                ->set('entryAllocations.'.$entry->id, '100.00')->assertDontSee(__('payroll.overpaid'))
                ->assertSeeHtml('>0.00 USD<')->assertViewHas('totalAllocated', '100.00')
                ->set('employeeId', null)->assertSet('entryAllocations', [])->assertSee(__('payroll.choose_employee'));
        }
        $this->assertSame(0, SalaryPayment::count());
        $this->assertSame($before, PostingBatch::count());
    }

    public static function batchedSalaryCurrencies(): iterable
    {
        foreach ([SalaryEntryForm::class, SalaryPaymentForm::class] as $component) {
            foreach (['ILS', 'JOD', 'USD'] as $currency) {
                foreach ([true, false] as $currencyFirst) {
                    yield [$component, $currency, $currencyFirst];
                }
            }
        }
    }

    #[DataProvider('batchedSalaryCurrencies')]
    public function test_explicit_payroll_currency_wins_a_batched_employee_default(string $component, string $currency, bool $currencyFirst): void
    {
        $batch = ['currencyCode' => $currency, 'employeeId' => $this->employee->id];
        $before = PostingBatch::count();
        $page = Livewire::test($component)->set('currencyCode', 'USD')->set('exchangeRate', '3.512345')
            ->update([], $currencyFirst ? $batch : array_reverse($batch, true))
            ->assertSet('employeeId', $this->employee->id)
            ->assertSet('currencyCode', $currency)
            ->assertSet('exchangeRate', match ($currency) {
                'USD' => '3.512345',
                'ILS' => '1',
                default => '',
            });
        if ($component === SalaryPaymentForm::class) {
            // Company setup also provisions an ILS till before this fixture's named cash accounts.
            $account = MoneyAccount::where('company_id', $this->company->id)->where('account_type', 'cash')
                ->where('is_active', true)->where('currency_code', $currency)->orderBy('id')->firstOrFail();
            $page->assertSet('moneyAccountId', $account->id)->assertSet('entryAllocations', []);
        } elseif ($currency !== 'USD') {
            $page->assertSet('baseSalary', '')->assertSet('loadedSalaryDefaults', false);
        }
        if ($currency === 'JOD') {
            $page->call('save')->assertHasErrors(['exchangeRate' => 'required']);
        }
        $this->assertSame($before, PostingBatch::count());
    }

    public static function refreshOrder(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('refreshOrder')]
    public function test_inherited_currency_is_reviewed_after_access_changes_even_with_a_manual_salary(bool $refresh): void
    {
        $actor = $this->customActor(['employees.view', 'payroll.salary.view', 'payroll.salary.post']);
        $this->activate($actor);
        $before = PostingBatch::count();
        $page = Livewire::test(SalaryEntryForm::class)->update([], ['employeeId' => $this->employee->id, 'baseSalary' => '88.03'])
            ->assertSet('loadedSalaryDefaults', false)->assertSet('currencyCode', 'USD')->set('exchangeRate', '3.5')
            ->set('recognitionDate', '2026-10-31')->set('periodStart', '2026-10-01')->set('periodEnd', '2026-10-31');
        $actor->roles()->sole()->revokePermissionTo('payroll.salary.view');
        if ($refresh) {
            $page->call('$refresh');
        }
        $page->call('save')->assertNoRedirect()->assertSet('reviewRequired', true)
            ->assertSet('currencyCode', 'ILS')->assertSet('exchangeRate', '1')
            ->assertSet('baseSalary', '88.03')->assertDontSeeHtml('wire:submit="save"');
        $this->assertSame(0, SalaryEntry::count());
        $this->assertSame($before, PostingBatch::count());
    }

    public static function advanceUpdates(): array
    {
        $cases = [];
        foreach (['employeeId', 'currencyCode'] as $field) {
            foreach ([false, true] as $changeFirst) {
                foreach ([false, true] as $revoke) {
                    $cases[] = [$field, $changeFirst, $revoke];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('advanceUpdates')]
    public function test_first_advance_in_batched_change_cannot_be_silently_dropped(string $field, bool $changeFirst, bool $revoke): void
    {
        $newValue = 'ILS';
        if ($field === 'employeeId') {
            $other = $this->employee->replicate(['public_id', 'code']);
            $other->public_id = (string) Str::ulid();
            $other->code = 'EMP-002';
            $other->name = 'Second employee';
            $other->save();
            $newValue = $other->id;
        }

        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'advance_date' => '2026-10-02',
            'currency_code' => 'USD', 'amount' => '40.00', 'exchange_rate' => '3.5',
            'payment_method' => 'cash', 'money_account_id' => $this->usdCashAccount->id, 'idempotency_key' => 'batch-advance',
        ]);
        $actor = $this->customActor(['employees.view', 'payroll.advance.manage', 'payroll.salary.post']);
        $this->activate($actor);
        $page = Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id])
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5')->set('baseSalary', '100')
            ->set('recognitionDate', '2026-10-31')->set('periodStart', '2026-10-01')->set('periodEnd', '2026-10-31');
        $before = PostingBatch::count();
        if ($revoke) {
            $actor->roles()->sole()->revokePermissionTo('payroll.advance.manage');
        }
        $batch = [$field => $newValue, 'advanceAllocations.'.$advance->id => '40.00'];
        $page->update([['method' => 'save', 'params' => []]], $changeFirst ? $batch : array_reverse($batch, true))
            ->assertNoRedirect()->assertSet('reviewRequired', true)->assertSet('advanceAllocations', [])
            ->assertDontSeeHtml('wire:submit="save"');
        $this->assertSame(0, SalaryEntry::count());
        $this->assertSame($before, PostingBatch::count());
    }

    #[DataProvider('refreshOrder')]
    public function test_advance_cannot_spend_in_an_inherited_currency_after_salary_access_changes(bool $refresh): void
    {
        $actor = $this->customActor(['employees.view', 'payroll.salary.view', 'payroll.advance.manage']);
        $this->activate($actor);
        $before = PostingBatch::count();
        $page = Livewire::test(EmployeeAdvanceForm::class, ['employee' => $this->employee->public_id])
            ->assertSet('currencyCode', 'USD')->set('exchangeRate', '3.5')
            ->set('amount', '80.03')->set('advanceDate', '2026-10-18')
            ->set('moneyAccountId', $this->usdCashAccount->id);
        $actor->roles()->sole()->revokePermissionTo('payroll.salary.view');
        if ($refresh) {
            $page->call('$refresh');
        }
        $page->call('save')->assertNoRedirect()->assertSet('reviewRequired', true)
            ->assertSet('currencyCode', 'ILS')->assertSet('exchangeRate', '1')
            ->assertSet('amount', '80.03')->assertSet('moneyAccountId', null)
            ->assertDontSeeHtml('wire:submit="save"');
        $this->assertSame($before, PostingBatch::count());
        $page->call('reviewAdvance')->assertSeeHtml('wire:submit="save"')
            ->set('moneyAccountId', $this->cashAccount->id)->call('save')->assertHasNoErrors();
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public static function inheritedSalaryChanges(): array
    {
        return [
            'amount first' => [false, '321.09', 'ILS'],
            'employee first' => [true, '321.09', 'ILS'],
            'new employee default' => [true, null, 'ILS'],
            'changed default in same currency' => [false, null, 'USD'],
        ];
    }

    #[DataProvider('inheritedSalaryChanges')]
    public function test_save_waits_for_review_of_new_employee_defaults_in_the_same_request(bool $employeeFirst, ?string $typed, string $currency): void
    {
        $other = $this->employee->replicate(['public_id', 'code']);
        $other->public_id = (string) Str::ulid();
        $other->code = 'EMP-002';
        $other->name = 'Second employee';
        $other->salary_currency_code = $currency;
        $other->default_salary = '150.00';
        $other->save();

        $before = PostingBatch::count();
        $page = Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id])
            ->assertSet('currencyCode', 'USD')->set('exchangeRate', '3.5')
            ->set('recognitionDate', '2026-10-31')->set('periodStart', '2026-10-01')->set('periodEnd', '2026-10-31');
        $key = $page->get('requestKey');
        $changes = ['employeeId' => $other->id];
        if ($typed !== null) {
            $changes['baseSalary'] = $typed;
        }
        $page->update([['method' => 'save', 'params' => []]], $employeeFirst ? $changes : array_reverse($changes, true))
            ->assertNoRedirect()->assertSet('reviewRequired', true)->assertSee(__('payroll.access_changed'))
            ->assertSet('currencyCode', $currency)->assertSet('baseSalary', $typed ?? '150.00')
            ->assertDontSeeHtml('wire:submit="save"')->call('save')->assertNoRedirect()
            ->call('reviewSalary')->assertSet('reviewRequired', false)->assertSet('requestKey', $key)
            ->assertSeeHtml('wire:submit="save"');
        $this->assertSame(0, SalaryEntry::count());
        $this->assertSame($before, PostingBatch::count());

        $page->call('save')->assertHasNoErrors()->assertRedirect();
        $posted = SalaryEntry::sole();
        $this->assertSame($other->id, $posted->employee_id);
        $this->assertSame($currency, $posted->currency_code);
        $this->assertSame(($typed ?? '150.00').'0000', $posted->base_salary);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public function test_a_salary_typed_alongside_an_employee_is_not_replaced_with_the_default(): void
    {
        $batch = ['baseSalary' => '321.09', 'employeeId' => $this->employee->id];
        foreach ([$batch, array_reverse($batch, true)] as $changes) {
            Livewire::test(SalaryEntryForm::class)
                ->update([], $changes)->assertSet('baseSalary', '321.09')->assertSet('loadedSalaryDefaults', false)
                ->assertSet('currencyCode', 'USD')->assertSet('exchangeRate', '')
                ->call('save')->assertHasErrors(['exchangeRate' => 'required']);
        }
        $this->assertSame(0, SalaryEntry::count());
    }

    public function test_salary_synced_before_an_employee_change_remains_the_preview_and_posted_amount(): void
    {
        $other = $this->employee->replicate(['public_id', 'code']);
        $other->public_id = (string) Str::ulid();
        $other->code = 'EMP-002';
        $other->default_salary = '150.00';
        $other->save();

        $form = Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id])
            ->set('exchangeRate', '3.5')->set('recognitionDate', '2026-10-31')
            ->set('periodStart', '2026-10-01')->set('periodEnd', '2026-10-31')
            ->set('baseSalary', '321.09')->assertSee('321.09 USD');
        $form->set('employeeId', $other->id)->assertSet('baseSalary', '321.09')
            ->assertSee('321.09 USD')->assertDontSee('150.00 USD')
            ->call('save')->assertHasNoErrors()->assertRedirect();
        $posted = SalaryEntry::sole();
        $this->assertSame($other->id, $posted->employee_id);
        $this->assertSame('321.090000', $posted->base_salary);
    }

    public function test_reselecting_the_same_employee_and_currency_keeps_edited_salary(): void
    {
        Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id])
            ->set('baseSalary', '321.09')->set('bonus', '0.01')->set('exchangeRate', '3.9876543210')
            ->set('employeeId', $this->employee->id)->set('currencyCode', 'USD')
            ->assertSet('baseSalary', '321.09')->assertSet('exchangeRate', '3.9876543210')->assertSee('321.10 USD')
            ->set('currencyCode', 'JOD')->assertSet('exchangeRate', '')->assertSet('baseSalary', '321.09')
            ->assertSee(__('expenses.renew_rate'));
    }

    public function test_advance_excess_and_incomplete_values_do_not_produce_a_false_net_salary(): void
    {
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'advance_date' => '2026-10-02',
            'currency_code' => 'ILS', 'amount' => '30.25', 'exchange_rate' => '1',
            'payment_method' => 'cash', 'money_account_id' => $this->cashAccount->id,
            'idempotency_key' => 'advance-preview',
        ]);
        $before = PostingBatch::count();
        $field = 'advanceAllocations.'.$advance->id;
        Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id])
            ->set('currencyCode', 'ILS')->set('baseSalary', '100.00')
            ->set($field, '30.26')->assertSee(__('payroll.advance_excess'))
            ->assertViewHas('previewNetPayable', fn ($net) => $net === null)
            ->set($field, '.')->assertViewHas('previewNetPayable', fn ($net) => $net === null)
            ->set($field, '30.25')->assertDontSee(__('payroll.advance_excess'))->assertSee('69.75 ILS')
            ->set('currencyCode', 'USD')->assertSet('advanceAllocations', [])->assertSet('exchangeRate', '');
        $this->assertSame($before, PostingBatch::count());
    }

    public static function revokedSalaryAccess(): array
    {
        return [['payroll.advance.manage', false], ['payroll.advance.manage', true],
            ['payroll.salary.view', false], ['payroll.salary.view', true]];
    }

    #[DataProvider('revokedSalaryAccess')]
    public function test_salary_changes_after_revocation_need_explicit_review(string $access, bool $refresh): void
    {
        $advance = app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'advance_date' => '2026-10-02',
            'currency_code' => 'ILS', 'amount' => '40.00', 'exchange_rate' => '1',
            'payment_method' => 'cash', 'money_account_id' => $this->cashAccount->id,
            'idempotency_key' => 'advance-before-revocation',
        ]);
        $this->employee->forceFill(['salary_currency_code' => 'ILS', 'default_salary' => '100.00'])->save();
        $actor = $this->customActor(['employees.view', 'payroll.salary.post', $access]);
        $this->activate($actor);
        $page = Livewire::test(SalaryEntryForm::class, ['employee' => $this->employee->public_id]);
        if ($access === 'payroll.advance.manage') {
            $page->set('baseSalary', '100.00');
        } else {
            $page->assertSet('loadedSalaryDefaults', true);
        }
        $page->set('recognitionDate', '2026-10-31')->set('periodStart', '2026-10-01')->set('periodEnd', '2026-10-31')
            ->set('advanceAllocations.'.$advance->id, '40.00')->assertSee('60.00 ILS');
        $before = PostingBatch::count();
        $actor->roles()->sole()->revokePermissionTo($access);
        if ($refresh) {
            $page->call('$refresh');
        }
        $page->call('save')->assertNoRedirect()->assertSet('advanceAllocations', [])
            ->assertSet('reviewRequired', true)->assertSee(__('payroll.access_changed'))
            ->assertDontSeeHtml('wire:submit="save"');
        $this->assertSame(0, SalaryEntry::count());
        $this->assertSame($before, PostingBatch::count());
        $this->assertStringNotContainsString('40.00', json_encode($page->snapshot, JSON_THROW_ON_ERROR));
        if ($access === 'payroll.salary.view') {
            $page->assertSet('baseSalary', '');
        }
        $page->call('save')->assertNoRedirect()->assertSet('reviewRequired', true);
        $page->call('reviewSalary')->assertSet('reviewRequired', false)->assertSeeHtml('wire:submit="save"');
        $this->assertSame(0, SalaryEntry::count());
        $page->set('baseSalary', '95.00')->call('save')->assertHasNoErrors();
        $this->assertSame('95.000000', SalaryEntry::sole()->base_salary);
        $this->assertSame($before + 1, PostingBatch::count());
    }

    public function test_salary_read_does_not_offer_advance_management_and_revocation_clears_payment_preview(): void
    {
        $entry = $this->salary();
        $viewer = $this->customActor(['employees.view', 'payroll.salary.view', 'payroll.salary.pay']);
        $this->activate($viewer);
        Livewire::test(EmployeeDetail::class, ['publicId' => $this->employee->public_id])
            ->assertSee(__('payroll.create_salary_payment'))->assertDontSee(__('payroll.create_advance'))
            ->set('tab', 'advances')->assertDontSee(__('payroll.create_advance'));

        $form = Livewire::test(SalaryPaymentForm::class, ['employee' => $this->employee->public_id])
            ->set('entryAllocations.'.$entry->id, '24.50')->assertSee('75.50 USD');
        $viewer->roles()->sole()->revokePermissionTo('payroll.salary.view');
        $form->call('$refresh')->assertSet('entryAllocations', [])->assertSee(__('payroll.salary_restricted'))
            ->assertDontSee('75.50 USD')->assertDontSee($entry->salary_number)->assertDontSeeHtml('wire:submit');
        $this->assertStringNotContainsString('24.50', json_encode($form->snapshot, JSON_THROW_ON_ERROR));
    }

    public function test_expense_reader_cannot_follow_or_see_protected_check_details(): void
    {
        Livewire::test(ExpenseForm::class)->set('categoryId', $this->operatingCategory->id)
            ->set('description', 'Shop electricity')->set('expenseDate', '2026-10-02')->set('amount', '30.25')
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5')->set('paymentMethod', 'check')
            ->set('checkNumber', 'PRIVATE-CHECK')->set('bankName', 'Private bank')->set('dueDate', '2026-10-03')
            ->set('payeeName', 'Provider')->call('save')->assertHasNoErrors();
        $expense = Expense::sole();
        $check = Check::sole();
        Livewire::test(ExpenseDetail::class, ['publicId' => $expense->public_id])
            ->assertSeeHtml('href="'.route('money.checks.show', $check->public_id).'"')->assertSee('PRIVATE-CHECK');

        $this->activate($this->customActor(['money.expense.view']));
        Livewire::test(ExpenseDetail::class, ['publicId' => $expense->public_id])
            ->assertSee('30.25 USD')->assertSee(__('expenses.check_restricted'))
            ->assertDontSee('PRIVATE-CHECK')->assertDontSee('Private bank')->assertDontSee($check->public_id)
            ->assertDontSeeHtml('wire:click="openReversalReview"');
    }

    public function test_retrying_a_paid_advance_or_salary_as_a_check_keeps_the_draft_and_reports_the_previous_payment(): void
    {
        $entry = $this->salary();
        foreach ([EmployeeAdvanceForm::class, SalaryPaymentForm::class] as $form) {
            $page = Livewire::test($form, ['employee' => $this->employee->public_id])
                ->set('currencyCode', 'USD')->set('exchangeRate', '3.5');
            $key = $page->get('requestKey');
            $data = ['employee_id' => $this->employee->id, 'amount' => '20.00', 'payment_method' => 'cash',
                'currency_code' => 'USD', 'exchange_rate' => '3.5', 'money_account_id' => $this->usdCashAccount->id, 'idempotency_key' => $key];
            if ($form === EmployeeAdvanceForm::class) {
                $page->set('advanceDate', '2026-10-02')->set('amount', '20.00');
                app(PostEmployeeAdvanceAction::class)->execute($this->company, $this->owner, $data + ['advance_date' => '2026-10-02']);
            } else {
                $page->set('paymentDate', '2026-10-02')->set('entryAllocations.'.$entry->id, '20.00');
                app(PostSalaryPaymentAction::class)->execute($this->company, $this->owner, $data + ['payment_date' => '2026-10-02',
                    'allocations' => [['salary_entry_id' => $entry->id, 'allocated_amount' => '20.00']]]);
            }
            $before = PostingBatch::count();
            $page->set('paymentMethod', 'check')->set('checkNumber', 'Retry-27')->set('dueDate', '2026-10-05')
                ->call('save')->assertHasErrors('payment')->assertSee(__('payroll.review_previous'))
                ->assertSet('requestKey', $key)->assertSet('checkNumber', 'Retry-27')->assertNoRedirect();
            $this->assertSame(0, Check::count());
            $this->assertSame($before, PostingBatch::count());
        }
    }

    public function test_salary_payment_stops_if_entry_access_is_lost_before_submit(): void
    {
        $entry = $this->salary();
        $operator = $this->customActor(['employees.view', 'payroll.salary.view', 'payroll.salary.pay']);
        $this->activate($operator);
        $before = PostingBatch::count();
        $page = Livewire::test(SalaryPaymentForm::class, ['employee' => $this->employee->public_id])
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5')->set('paymentDate', '2026-10-02')
            ->set('moneyAccountId', $this->usdCashAccount->id)->set('entryAllocations.'.$entry->id, '24.50')
            ->assertSee('75.50 USD');
        $operator->roles()->sole()->revokePermissionTo('payroll.salary.view');
        $page->call('save')->assertNoRedirect()->assertSet('entryAllocations', [])
            ->assertSee(__('payroll.salary_restricted'))->assertDontSeeHtml('wire:submit');
        $this->assertSame(0, SalaryPayment::count());
        $this->assertSame($before, PostingBatch::count());
    }

    public function test_manage_only_employee_creation_has_an_accessible_confirmation(): void
    {
        $this->activate($this->customActor(['employees.manage']));
        Livewire::test(EmployeeForm::class)->assertSeeHtml('href="'.route('dashboard').'"')
            ->assertDontSeeHtml('href="'.route('employees.index').'"')->set('name', 'New employee')->set('code', 'EMP-NEW')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('employees', ['company_id' => $this->company->id, 'code' => 'EMP-NEW']);
        $this->get(route('dashboard'))->assertOk()->assertSee(__('payroll.employee_saved'));
    }

    public static function staffWithoutDetailAccess(): array
    {
        return [
            [SalaryEntryForm::class, 'payroll.salary.post'],
            [EmployeeAdvanceForm::class, 'payroll.advance.manage'],
            [SalaryPaymentForm::class, 'payroll.salary.pay'],
        ];
    }

    #[DataProvider('staffWithoutDetailAccess')]
    public function test_payroll_operator_without_employee_detail_can_finish(string $component, string $permission): void
    {
        $entry = $component === SalaryPaymentForm::class ? $this->salary() : null;
        $operator = $this->customActor([$permission, 'payroll.salary.view']);
        $this->activate($operator);
        $before = PostingBatch::count();
        $page = Livewire::test($component, ['employee' => $this->employee->public_id])
            ->assertSeeHtml('href="'.route('dashboard').'"')
            ->assertDontSeeHtml('href="'.route('employees.show', $this->employee->public_id).'"')
            ->set('currencyCode', 'USD')->set('exchangeRate', '3.5');
        if ($component === SalaryEntryForm::class) {
            $page->set('baseSalary', '100')->set('periodStart', '2026-10-01')
                ->set('periodEnd', '2026-10-31')->set('recognitionDate', '2026-10-01');
        } else {
            $page->set('moneyAccountId', $this->usdCashAccount->id);
            if ($entry !== null) {
                $page->set('entryAllocations.'.$entry->id, '50')->set('paymentDate', '2026-10-02');
            } else {
                $page->set('advanceDate', '2026-10-02')->set('amount', '40');
            }
        }
        $page->call('save')->assertHasNoErrors()->assertRedirect(route('dashboard'));
        $this->assertSame($before + 1, PostingBatch::count());
        $this->get(route('dashboard'))->assertOk();
    }

    private function outgoingCheck(string $component): Testable
    {
        $params = $component === ExpenseForm::class ? [] : ['employee' => $this->employee->public_id];
        $form = Livewire::test($component, $params)->set('currencyCode', 'USD')->set('exchangeRate', '3.5');
        if ($component === SalaryPaymentForm::class) {
            $form->set('paymentDate', '2026-10-02')->set('entryAllocations.'.$this->salary()->id, '24.50');
        } elseif ($component === EmployeeAdvanceForm::class) {
            $form->set('advanceDate', '2026-10-02')->set('amount', '24.50');
        } else {
            $form->set('expenseDate', '2026-10-02')->set('amount', '24.50')->set('payeeName', 'Provider')
                ->set('categoryId', $this->operatingCategory->id)->set('description', 'Shop electricity');
        }

        return $form->set('paymentMethod', 'check')->set('drawnMoneyAccountId', $this->usdBankAccount->id)
            ->set('checkNumber', 'CHECK-41')->set('dueDate', '2026-10-05');
    }

    private function salary(): SalaryEntry
    {
        return app(PostSalaryEntryAction::class)->execute($this->company, $this->owner, [
            'employee_id' => $this->employee->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'recognition_date' => '2026-10-01', 'currency_code' => 'USD', 'exchange_rate' => '3.5',
            'base_salary' => '100.00', 'idempotency_key' => 'salary-preview',
        ]);
    }
}
