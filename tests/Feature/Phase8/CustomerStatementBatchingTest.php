<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Accounting\ReverseOpeningTradeItemAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\ApplyCustomerPaymentCreditAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Actions\Sales\VoidSalesReturnAction;
use App\Application\Reporting\Exceptions\InvalidReportFilterException;
use App\Application\Reporting\Queries\CustomerStatementReportQuery;
use App\Application\Reporting\Support\TradeAgingCalculator;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Customer;
use App\Models\OpeningTradeItem;
use App\Models\PublicShare;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Sales\PublicShareService;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;

final class CustomerStatementBatchingTest extends Phase8TestCase
{
    public function test_batched_customer_statement_and_aging_preserve_exact_figures_with_bounded_queries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل كشف حساب مجمّع',
            'name_en' => 'Batched Statement Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // Opening item (partially paid)
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-01',
            amount: '200.00',
            currencyCode: 'ILS',
            exchangeRate: '1.0000000000',
            actor: $this->owner,
            idempotencyKey: 'stmt-batch-open-1',
            originalReference: 'OPEN-BATCH-1',
            dueDate: '2026-08-15',
        );

        // 40 invoices spanning aging buckets
        $invoices = [];
        for ($i = 0; $i < 40; $i++) {
            [$issueDate, $dueDate] = match ($i % 5) {
                0 => ['2026-10-01', '2026-11-10'], // current
                1 => ['2026-10-01', '2026-10-15'], // 1-30
                2 => ['2026-09-01', '2026-09-15'], // 31-60
                3 => ['2026-08-01', '2026-08-15'], // 61-90
                default => ['2026-10-01', null],   // unspecified
            };
            $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'lines' => [['item_description' => 'Item '.$i, 'quantity' => '1', 'unit_price' => '100.00']],
            ]);
            $invoices[] = app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        }

        // Return linked to first invoice + partial payment + reversed payment
        $firstInvoiceLine = $invoices[0]->lines()->firstOrFail();
        $retDraft = app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
            'sales_invoice_id' => $invoices[0]->id,
            'issue_date' => '2026-10-05',
            'lines' => [['sales_invoice_line_id' => $firstInvoiceLine->id, 'quantity' => '0.25']],
        ]);
        app(PostSalesReturnAction::class)->execute($retDraft, $this->owner);

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '90.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'stmt-batch-pay-1',
            'allocations' => [
                ['sales_invoice_id' => $invoices[1]->id, 'allocated_amount' => '40.00'],
                ['opening_trade_item_id' => $opening->id, 'allocated_amount' => '50.00'],
            ],
        ]);

        $reversedPay = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-12',
            'payment_method' => 'cash',
            'amount' => '30.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'stmt-batch-pay-rev',
            'allocations' => [],
        ]);
        app(ReverseCustomerPaymentAction::class)->execute($reversedPay, $this->owner, 'Test reversal', '2026-10-15');

        $this->activateUser($this->owner);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $statement = app(CustomerStatementQuery::class)->execute($customer, '2026-10-01', '2026-10-31');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // Before batching: 2*40 + per-return + per-reversal + per-opening + per-currency re-reads > 90 queries.
        // After batching: bounded query count independent of invoice count N.
        $this->assertLessThanOrEqual(16, count($queries), 'CustomerStatementQuery must batch aging and eager-load relations.');
        $this->assertSame('150.00', (string) $opening->calculateOutstanding('2026-10-31')->toScale(2));
        $this->assertSame('4085.00', $statement['currencies']['ILS']['closing_balance']);
        $this->assertSame('4085.00', $statement['currencies']['ILS']['aging']['total']);

        // TradeAgingCalculator::calculateInvoiceAging must also batch ReceivablePositionAsOf without N+1.
        $allInvoices = SalesInvoice::where('company_id', $this->company->id)->where('customer_id', $customer->id)->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $aging = TradeAgingCalculator::calculateInvoiceAging($allInvoices, '2026-10-31', 'Asia/Hebron');
            $agingQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(2, $agingQueries);
        $this->assertSame('3935.00', (string) $aging['total']->toScale(2));

        // Report wrapper preserves exact totals and pagination.
        $report = app(CustomerStatementReportQuery::class)->execute($this->company, [
            'customer_id' => $customer->id,
            'period' => ['start_date' => '2026-10-01', 'end_date' => '2026-10-31'],
            'per_page' => 25,
        ], $this->owner);
        $this->assertSame('4085.00', $report->totals['ILS']['closing_balance']);
        $this->assertCount(25, $report->rows);
    }

    public function test_historical_cutoffs_mixed_currencies_voids_reversals_and_future_records_match_baseline_semantics(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00', 'Asia/Hebron'));
        $this->company->update(['timezone' => 'Asia/Hebron']);

        $jodCash = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'cash',
            'currency_code' => 'JOD',
            'name_ar' => 'صندوق دينار',
        ]);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل متعدد العملات',
            'name_en' => 'Multi Currency Customer',
            'preferred_locale' => 'en',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // Opening items: 1 active ILS, 1 USD reversed on Oct 18
        $openIls = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-01',
            amount: '200.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'hist-open-ils',
            originalReference: 'OPEN-ILS',
            dueDate: '2026-08-15',
        );
        $openUsd = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-05',
            amount: '40.00',
            currencyCode: 'USD',
            exchangeRate: '3.50',
            actor: $this->owner,
            idempotencyKey: 'hist-open-usd',
            originalReference: 'OPEN-USD',
            dueDate: '2026-08-20',
        );

        // Posted invoices: ILS (100, and 50 voided later), USD (25), JOD (10.125)
        $invIlsKeep = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-01',
                'due_date' => '2026-10-15',
                'lines' => [['item_description' => 'ILS Keep', 'quantity' => '1', 'unit_price' => '100.00']],
            ]),
            $this->owner
        );
        $invIlsVoid = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-02',
                'due_date' => '2026-10-20',
                'lines' => [['item_description' => 'ILS Void Later', 'quantity' => '1', 'unit_price' => '50.00']],
            ]),
            $this->owner
        );
        $invUsd = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'USD',
                'exchange_rate' => '3.50',
                'issue_date' => '2026-10-02',
                'due_date' => '2026-11-10',
                'lines' => [['item_description' => 'USD Inv', 'quantity' => '1', 'unit_price' => '25.00']],
            ]),
            $this->owner
        );
        $invJod = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'JOD',
                'exchange_rate' => '5.00',
                'issue_date' => '2026-09-20',
                'due_date' => '2026-09-25',
                'lines' => [['item_description' => 'JOD Inv', 'quantity' => '1', 'unit_price' => '10.125']],
            ]),
            $this->owner
        );

        // Return on ILS invoice (voided later on Oct 25)
        $this->travelTo(CarbonImmutable::parse('2026-10-06 12:00:00', 'Asia/Hebron'));
        $retVoid = app(PostSalesReturnAction::class)->execute(
            app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
                'sales_invoice_id' => $invIlsKeep->id,
                'issue_date' => '2026-10-06',
                'lines' => [['sales_invoice_line_id' => $invIlsKeep->lines()->firstOrFail()->id, 'quantity' => '0.25']],
            ]),
            $this->owner
        );

        // Payments: ILS partial (30 on opening), ILS->USD cross-currency advance, JOD payment (reversed Oct 22)
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'Asia/Hebron'));
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '30.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'hist-pay-ils',
            'allocations' => [['opening_trade_item_id' => $openIls->id, 'allocated_amount' => '30.00']],
        ]);

        $adv = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-11',
            'payment_method' => 'cash',
            'amount' => '35.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'hist-pay-adv',
            'allocations' => [],
        ]);
        app(ApplyCustomerPaymentCreditAction::class)->execute($adv, $this->owner, [
            'application_date' => '2026-10-12',
            'idempotency_key' => 'hist-apply-usd',
            'allocations' => [['sales_invoice_id' => $invUsd->id, 'allocated_amount' => '10.00', 'payment_currency_amount' => '35.00']],
        ]);

        $jodPay = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $jodCash->id,
            'payment_date' => '2026-10-12',
            'payment_method' => 'cash',
            'amount' => '2.125',
            'exchange_rate' => '5.00',
            'idempotency_key' => 'hist-pay-jod',
            'allocations' => [['sales_invoice_id' => $invJod->id, 'allocated_amount' => '2.125']],
        ]);

        // Oct 18: reverse USD opening item
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Asia/Hebron'));
        app(ReverseOpeningTradeItemAction::class)->execute($openUsd, $this->owner, 'Hist rev', '2026-10-18');

        // Oct 22: reverse JOD payment
        $this->travelTo(CarbonImmutable::parse('2026-10-22 12:00:00', 'Asia/Hebron'));
        app(ReverseCustomerPaymentAction::class)->execute($jodPay, $this->owner, 'Hist pay rev', '2026-10-22');

        // Oct 25: void ILS invoice & return
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Asia/Hebron'));
        app(VoidSalesInvoiceAction::class)->execute($invIlsVoid, $this->owner, 'Hist void inv');
        app(VoidSalesReturnAction::class)->execute($retVoid, $this->owner, 'Hist void ret');

        // Nov 05: future records relative to Oct 31
        $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00', 'Asia/Hebron'));
        app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-11-05',
            amount: '75.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'hist-open-fut',
            originalReference: 'OPEN-FUT',
            dueDate: '2026-11-20',
        );
        app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-11-05',
                'due_date' => '2026-11-20',
                'lines' => [['item_description' => 'Future ILS', 'quantity' => '1', 'unit_price' => '80.00']],
            ]),
            $this->owner
        );

        // Travel back to Oct 31 so "now()" is 2026-10-31 while Nov 05 future records exist in DB.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));
        $this->activateUser($this->owner);

        $stmtQuery = app(CustomerStatementQuery::class);

        // Cutoff Oct 17: before USD opening reversal (Oct 18), JOD payment reversal (Oct 22), voids (Oct 25), future (Nov 5).
        $oct17 = $stmtQuery->execute($customer, '2026-10-01', '2026-10-17');
        // ILS: 200 (open) + 100 (inv) + 50 (invVoid) - 25 (retVoid) - 30 (pay) - 35 (adv) + 35 (cross-ccy leg) = 295.00
        $this->assertSame('295.00', $oct17['currencies']['ILS']['closing_balance']);
        // ILS aging: 170 (open) + 75 (invKeep - 25 ret) + 50 (invVoid) = 295.00
        $this->assertSame('295.00', $oct17['currencies']['ILS']['aging']['total']);
        // USD: 40 (open) + 25 (inv) - 10 (cross-ccy leg) = 55.00
        $this->assertSame('55.00', $oct17['currencies']['USD']['closing_balance']);
        $this->assertSame('55.00', $oct17['currencies']['USD']['aging']['total']);
        // JOD: 10.125 - 2.125 = 8.000
        $this->assertSame('8.000', $oct17['currencies']['JOD']['closing_balance']);
        $this->assertSame('8.000', $oct17['currencies']['JOD']['aging']['total']);

        // Cutoff Oct 31: after Oct 18 opening rev, Oct 22 JOD rev, Oct 25 voids; before Nov 5 future records.
        $oct31 = $stmtQuery->execute($customer, '2026-10-01', '2026-10-31');
        // ILS: 200 (open) + 100 (invKeep) - 30 (pay) - 35 (adv) + 35 (cross leg) = 270.00
        $this->assertSame('270.00', $oct31['currencies']['ILS']['closing_balance']);
        $this->assertSame('270.00', $oct31['currencies']['ILS']['aging']['total']);
        // USD: 40 (open) - 40 (open rev) + 25 (inv) - 10 (cross leg) = 15.00
        $this->assertSame('15.00', $oct31['currencies']['USD']['closing_balance']);
        $this->assertSame('15.00', $oct31['currencies']['USD']['aging']['total']);
        // JOD: 10.125 - 2.125 + 2.125 (rev) = 10.125
        $this->assertSame('10.125', $oct31['currencies']['JOD']['closing_balance']);
        $this->assertSame('10.125', $oct31['currencies']['JOD']['aging']['total']);

        // Null cutoff while now() = Oct 31: ledger closing_balance includes Nov 5 records (270 + 75 + 80 = 425.00),
        // while aging strictly cuts off at today (2026-10-31) -> 270.00 (preserving baseline calculateAging cutoff).
        $nullCutoff = $stmtQuery->execute($customer, null, null);
        $this->assertSame('425.00', $nullCutoff['currencies']['ILS']['closing_balance']);
        $this->assertSame('270.00', $nullCutoff['currencies']['ILS']['aging']['total']);
    }

    public function test_subclass_calculate_aging_override_is_preserved(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الفئة الفرعية',
            'name_en' => 'Subclass Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-01',
                'due_date' => '2026-10-15',
                'lines' => [['item_description' => 'Item', 'quantity' => '1', 'unit_price' => '120.00']],
            ]),
            $this->owner
        );

        $this->activateUser($this->owner);

        $subclass = new class extends CustomerStatementQuery
        {
            public int $agingCalls = 0;

            protected function calculateAging(Customer $customer, string $currency, ?string $asOfDate = null): array
            {
                $this->agingCalls++;

                return parent::calculateAging($customer, $currency, $asOfDate);
            }
        };

        $result = $subclass->execute($customer, '2026-10-01', '2026-10-31');
        $this->assertSame(1, $subclass->agingCalls);
        $this->assertSame('120.00', $result['currencies']['ILS']['aging']['days_1_30']);
        $this->assertSame('120.00', $result['currencies']['ILS']['aging']['total']);
    }

    public function test_tenant_isolation_and_authorization_boundaries_fail_closed(): void
    {
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الشركة الأولى',
            'name_en' => 'Company One Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        app(CompanyContext::class)->clear();
        $otherCompany = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة ثانية',
            'name_en' => 'Second Company',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($otherCompany, $this->owner);
        $otherCustomer = Customer::create([
            'company_id' => $otherCompany->id,
            'name_ar' => 'عميل الشركة الثانية',
            'name_en' => 'Other Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // CustomerStatementQuery::execute must refuse cross-company context.
        try {
            app(CustomerStatementQuery::class)->execute($customer);
            $this->fail('Expected NoActiveCompanyException for mismatched company context.');
        } catch (NoActiveCompanyException) {
            $this->addToAssertionCount(1);
        }

        // Report query must fail closed on cross-company customer lookup.
        $this->activateUser($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        try {
            app(CustomerStatementReportQuery::class)->execute($this->company, ['customer_id' => $otherCustomer->id], $this->owner);
            $this->fail('Expected InvalidReportFilterException for cross-company customer_id.');
        } catch (InvalidReportFilterException) {
            $this->addToAssertionCount(1);
        }

        // Unauthorized user without statement permission is refused.
        $unprivileged = User::factory()->create(['locale' => 'en']);
        try {
            app(CustomerStatementReportQuery::class)->execute($this->company, ['customer_id' => $customer->id], $unprivileged);
            $this->fail('Expected AuthorizationException for unprivileged user.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // executeForShare rejects wrong-company share.
        app(CompanyContext::class)->setCompany($otherCompany, $this->owner);
        $shareService = app(PublicShareService::class);
        $otherShareResult = $shareService->createShare(
            $otherCompany,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $otherCustomer->id,
            password: 'share-password-123'
        );
        $this->expectException(InvalidArgumentException::class);
        app(CustomerStatementQuery::class)->executeForShare($otherShareResult['share'], $customer);
    }

    public function test_over_500_invoice_multi_chunk_batching_preserves_exact_statement_and_aging_outputs(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل أكثر من 500 فاتورة',
            'name_en' => 'Over 500 Invoices Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // First canonical posted invoice (chunk 1)
        $firstInvoice = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-01',
                'due_date' => '2026-10-15', // days_1_30
                'lines' => [['item_description' => 'Chunk 1 Canonical', 'quantity' => '1', 'unit_price' => '100.00']],
            ]),
            $this->owner
        );

        // 501 bulk posted invoices spanning aging buckets across chunk 1 and chunk 2
        $bulkRows = [];
        for ($i = 0; $i < 501; $i++) {
            [$issueDate, $dueDate] = match ($i % 3) {
                0 => ['2026-10-01', '2026-11-15'], // current (167 * 10 = 1670.00)
                1 => ['2026-09-01', '2026-09-15'], // days_31_60 (167 * 10 = 1670.00)
                default => ['2026-07-01', '2026-07-15'], // days_90_plus (167 * 10 = 1670.00)
            };
            $bulkRows[] = [
                'public_id' => (string) Str::ulid(),
                'company_id' => $this->company->id,
                'invoice_number' => sprintf('BULK-%04d', $i + 1),
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1.0000000000',
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'status' => 'posted',
                'subtotal_base' => '10.000000',
                'grand_total_base' => '10.000000',
                'subtotal_currency' => '10.000000',
                'grand_total_currency' => '10.000000',
                'document_locale' => 'ar',
                'created_by' => $this->owner->id,
                'created_at' => '2026-10-01 12:00:00',
                'updated_at' => '2026-10-01 12:00:00',
            ];
        }
        DB::table('sales_invoices')->insert($bulkRows);

        // Last canonical posted invoice (id > 502, strictly in chunk 2)
        $lastInvoice = app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-08-01',
                'due_date' => '2026-08-15', // days_61_90
                'lines' => [['item_description' => 'Chunk 2 Canonical', 'quantity' => '1', 'unit_price' => '100.00']],
            ]),
            $this->owner
        );

        // Return on chunk 2 invoice (25.00) and payment allocated to chunk 1 invoice (40.00)
        $lastLine = $lastInvoice->lines()->firstOrFail();
        app(PostSalesReturnAction::class)->execute(
            app(CreateSalesReturnDraftAction::class)->execute($this->company, $this->owner, [
                'sales_invoice_id' => $lastInvoice->id,
                'issue_date' => '2026-10-05',
                'lines' => [['sales_invoice_line_id' => $lastLine->id, 'quantity' => '0.25']],
            ]),
            $this->owner
        );

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '40.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'multi-chunk-pay-1',
            'allocations' => [
                ['sales_invoice_id' => $firstInvoice->id, 'allocated_amount' => '40.00'],
            ],
        ]);

        $this->activateUser($this->owner);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $statement = app(CustomerStatementQuery::class)->execute($customer, '2026-07-01', '2026-10-31');
            $stmtQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // 503 invoices => 2 chunks in ReceivablePositionAsOf (4 position queries instead of 2) => still <= 18 total queries.
        $this->assertLessThanOrEqual(18, count($stmtQueries));
        $ils = $statement['currencies']['ILS'];
        $this->assertCount(505, $ils['entries']); // 503 invoices + 1 return + 1 payment
        $this->assertSame('5210.00', $ils['total_debits']);
        $this->assertSame('65.00', $ils['total_credits']);
        $this->assertSame('5145.00', $ils['closing_balance']);
        $this->assertSame('0.00', $ils['aging']['unspecified']);
        $this->assertSame('1670.00', $ils['aging']['current']);
        $this->assertSame('60.00', $ils['aging']['days_1_30']);
        $this->assertSame('1670.00', $ils['aging']['days_31_60']);
        $this->assertSame('75.00', $ils['aging']['days_61_90']);
        $this->assertSame('1670.00', $ils['aging']['days_90_plus']);
        $this->assertSame('5145.00', $ils['aging']['total']);

        // TradeAgingCalculator on the same 503-invoice collection executes 2 chunks = 4 queries and matches exactly.
        $allInvoices = SalesInvoice::where('company_id', $this->company->id)
            ->where('customer_id', $customer->id)
            ->orderBy('id')
            ->get();
        $this->assertCount(503, $allInvoices);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $calcAging = TradeAgingCalculator::calculateInvoiceAging($allInvoices, '2026-10-31', 'Asia/Hebron');
            $calcQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(4, $calcQueries);
        $this->assertSame('1670.00', (string) $calcAging['current']->toScale(2));
        $this->assertSame('60.00', (string) $calcAging['days_1_30']->toScale(2));
        $this->assertSame('1670.00', (string) $calcAging['days_31_60']->toScale(2));
        $this->assertSame('75.00', (string) $calcAging['days_61_90']->toScale(2));
        $this->assertSame('1670.00', (string) $calcAging['days_90_plus']->toScale(2));
        $this->assertSame('5145.00', (string) $calcAging['total']->toScale(2));
    }

    public function test_trade_aging_calculator_and_batch_positions_reject_mixed_company_before_chunking(): void
    {
        app(CompanyContext::class)->clear();
        $otherCompany = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة أخرى',
            'name_en' => 'Mixed Tenant Co',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        $companyAInvoices = new EloquentCollection;
        for ($i = 1; $i <= 500; $i++) {
            $inv = new SalesInvoice([
                'company_id' => $this->company->id,
                'currency_code' => 'ILS',
                'grand_total_currency' => '10.000000',
            ]);
            $inv->id = $i;
            $companyAInvoices->push($inv);
        }

        $companyBInvoice = new SalesInvoice([
            'company_id' => $otherCompany->id,
            'currency_code' => 'ILS',
            'grand_total_currency' => '10.000000',
        ]);
        $companyBInvoice->id = 501;

        // Empty collection returns zero buckets with zero queries.
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $emptyAging = TradeAgingCalculator::calculateInvoiceAging(new EloquentCollection, '2026-10-31', 'Asia/Hebron');
            $emptyQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(0, $emptyQueries);
        $this->assertSame('0.00', (string) $emptyAging['total']->toScale(2));

        // <= 500 mixed-company (1 A + 1 B) is rejected before chunking (0 queries).
        $smallMixed = new EloquentCollection([$companyAInvoices->first(), $companyBInvoice]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            TradeAgingCalculator::calculateInvoiceAging($smallMixed, '2026-10-31', 'Asia/Hebron');
            $this->fail('Expected InvalidArgumentException for <=500 mixed-company collection.');
        } catch (InvalidArgumentException) {
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // > 500 mixed-company (500 A in chunk 1 + 1 B in chunk 2) is rejected before chunking (0 queries).
        $overChunkMixed = $companyAInvoices->concat([$companyBInvoice]);
        $this->assertCount(501, $overChunkMixed);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            TradeAgingCalculator::calculateInvoiceAging($overChunkMixed, '2026-10-31', 'Asia/Hebron');
            $this->fail('Expected InvalidArgumentException for >500 A+B mixed-company collection.');
        } catch (InvalidArgumentException) {
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // Defense-in-depth: CustomerStatementQuery::batchInvoicePositions also rejects >500 A+B before chunking.
        $batchMethod = new ReflectionMethod(CustomerStatementQuery::class, 'batchInvoicePositions');
        $batchMethod->setAccessible(true);
        $stmtQuery = app(CustomerStatementQuery::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $batchMethod->invoke($stmtQuery, $overChunkMixed, '2026-10-31');
            $this->fail('Expected InvalidArgumentException from batchInvoicePositions for >500 A+B.');
        } catch (InvalidArgumentException) {
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_missing_invoice_position_fails_closed_instead_of_zero_fallback(): void
    {
        $invoice = new SalesInvoice([
            'company_id' => $this->company->id,
            'currency_code' => 'ILS',
            'grand_total_currency' => '100.000000',
            'due_date' => '2026-10-15',
        ]);
        $invoice->id = 4242;

        $computeMethod = new ReflectionMethod(CustomerStatementQuery::class, 'computeCurrencyAging');
        $computeMethod->setAccessible(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing receivable position for invoice [4242].');
        $computeMethod->invoke(
            app(CustomerStatementQuery::class),
            'ILS',
            CarbonImmutable::parse('2026-10-31', 'Asia/Hebron')->toMutable()->startOfDay(),
            'Asia/Hebron',
            new EloquentCollection([$invoice]),
            new EloquentCollection,
            []
        );
    }

    public function test_empty_statement_and_public_share_statement_batch_cleanly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));

        $emptyCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل بدون حركات',
            'name_en' => 'Empty Statement Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        $this->activateUser($this->owner);

        $emptyStmt = app(CustomerStatementQuery::class)->execute($emptyCustomer, '2026-10-01', '2026-10-31');
        $this->assertSame([], $emptyStmt['currencies']);

        $emptyReport = app(CustomerStatementReportQuery::class)->execute($this->company, [
            'customer_id' => $emptyCustomer->id,
            'period' => ['start_date' => '2026-10-01', 'end_date' => '2026-10-31'],
        ], $this->owner);
        $this->assertSame([], $emptyReport->rows);
        $this->assertSame([], $emptyReport->totals);

        // Public share happy path without active CompanyContext
        $sharedCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل مشاركة عامة',
            'name_en' => 'Shared Statement Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        for ($i = 0; $i < 10; $i++) {
            $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $sharedCustomer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-01',
                'due_date' => $i % 2 === 0 ? '2026-10-15' : '2026-11-15',
                'lines' => [['item_description' => 'Share Item '.$i, 'quantity' => '1', 'unit_price' => '50.00']],
            ]);
            app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
        }

        $shareResult = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $sharedCustomer->id,
            password: 'share-password-123'
        );

        app(CompanyContext::class)->clear();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $sharedStmt = CompanyScope::executeWithoutScope(
                static fn (): array => app(CustomerStatementQuery::class)->executeForShare($shareResult['share'], $sharedCustomer->fresh())
            );
            $shareQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertLessThanOrEqual(16, count($shareQueries));
        $this->assertSame('500.00', $sharedStmt['currencies']['ILS']['closing_balance']);
        $this->assertSame('250.00', $sharedStmt['currencies']['ILS']['aging']['current']);
        $this->assertSame('250.00', $sharedStmt['currencies']['ILS']['aging']['days_1_30']);
        $this->assertSame('500.00', $sharedStmt['currencies']['ILS']['aging']['total']);
    }

    public function test_context_timezone_boundary_reads_persisted_company_timezone_matching_baseline(): void
    {
        // 2026-10-31 22:30:00 UTC is 2026-10-31 in UTC, but 2026-11-01 07:30:00 in Asia/Tokyo (UTC+9).
        $this->travelTo(CarbonImmutable::parse('2026-10-31 22:30:00', 'UTC'));

        DB::table('companies')->where('id', $this->company->id)->update(['timezone' => 'UTC']);
        $staleCompany = $this->company->fresh();
        $this->activateUser($this->owner);
        app(CompanyContext::class)->setCompany($staleCompany, $this->owner);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل حدود المنطقة الزمنية',
            'name_en' => 'Timezone Boundary Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // Due 2026-10-31: current under UTC (2026-10-31), 1 day overdue under Asia/Tokyo (2026-11-01).
        app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($staleCompany, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-10-31',
                'due_date' => '2026-10-31',
                'lines' => [['item_description' => 'Oct 31 Due', 'quantity' => '1', 'unit_price' => '100.00']],
            ]),
            $this->owner
        );

        // Issued 2026-11-01: excluded from aging under UTC (2026-10-31), included as current under Asia/Tokyo (2026-11-01).
        app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($staleCompany, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'ILS',
                'exchange_rate' => '1',
                'issue_date' => '2026-11-01',
                'due_date' => '2026-11-10',
                'lines' => [['item_description' => 'Nov 01 Issue', 'quantity' => '1', 'unit_price' => '50.00']],
            ]),
            $this->owner
        );

        // Persist timezone change in DB while CompanyContext still holds the stale UTC Company instance.
        DB::table('companies')->where('id', $this->company->id)->update(['timezone' => 'Asia/Tokyo']);

        $statement = app(CustomerStatementQuery::class)->execute($customer->fresh(), null, null);
        $this->assertSame('150.00', $statement['currencies']['ILS']['closing_balance']);
        $this->assertSame('50.00', $statement['currencies']['ILS']['aging']['current']);
        $this->assertSame('100.00', $statement['currencies']['ILS']['aging']['days_1_30']);
        $this->assertSame('150.00', $statement['currencies']['ILS']['aging']['total']);

        // Protected calculateAging() override path uses the exact same persisted timezone resolution.
        $subclass = new class extends CustomerStatementQuery
        {
            public int $calls = 0;

            protected function calculateAging(Customer $customer, string $currency, ?string $asOfDate = null): array
            {
                $this->calls++;

                return parent::calculateAging($customer, $currency, $asOfDate);
            }
        };
        $overrideStmt = $subclass->execute($customer->fresh(), null, null);
        $this->assertSame(1, $subclass->calls);
        $this->assertSame($statement['currencies']['ILS']['aging'], $overrideStmt['currencies']['ILS']['aging']);
    }
}
