<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use Tests\TestCase;

class ReversalReviewRowsTest extends TestCase
{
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
            $this->view('partials.reversal-review-rows', ['kind' => 'vendor', 'rows' => $rows])
                ->assertSee('dir="auto" class="tabular-nums">صندوق ILS', false)
                ->assertSee('dir="ltr" class="tabular-nums">PUR-2026-0001', false)
                ->assertSeeInOrder(['12.345678', '43.209873', 'USD', 'ILS', __('standalone.status.posted'), '19.00'])
                ->assertDontSee('92345')->assertDontSee($record)->assertDontSee('>posted<', false)
                ->assertDontSee(__('standalone.fields.sales_invoice_id'))->assertDontSee(__('standalone.fields.purchase_id'));
        }
    }
}
