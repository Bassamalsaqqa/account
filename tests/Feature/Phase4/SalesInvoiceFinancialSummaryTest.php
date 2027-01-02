<?php

declare(strict_types=1);

namespace Tests\Feature\Phase4;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Livewire\Pages\Sales\InvoiceIndex;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class SalesInvoiceFinancialSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Company $company;

    protected Customer $customer;

    protected MoneyAccount $ilsCashAccount;

    protected MoneyAccount $usdCashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['locale' => 'ar']);
        $creator = app(CreateCompanyAction::class);

        $this->company = $creator->execute($this->user, [
            'name_ar' => 'شركة الملخص المالي',
            'base_currency_code' => 'ILS',
        ]);

        app(CompanyContext::class)->setCompany($this->company, $this->user);
        $this->actingAs($this->user);

        $this->customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الفواتير والمدفوعات',
            'active' => true,
            'created_by' => $this->user->id,
        ]);

        $moneyAccountAction = app(CreateMoneyAccountAction::class);

        $this->ilsCashAccount = $moneyAccountAction->execute($this->company, $this->user, [
            'account_type' => MoneyAccount::TYPE_CASH,
            'currency_code' => 'ILS',
            'name_ar' => 'صندوق الشيكل',
            'name_en' => 'ILS Cash Box',
        ]);

        $this->usdCashAccount = $moneyAccountAction->execute($this->company, $this->user, [
            'account_type' => MoneyAccount::TYPE_CASH,
            'currency_code' => 'USD',
            'name_ar' => 'صندوق الدولار',
            'name_en' => 'USD Cash Box',
        ]);
    }

    private function createDraftInvoice(string $currency = 'ILS', string $exchangeRate = '1.0000000000', string $amount = '100.000000'): SalesInvoice
    {
        return app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'currency_code' => $currency,
            'exchange_rate' => $exchangeRate,
            'issue_date' => Carbon::now()->toDateString(),
            'due_date' => Carbon::now()->addDays(30)->toDateString(),
            'lines' => [
                [
                    'product_id' => null,
                    'item_description' => 'خدمة برمجية',
                    'quantity' => '1.000000',
                    'unit_price' => $amount,
                    'discount_type' => 'none',
                    'discount_value' => '0.000000',
                    'tax_rate_id' => null,
                ],
            ],
        ]);
    }

    private function postInvoice(SalesInvoice $invoice): SalesInvoice
    {
        return app(PostSalesInvoiceAction::class)->execute($invoice, $this->user);
    }

    public function test_settling_the_only_invoice_on_the_last_page_recovers_the_filtered_register(): void
    {
        $oldest = $this->postInvoice($this->createDraftInvoice());
        for ($i = 0; $i < 50; $i++) {
            $this->postInvoice($this->createDraftInvoice());
        }

        $filters = ['q' => 'عميل', 'status' => 'outstanding', 'customer' => $this->customer->id, 'page' => 2];
        $list = Livewire::withQueryParams($filters)->test(InvoiceIndex::class)
            ->assertSet('paginators.page', 2)
            ->assertDontSeeHtml('data-trade-clamped-from')
            ->call('gotoPage', 3)
            ->assertSet('paginators.page', 2)
            ->assertSeeHtml('data-trade-clamped-from="3"')
            ->assertViewHas('invoices', fn ($rows) => $rows->pluck('id')->all() === [$oldest->id])
            ->call('openPaymentModal', $oldest->id);

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'amount' => '100.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'last-page-payment',
            'allocations' => [['sales_invoice_id' => $oldest->id, 'allocated_amount' => '100.00']],
        ]);

        $list->dispatch('payment-recorded')->assertSet('payingInvoiceId', null);
        $back = Livewire::withQueryParams($filters)->test(InvoiceIndex::class);
        foreach ([$list, $back] as $register) {
            $register->assertSet('paginators.page', 1)
                ->assertSet('search', $filters['q'])->assertSet('customerFilter', $this->customer->id)
                ->assertSet('statusFilter', 'outstanding')
                ->assertViewHas('invoices', fn ($rows) => $rows->currentPage() === 1 && $rows->count() === 50)
                ->assertDontSeeHtml('id="return-trade-'.$oldest->public_id.'"')
                ->assertSeeHtml(['data-trade-page="1"', 'data-trade-clamped-from="2"']);
        }
    }

    public function test_unpaid_filter_follows_exact_outstanding_across_receipts_and_reversal(): void
    {
        $draft = $this->createDraftInvoice();
        $partial = $this->postInvoice($this->createDraftInvoice(amount: '125'));
        $paid = $this->postInvoice($this->createDraftInvoice());
        $payment = app(PostCustomerPaymentAction::class)->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'amount' => '200.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'invoice-list-payment',
            'allocations' => [
                ['sales_invoice_id' => $partial->id, 'allocated_amount' => '100.00'],
                ['sales_invoice_id' => $paid->id, 'allocated_amount' => '100.00'],
            ],
        ]);

        $list = Livewire::test(InvoiceIndex::class)->set('statusFilter', 'outstanding');
        $this->assertSame([$partial->id], $list->viewData('invoices')->pluck('id')->all());
        $this->assertTrue($list->viewData('summaries')[$partial->id]['outstanding']->isEqualTo('25'));
        $list->assertSeeHtml('href="'.route('invoices.show', $partial->public_id).'"')
            ->assertDontSeeHtml('href="'.route('invoices.show', $draft->public_id).'"')
            ->assertSeeHtml('data-restore-focus')
            ->assertSeeHtmlInOrder([__('refinement_lists.due'), '25.00 ILS', __('sales.total'), '125.00 ILS'])
            ->assertDontSeeHtml('correction=delete');

        $filters = ['status' => 'partial', 'customer' => $this->customer->id, 'date' => now()->toDateString()];
        $partialList = Livewire::withQueryParams($filters)->test(InvoiceIndex::class)
            ->assertSeeHtml('wire:model.live.change="dateFilter"')
            ->assertSet('dateFilter', $filters['date'])->assertSet('statusFilter', 'partial');
        $this->assertSame([$partial->id], $partialList->viewData('invoices')->pluck('id')->all());
        $partialList->set('dateFilter', now()->subDay()->toDateString());
        $this->assertSame(0, $partialList->viewData('invoices')->total());
        $partialList->set('dateFilter', '2026-02-31')->assertSeeHtml('id="invoice-date-error"');
        $this->assertSame(0, $partialList->viewData('invoices')->total());
        $partialList->set('dateFilter', '');

        app(ReverseCustomerPaymentAction::class)->execute($payment, $this->user, 'Reversal test');
        $partialList->call('$refresh');
        $this->assertSame(0, $partialList->viewData('invoices')->total());
        $list->call('$refresh');
        $this->assertSame([$paid->id, $partial->id], $list->viewData('invoices')->pluck('id')->all());
        $list->set('search', $paid->invoice_number)->set('customerFilter', $this->customer->id);
        $this->assertSame([$paid->id], $list->viewData('invoices')->pluck('id')->all());
        $this->assertTrue($list->viewData('summaries')[$paid->id]['outstanding']->isEqualTo('100'));
    }

    public function test_draft_invoice_summary_returns_zero_and_unpaid(): void
    {
        $draft = $this->createDraftInvoice();

        $summary = $draft->calculateFinancialSummary();

        $this->assertTrue($summary['paid']->isZero());
        $this->assertTrue($summary['returned']->isZero());
        $this->assertTrue($summary['outstanding']->isZero());
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_UNPAID, $summary['payment_status']);

        $this->assertTrue($draft->calculateOutstanding()->isZero());
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_UNPAID, $draft->derivedPaymentStatus());
    }

    public function test_posted_unpaid_invoice_returns_full_outstanding(): void
    {
        $invoice = $this->postInvoice($this->createDraftInvoice('ILS', '1.0000000000', '150.000000'));

        $summary = $invoice->calculateFinancialSummary();

        $this->assertTrue($summary['paid']->isZero());
        $this->assertTrue($summary['returned']->isZero());
        $this->assertTrue($summary['outstanding']->isEqualTo(BigDecimal::of('150.000000')));
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_UNPAID, $summary['payment_status']);
    }

    public function test_partially_and_fully_paid_invoice_summary_states(): void
    {
        $invoice = $this->postInvoice($this->createDraftInvoice('ILS', '1.0000000000', '200.000000'));

        $paymentAction = app(PostCustomerPaymentAction::class);
        $payment1 = $paymentAction->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => Carbon::now()->toDateString(),
            'idempotency_key' => 'summary-part-'.(string) Carbon::now()->timestamp,
            'payment_method' => CustomerPayment::METHOD_CASH,
            'amount' => '80.000000',
            'exchange_rate' => '1.0000000000',
            'allocations' => [
                [
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => '80.000000',
                ],
            ],
        ]);

        $summaryPart = $invoice->calculateFinancialSummary();
        $this->assertTrue($summaryPart['paid']->isEqualTo(BigDecimal::of('80.000000')));
        $this->assertTrue($summaryPart['outstanding']->isEqualTo(BigDecimal::of('120.000000')));
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_PARTIALLY_PAID, $summaryPart['payment_status']);

        // Complete remaining 120
        $paymentAction->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => Carbon::now()->toDateString(),
            'idempotency_key' => 'summary-full-'.(string) Carbon::now()->timestamp,
            'payment_method' => CustomerPayment::METHOD_CASH,
            'amount' => '120.000000',
            'exchange_rate' => '1.0000000000',
            'allocations' => [
                [
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => '120.000000',
                ],
            ],
        ]);

        $summaryFull = $invoice->calculateFinancialSummary();
        $this->assertTrue($summaryFull['paid']->isEqualTo(BigDecimal::of('200.000000')));
        $this->assertTrue($summaryFull['outstanding']->isZero());
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_PAID, $summaryFull['payment_status']);
    }

    public function test_reversed_payment_is_excluded_from_financial_summary(): void
    {
        $invoice = $this->postInvoice($this->createDraftInvoice('ILS', '1.0000000000', '100.000000'));

        $paymentAction = app(PostCustomerPaymentAction::class);
        $payment = $paymentAction->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => Carbon::now()->toDateString(),
            'idempotency_key' => 'summary-rev-'.(string) Carbon::now()->timestamp,
            'payment_method' => CustomerPayment::METHOD_CASH,
            'amount' => '100.000000',
            'exchange_rate' => '1.0000000000',
            'allocations' => [
                [
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => '100.000000',
                ],
            ],
        ]);

        $this->assertSame(SalesInvoice::PAYMENT_STATUS_PAID, $invoice->derivedPaymentStatus());

        // Reverse receipt
        app(ReverseCustomerPaymentAction::class)->execute($payment, $this->user, 'Reversal test');

        $summary = $invoice->calculateFinancialSummary();
        $this->assertTrue($summary['paid']->isZero());
        $this->assertTrue($summary['outstanding']->isEqualTo(BigDecimal::of('100.000000')));
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_UNPAID, $summary['payment_status']);
    }

    public function test_void_invoice_summary_returns_zero_and_unpaid(): void
    {
        $invoice = $this->postInvoice($this->createDraftInvoice('ILS', '1.0000000000', '100.000000'));
        $this->assertSame(SalesInvoice::STATUS_POSTED, $invoice->status);

        app(VoidSalesInvoiceAction::class)->execute($invoice, $this->user, 'Cancel invoice');

        $invoice->refresh();
        $this->assertSame(SalesInvoice::STATUS_VOID, $invoice->status);

        $summary = $invoice->calculateFinancialSummary();
        $this->assertTrue($summary['paid']->isZero());
        $this->assertTrue($summary['returned']->isZero());
        $this->assertTrue($summary['outstanding']->isZero());
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_UNPAID, $summary['payment_status']);
    }

    public function test_foreign_currency_invoice_computes_in_invoice_currency(): void
    {
        $usdInvoice = $this->postInvoice($this->createDraftInvoice('USD', '3.5000000000', '100.000000'));

        $paymentAction = app(PostCustomerPaymentAction::class);
        $paymentAction->execute($this->company, $this->user, [
            'customer_id' => $this->customer->id,
            'money_account_id' => $this->usdCashAccount->id,
            'payment_date' => Carbon::now()->toDateString(),
            'idempotency_key' => 'usd-summary-'.(string) Carbon::now()->timestamp,
            'payment_method' => CustomerPayment::METHOD_CASH,
            'amount' => '40.000000',
            'exchange_rate' => '3.6000000000',
            'allocations' => [
                [
                    'sales_invoice_id' => $usdInvoice->id,
                    'allocated_amount' => '40.000000',
                ],
            ],
        ]);

        $summary = $usdInvoice->calculateFinancialSummary();
        $this->assertTrue($summary['paid']->isEqualTo(BigDecimal::of('40.000000')));
        $this->assertTrue($summary['outstanding']->isEqualTo(BigDecimal::of('60.000000')));
        $this->assertSame(SalesInvoice::PAYMENT_STATUS_PARTIALLY_PAID, $summary['payment_status']);
    }
}
