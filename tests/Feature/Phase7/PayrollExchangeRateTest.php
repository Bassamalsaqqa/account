<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Livewire\Pages\Payroll\EmployeeAdvanceForm;
use App\Livewire\Pages\Payroll\SalaryEntryForm;
use App\Livewire\Pages\Payroll\SalaryPaymentForm;
use App\Models\EmployeeAdvance;
use App\Models\PostingLine;
use App\Models\SalaryEntry;
use App\Models\SalaryPayment;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

final class PayrollExchangeRateTest extends Phase7TestCase
{
    public static function forms(): array
    {
        return [[EmployeeAdvanceForm::class], [SalaryEntryForm::class], [SalaryPaymentForm::class]];
    }

    #[DataProvider('forms')]
    public function test_foreign_employee_link_requires_a_rate(string $component): void
    {
        $this->assertSame('ILS', $this->company->base_currency_code);
        Livewire::test($component, ['employee' => $this->employee->public_id])
            ->assertSet('currencyCode', 'USD')->assertSet('exchangeRate', '');
    }

    #[DataProvider('forms')]
    public function test_employee_and_currency_changes_reset_the_rate(string $component): void
    {
        $form = Livewire::test($component)->set('currencyCode', 'JOD')->set('exchangeRate', '5.25')
            ->set('employeeId', $this->employee->id)
            ->assertSet('currencyCode', $component === EmployeeAdvanceForm::class ? 'JOD' : 'USD')
            ->assertSet('exchangeRate', '')
            ->set('exchangeRate', '3.6')->set('currencyCode', 'ILS')->assertSet('exchangeRate', '1')
            ->set('currencyCode', 'USD')->assertSet('exchangeRate', '');
        if ($component !== SalaryEntryForm::class) {
            $form->assertSet('moneyAccountId', $this->usdCashAccount->id);
        }
    }

    #[DataProvider('forms')]
    public function test_localized_rate_errors_and_exact_input_without_posting(string $component): void
    {
        $before = PostingLine::count();
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $form = Livewire::test($component)->set('currencyCode', 'USD');
            $fields = match ($component) {
                EmployeeAdvanceForm::class => ['employee-advance-employee', 'employee-advance-exchange-rate'],
                SalaryEntryForm::class => ['salary-entry-exchange-rate'],
                SalaryPaymentForm::class => ['salary-payment-exchange-rate'],
            };
            foreach ($fields as $id) {
                $form->assertSeeHtml('for="'.$id.'"')->assertSeeHtml('id="'.$id.'"')
                    ->assertDontSeeHtml('aria-describedby="'.$id.'-error"');
            }

            $required = __('validation.required', ['attribute' => __('validation.attributes.exchange_rate')]);
            $form->call('save')->assertHasErrors(['employeeId', 'exchangeRate' => 'required'])->assertSee($required);
            foreach ($fields as $id) {
                $form->assertSeeHtml('aria-describedby="'.$id.'-error"')
                    ->assertSeeHtml('id="'.$id.'-error" role="alert"');
                $this->assertMatchesRegularExpression('/id="'.$id.'"[^>]*aria-invalid="true"/', $form->html());
            }

            foreach ([
                ['0', 'rate_positive'], ['-1', 'rate_positive'], ['bad', 'rate_positive'],
                ['1.12345678901', 'rate_precision'], ['10000000000', 'rate_max'],
            ] as [$rate, $key]) {
                $message = __('payroll.'.$key, ['scale' => 10, 'max' => '9999999999.9999999999']);
                $this->assertNotSame('payroll.'.$key, $message);
                $form->set('exchangeRate', $rate)->call('save')->assertHasErrors('exchangeRate')->assertSee($message);
            }
            foreach (['1', '.5', '0.0000000001', '1.12345678910', '9999999999.9999999999'] as $rate) {
                $form->set('exchangeRate', $rate)->call('save')->assertHasErrors('employeeId')
                    ->assertHasNoErrors('exchangeRate')->assertSet('exchangeRate', $rate)
                    ->assertDontSeeHtml('aria-describedby="'.end($fields).'-error"');
            }
        }
        $this->assertSame($before, PostingLine::count());
        $this->assertSame(0, EmployeeAdvance::count() + SalaryEntry::count() + SalaryPayment::count());
    }

    public static function advanceRates(): array
    {
        return [
            ['en', '1', '1.0000000000', '10.000000'],
            ['ar', '.5123456789', '0.5123456789', '5.123457'],
        ];
    }

    #[DataProvider('advanceRates')]
    public function test_explicit_rates_post_advance_salary_and_full_settlement(string $locale, string $rate, string $stored, string $base): void
    {
        app()->setLocale($locale);
        $params = ['employee' => $this->employee->public_id];
        $before = PostingLine::count();
        $advanceForm = Livewire::test(EmployeeAdvanceForm::class, $params)->set('amount', '10');
        $advanceForm->call('save')->assertHasErrors(['exchangeRate' => 'required']);
        $this->assertSame($before, PostingLine::count());
        $this->assertSame(0, EmployeeAdvance::count());
        $advanceForm->set('exchangeRate', $rate)->call('save')->assertHasNoErrors();
        $advance = EmployeeAdvance::sole();
        $this->assertSame($stored, $advance->exchange_rate);
        $this->assertSame($base, $advance->base_amount);

        $before = PostingLine::count();
        $entryForm = Livewire::test(SalaryEntryForm::class, $params)->set('baseSalary', '100')
            ->set('advanceAllocations.'.$advance->id, '10');
        $entryForm->call('save')->assertHasErrors(['exchangeRate' => 'required']);
        $this->assertSame($before, PostingLine::count());
        $this->assertSame(0, SalaryEntry::count());
        $entryForm->set('exchangeRate', '3.512345')->call('save')->assertHasNoErrors();
        $entry = SalaryEntry::sole();
        $this->assertSame('351.234500', $entry->base_earned_salary);
        $this->assertTrue($advance->getRemainingAmount()->isZero());

        $before = PostingLine::count();
        $paymentForm = Livewire::test(SalaryPaymentForm::class, $params)->set('entryAllocations.'.$entry->id, '90');
        $paymentForm->call('save')->assertHasErrors(['exchangeRate' => 'required']);
        $this->assertSame($before, PostingLine::count());
        $this->assertSame(0, SalaryPayment::count());
        $paymentForm->set('exchangeRate', '3.612345')->call('save')->assertHasNoErrors();
        $payment = SalaryPayment::sole();
        $this->assertSame('325.111050', $payment->base_amount);
        $this->assertSame('9.000000', $payment->allocations()->sole()->realized_fx_gain_loss_base);
        $this->assertTrue($entry->getRemainingPayableAmount()->isZero());
    }
}
