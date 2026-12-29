<?php

declare(strict_types=1);

namespace Tests\Feature\Phase4;

use App\Actions\Sales\ApplyCustomerPaymentCreditAction;
use App\Livewire\Pages\Sales\PaymentDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

class StandaloneReceiptReviewTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesFixtures();
    }

    public function test_bilingual_review_shows_business_references_and_can_be_cancelled(): void
    {
        $invoice = $this->invoice('30');
        $payment = $this->receipt('100', '3.50', [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '30']]);
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
                ->assertSeeHtmlInOrder([__('sales.allocated_amount'), '30.00', __('sales.received_amount').':', '100.00'])
                ->call('openReversalReview')->assertHasNoErrors()
                ->assertSeeHtml('x-ref="firstInput"')
                ->assertSeeHtml('x-on:click="dismiss()"')
                ->assertSeeHtmlInOrder([__('standalone.effect_customer'), __('standalone.receipt'), $payment->payment_number,
                    __('standalone.credit'), __('standalone.fields.allocated_amount'), $invoice->invoice_number,
                    __('standalone.status.posted'), __('workflow.cancel'), 'bg-danger text-white', __('standalone.confirm')]);
            $page->call('closeReversalReview')->assertSet('reversalReview', [])
                ->assertDontSee(__('standalone.effect_customer'));
        }
        $this->assertFalse($payment->fresh()->is_reversed);
    }

    public function test_reversed_receipt_does_not_describe_zero_active_credit_as_the_historical_release(): void
    {
        $invoice = $this->invoice('30');
        $payment = $this->receipt('100', '3.50', [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '30']]);
        $open = fn () => Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
            ->call('openReversalReview')->assertSee(__('standalone.credit'))->assertSee('70.00');
        $otherTab = $open();
        $open()->set('reversalReason', 'Correct receipt')->call('confirmReversalReview')->assertHasNoErrors();
        $otherTab->call('$refresh')->assertSet('reversalReview.blocked', true)
            ->assertSee(__('standalone.already_reversed'))->assertDontSee(__('standalone.credit'))
            ->assertSee($invoice->invoice_number)->assertDontSeeHtml('wire:submit="confirmReversalReview"');
        $this->assertArrayNotHasKey('allocated_amount', $otherTab->get('reversalReview.rows.0'));
    }

    public function test_open_review_redacts_document_rows_after_view_permission_revocation(): void
    {
        $invoice = $this->invoice('30');
        $payment = $this->receipt('100', '3.50', [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '30']]);
        $page = Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
            ->call('openReversalReview')->assertSee($invoice->invoice_number);
        $this->assertNoReviewIdentifiers($page->get('reversalReview')['rows']);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.view');
        $page->call('$refresh');
        $rows = $page->get('reversalReview')['rows'];
        $this->assertNoReviewIdentifiers($rows);
        $this->assertSame([], array_values(array_filter($rows, fn ($row) => isset($row['invoice_number']))));
        $this->assertFalse($payment->fresh()->is_reversed);
    }

    /** @param list<array<string, string>> $rows */
    private function assertNoReviewIdentifiers(array $rows): void
    {
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertDoesNotMatchRegularExpression('/#\d+/', $row['record'] ?? '');
            foreach (array_keys($row) as $field) {
                $this->assertStringEndsNotWith('_id', $field);
            }
        }
    }

    public function test_required_reason_matches_validation_in_both_languages(): void
    {
        $payment = $this->receipt();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
                ->call('openReversalReview')->assertSee(__('money.required_reason'))
                ->assertDontSee(__('money.reason'))->assertSeeHtml('minlength="3"')
                ->call('confirmReversalReview')->assertHasErrors(['reversalReason' => 'required'])
                ->assertSee(__('validation.required', ['attribute' => __('validation.attributes.reversalReason')]))
                ->assertSeeHtml('aria-describedby="review-reason-error"')
                ->set('reversalReason', 'ab')->call('confirmReversalReview')->assertHasErrors(['reversalReason' => 'min']);
        }
        $this->assertFalse($payment->fresh()->is_reversed);
    }

    public function test_locale_change_preserves_economic_review(): void
    {
        $payment = $this->receipt();
        $page = Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])->call('openReversalReview');
        app()->setLocale('ar');
        $page->set('reversalReason', 'Correct receipt')->call('confirmReversalReview')->assertHasNoErrors();
        $this->assertTrue($payment->fresh()->is_reversed);
    }

    public function test_added_credit_application_requires_refreshed_review_of_every_invoice(): void
    {
        $first = $this->invoice('30');
        $second = $this->invoice('40');
        $payment = $this->receipt('100', '3.50', [['sales_invoice_id' => $first->id, 'allocated_amount' => '30']]);
        $page = Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
            ->call('openReversalReview')->assertSee($first->invoice_number)->assertDontSee('wire:confirm=', false);
        app(ApplyCustomerPaymentCreditAction::class)->execute($payment, $this->owner, [
            'application_date' => '2026-10-02', 'idempotency_key' => 'review-added-credit',
            'allocations' => [['sales_invoice_id' => $second->id, 'allocated_amount' => '40']],
        ]);
        $page->set('reversalReason', 'Correct full receipt')->call('confirmReversalReview')
            ->assertHasErrors('review')->assertSee($second->invoice_number)->assertSee($first->invoice_number);
        $this->assertFalse($payment->fresh()->is_reversed);
        $page->call('confirmReversalReview')->assertHasNoErrors();
        $this->assertTrue($payment->fresh()->is_reversed);
        $this->assertSame('30.000000', (string) $first->calculateOutstanding()->toScale(6));
        $this->assertSame('40.000000', (string) $second->calculateOutstanding()->toScale(6));
    }
}
