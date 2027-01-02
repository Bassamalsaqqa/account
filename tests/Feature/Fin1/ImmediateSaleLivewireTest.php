<?php

declare(strict_types=1);

namespace Tests\Feature\Fin1;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\PaymentDetail;
use App\Models\CommandReceipt;
use App\Models\Currency;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\SalesInvoice;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

final class ImmediateSaleLivewireTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesFixtures();
    }

    private function draft(): SalesInvoice
    {
        return app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'USD', 'exchange_rate' => '3.5',
            'issue_date' => '2026-10-29', 'document_locale' => 'en',
            'lines' => [['item_description' => 'Manual description preserved', 'quantity' => '1', 'unit_price' => '100']],
        ]);
    }

    /** @return Testable<InvoiceForm> */
    private function form(SalesInvoice $invoice): Testable
    {
        return Livewire::test(InvoiceForm::class, ['publicId' => $invoice->public_id]);
    }

    public function test_cash_change_credit_and_partial_debt_cannot_look_like_zero(): void
    {
        Currency::firstOrCreate(['code' => 'KWD'], ['name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'minor_units' => 3, 'active' => true]);
        $this->company->currencies()->updateOrCreate(['currency_code' => 'KWD'], ['enabled' => true, 'is_base' => false]);
        $account = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'cash', 'name_ar' => 'صندوق كويتي', 'currency_code' => 'KWD',
        ]);
        $invoice = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'KWD', 'exchange_rate' => '10',
            'issue_date' => '2026-10-29', 'document_locale' => 'en',
            'lines' => [['item_description' => 'Test item', 'quantity' => '1', 'unit_price' => '1.230']],
        ]);

        $form = $this->form($invoice)->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $account->id)
            ->set('settlement.exchange_rate', '10')->set('settlement.amount', '1.234')
            ->assertSeeHtmlInOrder(['data-cash-excess', '>0.004 KWD<', '>0.004 KWD<'])
            ->set('cashExcess', 'credit')->assertSee('1.234 KWD')
            ->assertSetStrict('settlement.amount', '1.234');
        $form->set('settlement.mode', 'partial')->set('settlement.amount', '1.226')
            ->assertSeeHtmlInOrder(['settlement-prospective-summary', '0.004 KWD'])
            ->set('settlement.amount', 'invalid')->assertDontSee('0.004 KWD');
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_unpaid_is_the_default_and_keeps_the_existing_two_step_workflow(): void
    {
        $invoice = $this->draft();
        $this->form($invoice)->assertSet('settlement.mode', 'unpaid')
            ->call('save', true)->assertHasNoErrors()->assertSet('showPreview', true)
            ->assertSet('settlementPreview', false)->call('confirmPost')
            ->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue($invoice->fresh()->isPosted());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_explicit_confirm_button_posts_without_a_second_review_for_an_optional_due_date(): void
    {
        $invoice = $this->draft();
        $this->form($invoice)->call('saveAndConfirm')
            ->assertHasNoErrors()->assertSet('showPreview', false)
            ->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue($invoice->fresh()->isPosted());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_explicit_confirm_preserves_atomic_partial_payment_and_allocation(): void
    {
        $invoice = $this->draft();
        $form = $this->form($invoice)->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', '40')->set('settlement.invoice_amount', '40')
            ->set('settlement.exchange_rate', '3.5')->call('saveAndConfirm')
            ->assertHasNoErrors()->assertNoRedirect()->assertSet('showPreview', true);
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
        $form->call('confirmPost')
            ->assertHasNoErrors()->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue($invoice->fresh()->isPosted());
        $this->assertSame('60.000000', (string) $invoice->fresh()->calculateOutstanding());
        $this->assertDatabaseCount('customer_payments', 1);
    }

    public function test_paid_preview_and_explicit_confirmation_render_and_post_in_both_locales(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $invoice = $this->draft();
            $component = $this->form($invoice)->set('settlement.mode', 'partial')
                ->set('settlement.money_account_id', (string) $this->cash->id)
                ->set('settlement.amount', '40')->set('settlement.invoice_amount', '40')
                ->set('settlement.exchange_rate', '3.5')->assertSee(__('commands.preview_title'))
                ->call('saveAndConfirm', true)
                ->assertHasNoErrors()->assertSet('showPreview', true)->assertSet('settlementPreview', true)
                ->assertSee(__('fin1.review'))->assertSet('previewData.settlement.outstanding_invoice_amount', '60.000000');
            $this->assertTrue($invoice->fresh()->isDraft());
            $component->call('confirmPost')->assertRedirect(route('invoices.show', $invoice->public_id));
            $this->assertTrue($invoice->fresh()->isPosted());
        }
        $this->assertDatabaseCount('customer_payments', 2);
    }

    public function test_payment_validation_preserves_saved_draft_and_manual_values(): void
    {
        $invoice = $this->draft();
        $this->form($invoice)->set('notes', 'Manual note retained')->set('settlement.mode', 'full')
            ->set('settlement.amount', '')->set('settlement.money_account_id', '')
            ->call('save', true)->assertHasErrors(['settlement.amount', 'settlement.money_account_id'])
            ->assertSee(__('fin1.saved_draft'))->assertSeeHtml('data-form-attention')
            ->assertDontSeeHtml('x-init="$el.focus()"')
            ->assertSet('notes', 'Manual note retained')->assertSet('lines.0.item_description', 'Manual description preserved')
            ->assertSet('showPreview', false)->assertNoRedirect();
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertSame('Manual note retained', $invoice->fresh()->notes);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('posting_batches', 0);
    }

    public function test_typing_the_total_as_a_partial_payment_gives_inline_advice_without_submit_focus_or_a_save_claim(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $new = Livewire::test(InvoiceForm::class)
                ->call('addLine', true)->set('lines.0.item_description', 'Service')
                ->set('lines.0.unit_price', '100')->call('recalculate')
                ->assertSetStrict('previewGrandTotal', '100.00')->assertSet('invoice', null);
            $draft = $this->draft();
            $existing = $this->form($draft)->set('settlement.money_account_id', (string) $this->cash->id);

            foreach ([$new, $existing] as $page) {
                $page->set('settlement.mode', 'partial')->set('settlement.amount', '100')
                    ->assertSee(__('fin1.partial_amount_exceeds_total', [], $locale))
                    ->assertSeeHtml('aria-describedby="settlement-amount-error"')
                    ->assertSeeHtml('id="settlement-amount-error"')
                    ->assertDontSee(__('fin1.correct_fields'))->assertDontSee(__('fin1.saved_draft'))
                    ->assertDontSeeHtml('data-form-attention')->assertDontSeeHtml('x-init="$el.focus()"')
                    ->set('settlement.amount', '40')->assertSetStrict('prospectiveRemainingBalance', '60.00')
                    ->assertDontSeeHtml('id="settlement-amount-error"');
            }
            $existing->set('settlement.amount', '')->call('save', true)
                ->assertHasErrors('settlement.amount')->assertSee(__('fin1.saved_draft', [], $locale));
            $this->assertTrue($draft->fresh()->isDraft());
        }
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('posting_batches', 0);
    }

    public function test_dismissal_and_invalid_retry_do_not_restore_one_step_posting(): void
    {
        $invoice = $this->draft();
        $this->mock(PostSalesInvoiceAction::class, function ($mock): void {
            $mock->shouldReceive('execute')->once()->andThrow(new \InvalidArgumentException('Stale review'));
        });
        $form = $this->form($invoice)->call('saveAndConfirm')->assertNoRedirect()
            ->assertSet('previewError', __('commands.preview_expired'))->assertSet('needsFreshReview', true);
        $this->app->forgetInstance(PostSalesInvoiceAction::class);
        $this->assertTrue($invoice->fresh()->isDraft());
        $receipts = CommandReceipt::where('action', 'sales_invoice.execute')->where('sales_invoice_id', $invoice->id);
        $this->assertSame(0, $receipts->count());
        $form->set('lines.0.quantity', '0')->call('saveAndConfirm')->assertHasErrors()
            ->assertSet('previewError', null)->assertSet('needsFreshReview', true);
        $form->call('confirmPost')->assertSet('previewError', __('commands.preview_expired'))->set('previewError', null)
            ->set('lines.0.quantity', '1')->call('saveAndConfirm')->assertHasNoErrors()
            ->assertNoRedirect()->assertSet('showPreview', true)->assertSet('needsFreshReview', false);
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertSame(0, $receipts->count());
        $form->call('confirmPost')->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertTrue($invoice->fresh()->isPosted());
        $this->assertSame(1, $receipts->count());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_editing_payment_after_preview_requires_new_review(): void
    {
        $invoice = $this->draft();
        $form = $this->form($invoice)->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', '100')->set('settlement.exchange_rate', '3.5')
            ->call('save', true)->assertSet('showPreview', true)
            ->set('settlement.amount', '120')->assertSet('showPreview', false)
            ->call('confirmPost')->assertNoRedirect()->assertSet('settlement.amount', '120');
        $page = HTMLDocument::createFromString($form->html(false), LIBXML_NOERROR);
        $this->assertSame(1, $page->querySelectorAll('#invoice-actions [role="alert"]')->length);
        $this->assertSame(__('commands.preview_expired'), trim($page->querySelector('#invoice-actions #invoice-review-error')->textContent));
        $this->assertSame(1, $page->querySelectorAll('#invoice-actions button[data-mobile-confirm][aria-describedby="invoice-review-error"]')->length);
        $form->set('settlement.amount', '100')->call('saveAndConfirm', true)->assertNoRedirect()->assertSet('showPreview', true)
            ->assertSet('previewError', null);
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_check_metadata_is_reviewed_and_received_without_cash_account(): void
    {
        $invoice = $this->draft();
        $this->form($invoice)->set('settlement.mode', 'full')->set('settlement.payment_method', 'check')
            ->set('settlement.amount', '100')->set('settlement.exchange_rate', '3.5')
            ->set('settlement.currency_code', 'USD')->set('settlement.check_number', 'SYNTHETIC-UI-CHECK')
            ->set('settlement.payment_date', '2026-10-29')
            ->set('settlement.bank_name', 'Synthetic Bank')->set('settlement.due_date', '2026-11-01')
            ->call('save', true)->assertHasNoErrors()->assertSet('settlementPreview', true)
            ->assertSee('SYNTHETIC-UI-CHECK')->call('confirmPost')
            ->assertRedirect(route('invoices.show', $invoice->public_id));
        $this->assertDatabaseHas('checks', ['check_number' => 'SYNTHETIC-UI-CHECK', 'status' => 'received']);
        $this->assertDatabaseHas('customer_payments', ['payment_method' => 'check', 'money_account_id' => null]);
        $payment = CustomerPayment::where('company_id', $this->company->id)->where('payment_method', 'check')->firstOrFail();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(PaymentDetail::class, ['publicId' => $payment->public_id])
                ->assertSee(__('fin1.check'))->assertSee(__('money.check_number'))
                ->assertDontSee('money.check')->assertDontSee('sales.check');
        }
    }

    public function test_prospective_remaining_balance_updates_for_same_currency_partial_settlement(): void
    {
        $invoice = $this->draft();
        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', '40')
            ->assertHasNoErrors()
            ->assertSet('prospectiveRemainingBalance', '60.00')
            ->assertSet('prospectiveRemainingExact', '60.000000')
            ->assertSee(__('fin1.outstanding_invoice_amount'))
            ->assertSee('60.00 USD');
    }

    public function test_full_cross_currency_excess_pauses_for_credit_review_without_a_client_flag(): void
    {
        $invoice = $this->draft();
        $cashIls = MoneyAccount::where('company_id', $this->company->id)->where('currency_code', 'ILS')->first()
            ?? app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, ['account_type' => 'cash', 'name_ar' => 'صندوق شيكل', 'name_en' => 'Cash ILS', 'currency_code' => 'ILS']);
        $this->form($invoice)->set('settlement.mode', 'full')
            ->set('settlement.money_account_id', (string) $cashIls->id)
            ->set('settlement.amount', '380')->set('settlement.payment_currency_amount', '350')
            ->set('settlement.exchange_rate', '1')->assertSee(__('commands.preview_title'))
            ->call('saveAndConfirm')->assertHasNoErrors()->assertNoRedirect()
            ->assertSet('showPreview', true)->assertSee(__('fin1.customer_credit'))
            ->assertSee('30.00 ILS')->assertSee('350.00 ILS')->assertSee('380.00 ILS');
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_prospective_remaining_balance_updates_for_cross_currency_partial_settlement(): void
    {
        $invoice = $this->draft();
        $cashIls = MoneyAccount::where('company_id', $this->company->id)->where('currency_code', 'ILS')->first()
            ?? app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, ['account_type' => 'cash', 'name_ar' => 'صندوق شيكل', 'name_en' => 'Cash ILS', 'currency_code' => 'ILS']);

        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $cashIls->id)
            ->set('settlement.amount', '350')
            ->set('settlement.invoice_amount', '40')
            ->set('settlement.payment_currency_amount', '140')
            ->set('settlement.exchange_rate', '1')
            ->assertHasNoErrors()
            ->assertSet('prospectiveRemainingBalance', '60.00')
            ->assertSet('prospectiveRemainingExact', '60.000000')
            ->assertSee(__('fin1.outstanding_invoice_amount'))
            ->assertSee('60.00 USD');
    }

    public function test_prospective_balance_handles_invalid_and_overpayment_inputs(): void
    {
        $invoice = $this->draft();

        // Overpayment in same-currency partial settlement
        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', '100')
            ->assertSet('prospectiveRemainingBalance', null)
            ->assertSetStrict('prospectiveBalanceErrorField', 'amount')
            ->assertSee(__('fin1.partial_amount_exceeds_total'));

        // Greater overpayment in same-currency
        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', '120')
            ->assertSet('prospectiveRemainingBalance', null)
            ->assertSetStrict('prospectiveBalanceErrorField', 'amount')
            ->assertSee(__('fin1.partial_amount_exceeds_total'));

        // Invalid non-numeric input
        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $this->cash->id)
            ->set('settlement.amount', 'invalid')
            ->assertSet('prospectiveRemainingBalance', null)
            ->assertSetStrict('prospectiveBalanceErrorField', 'amount')
            ->assertSee(__('fin1.invalid_amount'));

        // Cross-currency overpayment on invoice
        $cashIls = MoneyAccount::where('company_id', $this->company->id)->where('currency_code', 'ILS')->first()
            ?? app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, ['account_type' => 'cash', 'name_ar' => 'صندوق شيكل', 'name_en' => 'Cash ILS', 'currency_code' => 'ILS']);

        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $cashIls->id)
            ->set('settlement.amount', '500')
            ->set('settlement.invoice_amount', '120')
            ->assertSet('prospectiveRemainingBalance', null)
            ->assertSetStrict('prospectiveBalanceErrorField', 'invoice_amount')
            ->assertSeeHtml('aria-describedby="settlement-invoice_amount-error"')
            ->assertSee(__('fin1.partial_amount_exceeds_total'));

        // Cross-currency consumed exceeds payment received
        $this->form($invoice)
            ->set('settlement.mode', 'partial')
            ->set('settlement.money_account_id', (string) $cashIls->id)
            ->set('settlement.amount', '100')
            ->set('settlement.invoice_amount', '40')
            ->set('settlement.payment_currency_amount', '150')
            ->assertSet('prospectiveRemainingBalance', null)
            ->assertSetStrict('prospectiveBalanceErrorField', 'payment_currency_amount')
            ->assertSeeHtml('aria-describedby="settlement-payment_currency_amount-error"')
            ->assertSee(__('fin1.consumed_exceeds_received'));
    }

    public function test_prospective_balance_bilingual_accessible_summary_renders_in_arabic_and_english(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $invoice = $this->draft();
            $this->form($invoice)
                ->set('settlement.mode', 'partial')
                ->set('settlement.money_account_id', (string) $this->cash->id)
                ->set('settlement.amount', '40')
                ->assertHasNoErrors()
                ->assertSee(__('fin1.outstanding_invoice_amount'))
                ->assertSee('60.00 USD')
                ->assertSeeHtmlInOrder([
                    'id="settlement-amount"',
                    'id="settlement-prospective-summary"',
                    '60.00 USD',
                    'id="settlement-method"',
                ])
                ->set('settlement.amount', '150')
                ->assertSee(__('fin1.partial_amount_exceeds_total'));
        }
    }
}
