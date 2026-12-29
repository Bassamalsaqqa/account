<?php

declare(strict_types=1);

namespace Tests\Feature\ProductExperience;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Company\UpdateCompanyCurrenciesAction;
use App\Actions\Sales\ApplyCustomerPaymentCreditAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Livewire\Pages\Customers\CustomerDetail;
use App\Livewire\Pages\Sales\CustomerStatementView;
use App\Livewire\Pages\Sales\InvoiceDetail;
use App\Models\Customer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\SalesCorrectionFixtures;
use Tests\TestCase;

class CustomerDetailPresentationTest extends TestCase
{
    use RefreshDatabase;
    use SalesCorrectionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->salesFixtures();
    }

    public function test_null_customer_currency_displays_company_ils_code_and_precision(): void
    {
        $this->customer->update(['default_currency_code' => null]);
        $this->invoice('12.34', '1', 'ILS');

        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->assertViewHas('defaultCurr', 'ILS')->assertViewHas('totalOutstanding', '12.340000')
            ->assertSee('12.34 ILS')->assertSee('ILS');
    }

    public function test_null_customer_currency_keeps_exact_jod_balance_with_two_decimal_display(): void
    {
        app(CompanyContext::class)->clear();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة الدينار', 'base_currency_code' => 'JOD']);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        session(['active_company_id' => $this->company->id]);
        $this->customer = Customer::create(['company_id' => $this->company->id, 'name_ar' => 'عميل الدينار',
            'default_currency_code' => null, 'created_by' => $this->owner->id]);
        $this->invoice('12.345', '1', 'JOD');

        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->assertViewHas('defaultCurr', 'JOD')->assertViewHas('totalOutstanding', '12.345000')
            ->assertSee('12.35 JOD')->assertDontSee('12.345 JOD');
    }

    public function test_credit_limit_is_labelled_in_company_base_currency_even_when_customer_uses_jod(): void
    {
        $this->customer->update(['default_currency_code' => 'JOD', 'credit_limit' => '123.450000']);
        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->assertViewHas('defaultCurr', 'JOD')->assertViewHas('baseCurrency', 'ILS')
            ->assertSee('123.45 ILS')->assertDontSee('123.450 JOD');
    }

    public function test_permission_revocation_blocks_an_already_open_customer_detail(): void
    {
        $component = Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id]);
        $role = $this->owner->roles()->firstOrFail();
        $this->assertInstanceOf(Role::class, $role);
        $role->revokePermissionTo('customers.view');
        $component->set('activeTab', 'invoices')->assertForbidden();
    }

    /** @return list<array{string, string, string}> */
    public static function documentTabs(): array
    {
        return [
            ['invoices', 'sales.invoice.view', 'tabInvoices'],
            ['quotations', 'sales.quote.view', 'tabQuotations'],
            ['payments', 'money.receipt.view', 'tabPayments'],
            ['returns', 'sales.return.view', 'tabReturns'],
        ];
    }

    #[DataProvider('documentTabs')]
    public function test_history_requires_current_access_to_that_document(string $tab, string $permission, string $rows): void
    {
        $this->invoice();
        $this->quote();
        $this->receipt();
        $params = ['publicId' => $this->customer->public_id];
        $page = Livewire::withQueryParams(['tab' => $tab])->test(CustomerDetail::class, $params)
            ->assertOk()->assertSet('activeTab', $tab)->assertSeeHtml('id="tab-customer-'.$tab.'"')
            ->assertViewHas($rows, static fn ($data) => $data instanceof LengthAwarePaginator);
        $this->owner->roles()->firstOrFail()->revokePermissionTo($permission);
        $page->call('$refresh')->assertOk()->assertSet('activeTab', 'overview')
            ->assertViewHas($rows, [])->assertDontSeeHtml('id="tab-customer-'.$tab.'"')
            ->assertSeeHtml('id="tab-customer-statement"');
        $page->set('activeTab', $tab)->assertSet('activeTab', 'overview')->assertViewHas($rows, []);
        Livewire::withQueryParams(['tab' => $tab])->test(CustomerDetail::class, $params)
            ->assertSet('activeTab', 'overview')->assertDontSeeHtml('id="tab-customer-'.$tab.'"')
            ->assertViewHas($rows, []);
    }

    public function test_statement_and_unknown_tabs_fall_back_to_the_visible_overview(): void
    {
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.statement.view');
        Livewire::withQueryParams(['tab' => 'statement'])->test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->assertSet('activeTab', 'overview')->assertDontSeeHtml('id="tab-customer-statement"')
            ->set('activeTab', 'other')->assertSet('activeTab', 'overview')->assertSeeHtml('aria-labelledby="tab-customer-overview"');
    }

    public function test_company_switch_blocks_an_already_open_customer_detail(): void
    {
        $component = Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id]);
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        session(['active_company_id' => $other->id]);
        $component->set('activeTab', 'invoices')->assertForbidden();
    }

    public function test_foreign_company_customer_cannot_be_opened(): void
    {
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
        app(CompanyContext::class)->setCompany($other, $this->owner);
        session(['active_company_id' => $other->id]);
        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])->assertNotFound();
    }

    public function test_deleted_customer_does_not_reuse_the_open_components_cached_model(): void
    {
        $component = Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id]);
        $this->customer->delete();
        $component->set('activeTab', 'notes')->assertNotFound();
    }

    public function test_statement_dates_follow_company_timezone_at_new_year_boundary(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(22, 30));
        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->assertSet('statementFrom', '2027-01-01')->assertSet('statementTo', '2027-01-01');
    }

    /** @return list<array{string, class-string}> */
    public static function statementViews(): array
    {
        return [
            ['ar', CustomerDetail::class], ['ar', CustomerStatementView::class],
            ['en', CustomerDetail::class], ['en', CustomerStatementView::class],
        ];
    }

    #[DataProvider('statementViews')]
    public function test_statements_show_undated_debt_separately_from_credit_and_dated_items(string $locale, string $screen): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 10, 10)->setTime(12, 0));
        $this->owner->update(['locale' => $locale]);
        app()->setLocale($locale);
        $this->invoice('132.75', '1', 'ILS');
        $this->invoice('17.25', '1', 'ILS', ['due_date' => '2026-10-05']);
        $this->invoice('15');
        $this->receipt('5');

        $page = Livewire::test($screen, ['publicId' => $this->customer->public_id]);
        if ($screen === CustomerDetail::class) {
            $page->set('activeTab', 'statement');
        }
        $page->assertSee($locale === 'ar' ? 'بدون تاريخ استحقاق' : 'No due date')
            ->assertSee($locale === 'ar' ? 'سند قبض' : 'Receipt')
            ->assertDontSee('(invoice)')->assertDontSee('(payment)')
            ->assertSee('10.00 USD');
        $this->assertAgingFigures($page->html(), [
            'ILS' => ['unspecified' => '132.75', 'days_1_30' => '17.25', 'total' => '150.00', 'unapplied_credit' => '0.00', 'net_due' => '150.00'],
            'USD' => ['unspecified' => '15.00', 'days_1_30' => '0.00', 'total' => '15.00', 'unapplied_credit' => '5.00', 'net_due' => '10.00'],
        ], $locale);
    }

    public function test_open_invoices_and_unused_credit_follow_the_statement_cutoff_even_when_the_receipt_predates_the_period(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 10, 10)->setTime(12, 0));
        $usd = $this->invoice();
        $this->receipt('40', '3.50', [['sales_invoice_id' => $usd->id, 'allocated_amount' => '40']], 'usd-receipt');
        $ils = $this->invoice('500', '1', 'ILS', ['due_date' => '2026-10-02']);
        $this->cash = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'cash', 'name_ar' => 'صندوق الشيكل', 'currency_code' => 'ILS',
        ]);
        $receipt = $this->receipt('150', '1', [['sales_invoice_id' => $ils->id, 'allocated_amount' => '120']], 'ils-receipt');
        app(ApplyCustomerPaymentCreditAction::class)->execute($receipt, $this->owner, [
            'application_date' => '2026-10-06', 'idempotency_key' => 'apply-remainder',
            'allocations' => [['sales_invoice_id' => $ils->id, 'allocated_amount' => '30']],
        ]);
        app(ReverseCustomerPaymentAction::class)->execute($receipt, $this->owner, 'Correction', '2026-10-08');

        $page = Livewire::withQueryParams(['from' => '2026-10-03', 'to' => '2026-10-05'])
            ->test(CustomerStatementView::class, ['publicId' => $this->customer->public_id]);
        $this->assertAgingFigures($page->html(), [
            'ILS' => ['total' => '380.00', 'days_1_30' => '380.00', 'unapplied_credit' => '30.00', 'net_due' => '350.00'],
            'USD' => ['total' => '60.00', 'unapplied_credit' => '0.00', 'net_due' => '60.00'],
        ]);
        $page->set('toDate', '2026-10-06');
        $this->assertAgingFigures($page->html(), [
            'ILS' => ['total' => '350.00', 'unapplied_credit' => '0.00', 'net_due' => '350.00'],
        ]);
        $page->set('toDate', '2026-10-08');
        $this->assertAgingFigures($page->html(), [
            'ILS' => ['total' => '500.00', 'unapplied_credit' => '0.00', 'net_due' => '500.00'],
        ]);
    }

    public function test_net_customer_credit_requires_a_common_cutoff(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 10, 1)->setTime(12, 0));
        $this->invoice('20.04', extra: ['issue_date' => '2026-10-01']);
        $this->receipt('25.07'); // Tomorrow's receipt is included in the unbounded ledger.
        $page = Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->set('activeTab', 'statement')->set('statementTo', '')
            ->assertSee(__('sales.aging_through_today'))
            ->assertDontSeeHtml('data-aging="unapplied_credit"')->assertDontSeeHtml('data-aging="net_credit"');
        $page->set('statementTo', '2026-10-02')->assertDontSee(__('sales.aging_through_today'))
            ->assertDontSeeHtml('data-aging="net_due"');
        $this->assertAgingFigures($page->html(), [
            'USD' => ['total' => '20.04', 'unapplied_credit' => '25.07', 'net_credit' => '5.03'],
        ]);
    }

    /** @param array<string, array<string, string>> $currencies */
    private function assertAgingFigures(string $html, array $currencies, ?string $locale = null): void
    {
        $dom = new \DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        foreach ($currencies as $currency => $figures) {
            $selector = "//dl[@data-aging-currency='$currency']";
            $this->assertSame(9, $xpath->query("$selector/div/dd")->length);
            foreach ($figures as $bucket => $amount) {
                $row = "$selector/div[@data-aging='$bucket']";
                $this->assertSame($amount.' '.$currency, $xpath->evaluate("normalize-space($row/dd/bdi[@dir='ltr'])"));
                $key = 'sales.'.match ($bucket) {
                    'total' => 'aging_outstanding', 'days_1_30' => 'aging_1_30', default => 'aging_'.$bucket,
                };
                $this->assertNotSame($key, __($key, [], $locale));
                $this->assertSame(__($key, [], $locale), $xpath->evaluate("normalize-space($row/dt)"));
            }
        }
    }

    public function test_customer_statement_tab_keeps_invalid_dates_editable_without_displaying_or_exporting_results(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 10, 10)->setTime(12, 0));
        $this->invoice('132.75', '1', 'ILS');
        Livewire::test(CustomerDetail::class, ['publicId' => $this->customer->public_id])
            ->set('activeTab', 'statement')
            ->set('statementFrom', '2026-10-11')->assertHasErrors('statementDates')
            ->assertViewHas('statementData', fn ($data) => $data === null)->assertDontSee(__('sales.download_pdf'))
            ->assertSeeHtml('id="statement-from"')
            ->set('statementFrom', '2026-02-30')->assertHasErrors('statementDates')
            ->set('statementFrom', '')->assertHasNoErrors('statementDates')->assertSee('132.75 ILS')
            ->set('statementTo', '')->assertHasNoErrors('statementDates')->assertSee(__('sales.download_pdf'))
            ->set('statementTo', 'invalid')->assertHasErrors('statementDates')
            ->set('statementTo', '2026-10-02')->assertHasNoErrors('statementDates')->assertSee('132.75 ILS');
    }

    public function test_linked_invoice_labels_base_figures_in_the_company_currency_and_does_not_negate_zero(): void
    {
        $invoice = $this->invoice('100');
        $this->receipt('100', '3.60', [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '100']]);
        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            Livewire::test(InvoiceDetail::class, ['publicId' => $invoice->public_id])
                ->assertSee(__('documents.base_currency'))->assertSee('350.00 ILS')
                ->assertSee(__('sales.cogs'))->assertSee(__('sales.realized_fx'))->assertSee('10.00 ILS')
                ->assertDontSee('(Base)')->assertDontSee('-0.00 USD');
        }
        $role = $this->owner->roles()->firstOrFail();
        $this->assertInstanceOf(Role::class, $role);
        $role->revokePermissionTo('inventory.cost.view');
        $role->revokePermissionTo('reports.financial.view');
        Livewire::test(InvoiceDetail::class, ['publicId' => $invoice->public_id])
            ->assertDontSee(__('sales.cogs'))->assertDontSee(__('sales.realized_fx'))
            ->assertDontSee('10.00 ILS')->assertSee('350.00 ILS');
    }

    public function test_linked_invoice_retains_a_real_discount_and_the_posted_base_total(): void
    {
        $invoice = $this->invoice(extra: ['lines' => [[
            'item_description' => 'Service', 'quantity' => '1', 'unit_price' => '100',
            'discount_type' => 'fixed', 'discount_value' => '2.50',
        ]]]);
        Livewire::test(InvoiceDetail::class, ['publicId' => $invoice->public_id])
            ->assertSee('-2.50 USD')->assertSee('97.50 USD')->assertSee('341.25 ILS');
    }

    public function test_draft_invoice_never_relabels_an_old_base_total_after_a_currency_change(): void
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'USD', 'exchange_rate' => '3.50',
            'issue_date' => '2026-10-02', 'due_date' => null,
            'lines' => [['item_description' => 'Service', 'quantity' => '1', 'unit_price' => '100']],
        ]);
        $this->company = app(UpdateCompanyCurrenciesAction::class)->execute(
            $this->company, 'JOD', ['ILS' => true, 'USD' => true, 'JOD' => true], $this->owner,
        );
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assertSame('350.000000', $draft->refresh()->grand_total_base);
        Livewire::test(InvoiceDetail::class, ['publicId' => $draft->public_id])
            ->assertSee('100.00 USD')->assertDontSee('350.00 JOD')->assertDontSee(__('documents.base_currency'));
    }
}
