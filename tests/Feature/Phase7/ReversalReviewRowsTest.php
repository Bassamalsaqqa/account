<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use Tests\TestCase;

class ReversalReviewRowsTest extends TestCase
{
    public function test_original_amount_and_direction_of_each_full_reversal_are_shown_together(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([
                'customer' => 'account_decrease', 'vendor' => 'account_increase', 'expense' => 'account_increase',
                'advance' => 'account_increase', 'salary_payment' => 'account_increase', 'salary' => 'salary_decrease',
            ] as $kind => $change) {
                $salary = $kind === 'salary';
                $original = $salary ? 'original_net_salary' : 'original_amount';
                $rows = [['currency_code' => 'USD', $salary ? 'net_payable' : 'amount' => '1234.567890']];
                $money = '<bdi dir="ltr" class="tabular-nums">1,234.56789 USD</bdi>';
                $this->view('partials.reversal-review-rows', ['kind' => $kind, 'rows' => $rows, 'blocked' => false])
                    ->assertSeeInOrder([__('standalone.fields.'.$original), $money, __('standalone.fields.'.$change), $money], false)
                    ->assertDontSee('standalone.');
            }
        }
    }

    public function test_payroll_allocation_identifies_its_own_status_and_exact_amount_in_the_source_currency(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $rows = [
                ['payment_number' => 'PMT-1', 'amount' => '180', 'currency_code' => 'USD'],
                ['salary_number' => 'SAL-9', 'status' => 'posted', 'net_payable' => '200', 'currency_code' => 'USD',
                    'allocated_amount' => '53.987654', 'allocation_status' => 'reversed', 'allocation_reversed_at' => '2026-10-03'],
            ];
            $this->view('partials.reversal-review-rows', ['kind' => 'salary_payment', 'rows' => $rows, 'blocked' => false])
                ->assertSeeInOrder(['SAL-9', __('standalone.status.posted'), __('standalone.fields.payroll_applied'),
                    '53.987654 USD', __('standalone.fields.allocation_status'), __('standalone.status.reversed'),
                    __('standalone.fields.allocation_reversed_at'), '2026-10-03'])
                ->assertDontSee('standalone.');
        }
    }

    public function test_transfer_pairs_each_original_and_inverse_in_its_own_currency(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $rows = [['transfer_number' => 'TRF-100', 'from_currency_code' => 'ILS', 'from_amount' => '35.000000',
                'to_currency_code' => 'USD', 'to_amount' => '10.000000']];
            $this->view('partials.reversal-review-rows', ['kind' => 'transfer', 'rows' => $rows, 'blocked' => false])
                ->assertSeeInOrder(['TRF-100', __('standalone.fields.original_sent'), '35.00 ILS', __('standalone.fields.from_amount'), '35.00 ILS',
                    __('standalone.fields.original_received'), '10.00 USD', __('standalone.fields.to_amount'), '10.00 USD'])
                ->assertDontSee('standalone.');
        }
    }

    public function test_blocked_or_already_reversed_salary_shows_original_net_without_promising_a_change(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([true, false] as $blocked) {
                $salary = ['salary_number' => 'SAL-123', 'currency_code' => 'ILS', 'net_payable' => '2700.000000'];
                if (! $blocked) {
                    $salary['reversed_at'] = '2026-10-03 12:00:00';
                }
                $this->view('partials.reversal-review-rows', ['kind' => 'salary', 'rows' => [$salary], 'blocked' => $blocked])
                    ->assertSeeInOrder([__('standalone.fields.original_net_salary'), '2,700.00 ILS'])
                    ->assertDontSee(__('standalone.fields.salary_decrease'));
            }
        }
    }

    public function test_supplier_payment_total_is_distinct_from_the_document_currency_and_unused_credit(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $rows = [
                ['payment_number' => 'VPM-123', 'amount' => '100', 'currency_code' => 'ILS', 'allocated_amount' => '43.209873'],
                ['record' => __('standalone.credit'), 'amount' => '56.790127', 'currency_code' => 'ILS'],
                ['allocated_amount' => '12.345678', 'payment_currency_amount' => '43.209873',
                    'document_currency_code' => 'USD', 'payment_currency_code' => 'ILS'],
            ];
            $view = $this->view('partials.reversal-review-rows', ['kind' => 'vendor', 'rows' => $rows, 'blocked' => false]);
            $this->assertSame(1, substr_count((string) $view, __('standalone.fields.account_increase')));
            $view->assertSeeInOrder([__('standalone.fields.applied_payment'), '43.209873 ILS', __('standalone.credit'), '56.790127',
                __('standalone.fields.allocated_amount'), '12.345678', '43.209873', 'USD', 'ILS']);
        }
    }

    public function test_review_presents_only_authorized_business_values_in_both_languages(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $record = __('standalone.fields.record').' #923451';
            $rows = [
                ['record' => __('standalone.fields.moneyAccount'), 'account' => 'صندوق ILS'],
                ['record' => $record, 'purchase_id' => '923452', 'application_event_id' => '923453',
                    'allocated_amount' => '12.345678', 'payment_currency_amount' => '43.209873',
                    'document_currency_code' => 'USD', 'payment_currency_code' => 'ILS'],
                ['record' => $record, 'purchase_number' => 'PUR-2026-0001', 'status' => 'posted'],
                ['record' => $record, 'sales_invoice_id' => '923454', 'allocated_amount' => '19.00'],
            ];
            $this->view('partials.reversal-review-rows', ['kind' => 'vendor', 'rows' => $rows, 'blocked' => false])
                ->assertSee('dir="auto" class="tabular-nums">صندوق ILS', false)
                ->assertSee('dir="ltr" class="tabular-nums">PUR-2026-0001', false)
                ->assertSeeInOrder(['12.345678', '43.209873', 'USD', 'ILS', __('standalone.status.posted'), '19.00'])
                ->assertDontSee('92345')->assertDontSee($record)->assertDontSee('>posted<', false)
                ->assertDontSee(__('standalone.fields.sales_invoice_id'))->assertDontSee(__('standalone.fields.purchase_id'));
        }
    }
}
