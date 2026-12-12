<?php

declare(strict_types=1);

namespace Tests\Feature\Phase8;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Accounting\ReverseOpeningTradeItemAction;
use App\Actions\Company\CreateCompanyAction;
use App\Actions\Purchasing\ApplyVendorPaymentCreditAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Actions\Sales\ApplyCustomerPaymentCreditAction;
use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Actions\Sales\ReverseCustomerPaymentAction;
use App\Application\Reporting\Queries\CustomerStatementReportQuery;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\Customer;
use App\Models\OpeningTradeItem;
use App\Models\PostingBatch;
use App\Models\PublicShare;
use App\Models\SalesInvoice;
use App\Models\Vendor;
use App\Services\Money\ReceivablePositionAsOf;
use App\Services\Sales\PublicShareService;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;

final class OpeningTradeStatementBatchingTest extends Phase8TestCase
{
    public function test_opening_item_batch_parity_against_untouched_oracle_across_currencies_cutoffs_allocations_reversals_and_precision(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00', 'Asia/Hebron'));
        $this->company->update(['timezone' => 'Asia/Hebron']);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل تكافؤ الرصيد الافتتاحي',
            'name_en' => 'Opening Parity Customer',
            'preferred_locale' => 'en',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // 1. Multi-currency active opening items across aging buckets
        $openIlsDirect = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-01',
            amount: '250.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-direct',
            originalReference: 'OP-ILS-1',
            dueDate: '2026-08-15',
        );

        $openIlsZeroFxCredit = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-01',
            amount: '120.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-zerofx',
            originalReference: 'OP-ILS-2',
            dueDate: '2026-09-20',
        );

        $openUsdCross = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-05',
            amount: '100.00',
            currencyCode: 'USD',
            exchangeRate: '3.50',
            actor: $this->owner,
            idempotencyKey: 'op-parity-usd-cross',
            originalReference: 'OP-USD-1',
            dueDate: '2026-10-15',
        );

        $openJod = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-10',
            amount: '10.125',
            currencyCode: 'JOD',
            exchangeRate: '5.00',
            actor: $this->owner,
            idempotencyKey: 'op-parity-jod',
            originalReference: 'OP-JOD-1',
            dueDate: null,
        );

        // 2. Reversed opening item (reversed canonically on 2026-10-18)
        $openReversed = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-20',
            amount: '80.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-rev',
            originalReference: 'OP-ILS-REV',
            dueDate: '2026-09-01',
        );

        // 3. Incoherently reversed opening item (draft reversal batch -> must stay active)
        $openIncoherent = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-15',
            amount: '45.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-incoh',
            originalReference: 'OP-ILS-INCOH',
            dueDate: '2026-10-05',
        );

        // 4. Over-allocated opening item (clamped to 0)
        $openOverpaid = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-18',
            amount: '50.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-overpay',
            originalReference: 'OP-ILS-OVER',
            dueDate: '2026-10-20',
        );

        // 5. Direct payment allocation (same-currency + cross-currency) on 2026-10-10
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'Asia/Hebron'));
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '170.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-pay-direct',
            'allocations' => [
                ['opening_trade_item_id' => $openIlsDirect->id, 'allocated_amount' => '50.00'],
                ['opening_trade_item_id' => $openUsdCross->id, 'allocated_amount' => '20.00', 'payment_currency_amount' => '70.00'],
                ['opening_trade_item_id' => $openOverpaid->id, 'allocated_amount' => '50.00'],
            ],
        ]);

        // Simulate over-allocation row clamp (distinct from SalesInvoice)
        DB::table('customer_payment_allocations')
            ->where('opening_trade_item_id', $openOverpaid->id)
            ->update(['allocated_amount' => '65.000000']);

        // 6. Zero-FX credit application (e.posting_batch_id IS NULL), later reversed on 2026-10-22
        $advZeroFx = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-11',
            'payment_method' => 'cash',
            'amount' => '60.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-pay-adv-zerofx',
            'allocations' => [],
        ]);
        $zeroFxEvent = app(ApplyCustomerPaymentCreditAction::class)->execute($advZeroFx, $this->owner, [
            'application_date' => '2026-10-12',
            'idempotency_key' => 'op-parity-apply-zerofx',
            'allocations' => [
                ['opening_trade_item_id' => $openIlsZeroFxCredit->id, 'allocated_amount' => '60.00'],
            ],
        ]);
        $this->assertNull($zeroFxEvent->posting_batch_id);

        // 7. FX credit application (e.posting_batch_id IS NOT NULL) on USD from ILS advance, plus JOD direct payment
        $advFx = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-11',
            'payment_method' => 'cash',
            'amount' => '38.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-pay-adv-fx',
            'allocations' => [],
        ]);
        $fxEvent = app(ApplyCustomerPaymentCreditAction::class)->execute($advFx, $this->owner, [
            'application_date' => '2026-10-13',
            'idempotency_key' => 'op-parity-apply-fx',
            'allocations' => [
                ['opening_trade_item_id' => $openUsdCross->id, 'allocated_amount' => '10.00', 'payment_currency_amount' => '38.00'],
            ],
        ]);
        $this->assertNotNull($fxEvent->posting_batch_id);

        // 8. Incomplete credit application (applied_at IS NULL) must be ignored
        $advIncomplete = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-11',
            'payment_method' => 'cash',
            'amount' => '25.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-pay-adv-incomplete',
            'allocations' => [],
        ]);
        $incompleteEvent = app(ApplyCustomerPaymentCreditAction::class)->execute($advIncomplete, $this->owner, [
            'application_date' => '2026-10-13',
            'idempotency_key' => 'op-parity-apply-incomplete',
            'allocations' => [
                ['opening_trade_item_id' => $openIlsDirect->id, 'allocated_amount' => '25.00'],
            ],
        ]);
        DB::table('customer_payment_application_events')->where('id', $incompleteEvent->id)->update(['applied_at' => null]);

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->jodCashAccount->id,
            'payment_date' => '2026-10-14',
            'payment_method' => 'cash',
            'amount' => '3.100',
            'exchange_rate' => '5.00',
            'idempotency_key' => 'op-parity-pay-jod',
            'allocations' => [
                ['opening_trade_item_id' => $openJod->id, 'allocated_amount' => '3.100'],
            ],
        ]);

        // 9. Canonical reversal of $openReversed on 2026-10-18, and payment reversal of $advZeroFx on 2026-10-22
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Asia/Hebron'));
        app(ReverseOpeningTradeItemAction::class)->execute($openReversed->fresh(), $this->owner, 'Correct opening item', '2026-10-18');

        $this->travelTo(CarbonImmutable::parse('2026-10-22 12:00:00', 'Asia/Hebron'));
        app(ReverseCustomerPaymentAction::class)->execute($advZeroFx->fresh(), $this->owner, 'Reverse zero-fx advance', '2026-10-22');

        // Future item (opening_date > 2026-10-15) posted once business clock reaches 2026-10-25
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Asia/Hebron'));
        $openFuture = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-10-25',
            amount: '75.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-ils-future',
            originalReference: 'OP-ILS-FUT',
            dueDate: '2026-11-20',
        );

        // Mark $openIncoherent with a draft (non-canonical) reversal batch
        $draftBatch = new PostingBatch([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'source_type' => 'opening_trade_item',
            'source_id' => $openIncoherent->id,
            'posting_date' => '2026-10-16',
            'posted_at' => '2026-10-16 00:00:00',
            'transaction_currency_code' => 'ILS',
            'base_currency_code' => 'ILS',
            'exchange_rate' => '1.0000000000',
            'status' => 'draft',
            'idempotency_key' => 'op-parity-draft-rev-'.Str::ulid(),
            'description' => 'Unposted reversal attempt',
            'posted_by' => $this->owner->id,
        ]);
        $draftBatch->saveQuietly();
        DB::table('opening_trade_items')->where('id', $openIncoherent->id)->update([
            'status' => OpeningTradeItem::STATUS_REVERSED,
            'reversal_posting_batch_id' => $draftBatch->id,
        ]);

        // 10. Synthetic high-precision, zero-value, and negative-value items for decimal oracle parity
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));
        $precisionCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل الدقة',
            'name_en' => 'Exact Precision Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);
        $syntheticBatchId = (int) $openIlsDirect->posting_batch_id;
        $openLargePrec = $this->insertSyntheticOpeningItem(
            customerId: (int) $precisionCustomer->id,
            openingDate: '2026-09-01',
            dueDate: '2026-10-01',
            currencyCode: 'ILS',
            amountCurrency: '999999999999.123456',
            postingBatchId: $syntheticBatchId,
            ref: 'OP-LARGE-PREC',
        );
        $largePay = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $precisionCustomer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-05',
            'payment_method' => 'cash',
            'amount' => '1.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-large-pay',
            'allocations' => [],
        ]);
        DB::table('customer_payment_allocations')->insert([
            [
                'company_id' => $this->company->id,
                'customer_payment_id' => $largePay->id,
                'sales_invoice_id' => null,
                'opening_trade_item_id' => $openLargePrec->id,
                'allocated_amount' => '333333333333.041152',
                'payment_currency_amount' => '333333333333.041152',
                'invoice_exchange_rate' => '1.0000000000',
                'payment_exchange_rate' => '1.0000000000',
                'base_amount_applied_to_receivable' => '333333333333.041152',
                'settlement_base_value' => '333333333333.041152',
                'realized_fx_gain_loss_base' => '0.000000',
                'application_event_id' => null,
                'prior_posting_batch_id' => $syntheticBatchId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'company_id' => $this->company->id,
                'customer_payment_id' => $largePay->id,
                'sales_invoice_id' => null,
                'opening_trade_item_id' => $openLargePrec->id,
                'allocated_amount' => '333333333333.041152',
                'payment_currency_amount' => '333333333333.041152',
                'invoice_exchange_rate' => '1.0000000000',
                'payment_exchange_rate' => '1.0000000000',
                'base_amount_applied_to_receivable' => '333333333333.041152',
                'settlement_base_value' => '333333333333.041152',
                'realized_fx_gain_loss_base' => '0.000000',
                'application_event_id' => null,
                'prior_posting_batch_id' => $syntheticBatchId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $openZero = $this->insertSyntheticOpeningItem(
            customerId: (int) $precisionCustomer->id,
            openingDate: '2026-09-01',
            dueDate: '2026-09-15',
            currencyCode: 'ILS',
            amountCurrency: '0.000000',
            postingBatchId: $syntheticBatchId,
            ref: 'OP-ZERO',
        );
        $openNegative = $this->insertSyntheticOpeningItem(
            customerId: (int) $precisionCustomer->id,
            openingDate: '2026-09-01',
            dueDate: '2026-09-15',
            currencyCode: 'ILS',
            amountCurrency: '-25.500000',
            postingBatchId: $syntheticBatchId,
            ref: 'OP-NEGATIVE',
        );

        // 11. Application event with reversal_posting_batch_id != null and reversed_at IS NULL must be excluded on null cutoff
        $eventBatchNullAt = app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-12',
            'payment_method' => 'cash',
            'amount' => '15.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-parity-pay-nullrevat',
            'allocations' => [],
        ]);
        $itemNullRevAt = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-01',
            amount: '90.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-parity-item-nullrevat',
            originalReference: 'OP-NULL-REV-AT',
            dueDate: '2026-09-15',
        );
        $evNullRevAt = app(ApplyCustomerPaymentCreditAction::class)->execute($eventBatchNullAt, $this->owner, [
            'application_date' => '2026-10-13',
            'idempotency_key' => 'op-parity-apply-nullrevat',
            'allocations' => [['opening_trade_item_id' => $itemNullRevAt->id, 'allocated_amount' => '15.00']],
        ]);
        DB::table('customer_payment_application_events')
            ->where('id', $evNullRevAt->id)
            ->update(['reversal_posting_batch_id' => $eventBatchNullAt->posting_batch_id, 'reversed_at' => null]);

        // Activate owner and compare batch vs single vs untouched oracle across cutoffs
        $this->activateUser($this->owner);

        $allItems = OpeningTradeItem::query()
            ->where('company_id', $this->company->id)
            ->where('customer_id', $customer->id)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->orderBy('id')
            ->get();

        foreach ([null, '2026-10-08', '2026-10-12', '2026-10-15', '2026-10-18', '2026-10-22', '2026-10-31'] as $cutoff) {
            $batched = OpeningTradeItem::calculateOutstandingBatch($allItems, $cutoff);
            $this->assertCount($allItems->count(), $batched);

            foreach ($allItems as $item) {
                $expected = $this->oracleOpeningOutstanding($item, $cutoff);
                $this->assertTrue(
                    $expected->isEqualTo($batched[(int) $item->id]),
                    sprintf('Batch mismatch for item %d (%s) at cutoff %s: expected %s, got %s', $item->id, (string) $item->original_reference, $cutoff ?? 'null', (string) $expected, (string) $batched[(int) $item->id])
                );
                $this->assertTrue(
                    $expected->isEqualTo($item->calculateOutstanding($cutoff)),
                    sprintf('Single calculateOutstanding mismatch for item %d at cutoff %s', $item->id, $cutoff ?? 'null')
                );
            }
        }

        foreach ([null, '2026-10-04', '2026-10-31'] as $cutoff) {
            $precisionItems = [$openLargePrec, $openZero, $openNegative];
            $positions = OpeningTradeItem::calculateOutstandingBatch($precisionItems, $cutoff);
            foreach ($precisionItems as $item) {
                $this->assertTrue($this->oracleOpeningOutstanding($item, $cutoff)->isEqualTo($positions[(int) $item->id]));
            }
        }

        // Exact large-precision verification: 999999999999.123456 - 2 * 333333333333.041152 = 333333333333.041152
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $largeBatched = OpeningTradeItem::calculateOutstandingBatch([$openLargePrec, $openZero, $openNegative, $openLargePrec], '2026-10-31');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        // Two allocations against one item must cross the database boundary as one exact sum.
        $this->assertCount(1, $queries);
        $totals = DB::select($queries[0]['query'], $queries[0]['bindings']);
        $this->assertCount(1, $totals);
        $this->assertSame('666666666666.082304', $totals[0]->allocated_amount);
        $this->assertCount(3, $largeBatched);
        $this->assertSame('333333333333.041152', (string) $largeBatched[(int) $openLargePrec->id]->toScale(6));
        $this->assertTrue($largeBatched[(int) $openZero->id]->isZero());
        $this->assertTrue($largeBatched[(int) $openNegative->id]->isZero());

        // CustomerStatementQuery parity across cutoffs against an oracle subclass computing per-item untouched SQL
        $oracleQuery = $this->makeOracleStatementQuery();
        $batchedQuery = app(CustomerStatementQuery::class);

        foreach ([null, '2026-10-12', '2026-10-18', '2026-10-22', '2026-10-31'] as $toDate) {
            $expectedStmt = $oracleQuery->execute($customer->fresh(), '2026-08-01', $toDate);
            $actualStmt = $batchedQuery->execute($customer->fresh(), '2026-08-01', $toDate);

            $this->assertSame(array_keys($expectedStmt['currencies']), array_keys($actualStmt['currencies']));
            foreach ($expectedStmt['currencies'] as $curr => $expectedCurrency) {
                $actualCurrency = $actualStmt['currencies'][$curr];
                $this->assertSame($expectedCurrency['opening_balance'], $actualCurrency['opening_balance']);
                $this->assertSame($expectedCurrency['closing_balance'], $actualCurrency['closing_balance']);
                $this->assertSame($expectedCurrency['total_debits'], $actualCurrency['total_debits']);
                $this->assertSame($expectedCurrency['total_credits'], $actualCurrency['total_credits']);
                $this->assertSame($expectedCurrency['entries'], $actualCurrency['entries']);
                $this->assertSame($expectedCurrency['aging'], $actualCurrency['aging']);
            }
        }

        // Vendor-side parity (direct allocation, zero-FX application, reversal, payment reversal)
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00', 'Asia/Hebron'));
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name_ar' => 'مورد تكافؤ الرصيد',
            'name_en' => 'Opening Parity Vendor',
            'created_by' => $this->owner->id,
        ]);
        $vendOpen1 = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_VENDOR,
            partyId: (int) $vendor->id,
            openingDate: '2026-09-01',
            amount: '300.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-vend-1',
        );
        $vendOpen2 = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_VENDOR,
            partyId: (int) $vendor->id,
            openingDate: '2026-09-05',
            amount: '150.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'op-vend-2',
        );
        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00:00', 'Asia/Hebron'));
        $vendPay = app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-05',
            'payment_method' => 'cash',
            'amount' => '120.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'op-vend-pay-1',
            'allocations' => [['opening_trade_item_id' => $vendOpen1->id, 'allocated_amount' => '100.00']],
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'Asia/Hebron'));
        app(ApplyVendorPaymentCreditAction::class)->execute($vendPay->fresh(), $this->owner, [
            'application_date' => '2026-10-10',
            'idempotency_key' => 'op-vend-apply-1',
            'allocations' => [['opening_trade_item_id' => $vendOpen2->id, 'allocated_amount' => '20.00']],
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Hebron'));
        app(ReverseVendorPaymentAction::class)->execute($vendPay->fresh(), $this->owner, 'Reverse vendor pay', '2026-10-15');
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Asia/Hebron'));
        app(ReverseOpeningTradeItemAction::class)->execute($vendOpen2->fresh(), $this->owner, 'Reverse vendor opening', '2026-10-18');
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));

        $vendItems = OpeningTradeItem::query()
            ->where('company_id', $this->company->id)
            ->where('vendor_id', $vendor->id)
            ->where('side', OpeningTradeItem::SIDE_VENDOR)
            ->orderBy('id')
            ->get();

        foreach ([null, '2026-10-04', '2026-10-08', '2026-10-12', '2026-10-16', '2026-10-20'] as $cutoff) {
            $vendBatched = OpeningTradeItem::calculateOutstandingBatch($vendItems, $cutoff);
            foreach ($vendItems as $item) {
                $expected = $this->oracleOpeningOutstanding($item, $cutoff);
                $this->assertTrue($expected->isEqualTo($vendBatched[(int) $item->id]));
                $this->assertTrue($expected->isEqualTo($item->calculateOutstanding($cutoff)));
            }
        }
    }

    public function test_over_500_opening_items_query_budget_and_multi_chunk_parity(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));
        $this->company->update(['timezone' => 'Asia/Hebron']);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل 800 رصيد افتتاحي',
            'name_en' => '800 Opening Items Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // Anchor canonical opening item #1 (chunk 1)
        $firstItem = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-01',
            amount: '100.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'open-800-anchor-first',
            originalReference: 'OP-800-FIRST',
            dueDate: '2026-10-15',
        );

        // 798 bulk opening items spanning chunk 1 and chunk 2 (total 800 with anchor first + anchor last)
        $snapshotParty = json_encode(['name_ar' => $customer->name_ar, 'name_en' => $customer->name_en], JSON_THROW_ON_ERROR);
        $snapshotCompany = json_encode(['name_ar' => $this->company->name_ar, 'name_en' => $this->company->name_en], JSON_THROW_ON_ERROR);
        $controlRoute = json_encode(['system_key' => 'accounts_receivable'], JSON_THROW_ON_ERROR);

        $bulkRows = [];
        for ($i = 0; $i < 798; $i++) {
            [$openDate, $dueDate] = match ($i % 3) {
                0 => ['2026-10-01', '2026-11-15'], // current (266 * 10 = 2660.00)
                1 => ['2026-09-01', '2026-09-15'], // days_31_60 (266 * 10 = 2660.00)
                default => ['2026-07-01', '2026-07-15'], // days_90_plus (266 * 10 = 2660.00)
            };
            $bulkRows[] = [
                'public_id' => (string) Str::ulid(),
                'company_id' => $this->company->id,
                'side' => OpeningTradeItem::SIDE_CUSTOMER,
                'customer_id' => $customer->id,
                'vendor_id' => null,
                'opening_date' => $openDate,
                'original_reference' => sprintf('OP-BULK-%04d', $i + 1),
                'due_date' => $dueDate,
                'currency_code' => 'ILS',
                'amount_currency' => '10.000000',
                'exchange_rate' => '1.0000000000',
                'carrying_value_base' => '10.000000',
                'party_snapshot' => $snapshotParty,
                'company_snapshot' => $snapshotCompany,
                'control_route' => $controlRoute,
                'created_by' => $this->owner->id,
                'source_identity' => 'manual',
                'idempotency_key' => 'open-800-bulk-'.$i,
                'idempotency_payload_hash' => hash('sha256', 'open-800-bulk-'.$i),
                'posting_batch_id' => $firstItem->posting_batch_id,
                'status' => OpeningTradeItem::STATUS_POSTED,
                'created_at' => '2026-10-01 12:00:00',
                'updated_at' => '2026-10-01 12:00:00',
            ];
        }
        foreach (array_chunk(array_slice($bulkRows, 0, 299), 250) as $insertChunk) {
            DB::table('opening_trade_items')->insert($insertChunk);
        }

        // 300-item single-chunk checkpoint (mirrors open_heavy_300: 307 queries before -> <= 12 queries after)
        $this->activateUser($this->owner);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $stmt300 = app(CustomerStatementQuery::class)->execute($customer->fresh(), '2026-07-01', '2026-10-31');
            $queries300 = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertLessThanOrEqual(12, count($queries300));
        $this->assertSame('3090.00', $stmt300['currencies']['ILS']['closing_balance']);
        $this->assertSame('3090.00', $stmt300['currencies']['ILS']['aging']['total']);

        foreach (array_chunk(array_slice($bulkRows, 299), 250) as $insertChunk) {
            DB::table('opening_trade_items')->insert($insertChunk);
        }

        // Anchor canonical opening item #800 (chunk 2) + reversed canonical item #801 (chunk 2)
        $lastItem = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-01',
            amount: '100.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'open-800-anchor-last',
            originalReference: 'OP-800-LAST',
            dueDate: '2026-08-15',
        );
        $revItem = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-08-05',
            amount: '55.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'open-800-anchor-rev',
            originalReference: 'OP-800-REV',
            dueDate: '2026-08-20',
        );
        app(ReverseOpeningTradeItemAction::class)->execute($revItem->fresh(), $this->owner, 'Reversed in chunk 2', '2026-10-12');

        // Allocate partial payments across chunk 1 ($firstItem: 40.00) and chunk 2 ($lastItem: 25.00)
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '65.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'open-800-pay',
            'allocations' => [
                ['opening_trade_item_id' => $firstItem->id, 'allocated_amount' => '40.00'],
                ['opening_trade_item_id' => $lastItem->id, 'allocated_amount' => '25.00'],
            ],
        ]);

        $this->activateUser($this->owner);

        // 1. Query budget on CustomerStatementQuery::execute (801 opening items -> 2 chunks of 500 + 301 => <= 14 total queries vs 808 before)
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $statement = app(CustomerStatementQuery::class)->execute($customer->fresh(), '2026-07-01', '2026-10-31');
            $stmtQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertLessThanOrEqual(14, count($stmtQueries), 'CustomerStatementQuery must batch >500 opening items without N+1.');
        $ils = $statement['currencies']['ILS'];
        $this->assertSame('8235.00', $ils['total_debits']); // 798*10 + 100 + 100 + 55
        $this->assertSame('120.00', $ils['total_credits']); // 55 reversal + 65 payment
        $this->assertSame('8115.00', $ils['closing_balance']);
        $this->assertSame('2660.00', $ils['aging']['current']);
        $this->assertSame('60.00', $ils['aging']['days_1_30']);
        $this->assertSame('2660.00', $ils['aging']['days_31_60']);
        $this->assertSame('75.00', $ils['aging']['days_61_90']);
        $this->assertSame('2660.00', $ils['aging']['days_90_plus']);
        $this->assertSame('8115.00', $ils['aging']['total']);

        // 2. Direct OpeningTradeItem::calculateOutstandingBatch on 801 items WITHOUT preloaded relations -> <= 3 queries (1 batch fetch + 2 chunks)
        $freshItems = OpeningTradeItem::query()
            ->where('company_id', $this->company->id)
            ->where('customer_id', $customer->id)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->orderBy('id')
            ->get();
        $this->assertCount(801, $freshItems);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $batchPositions = OpeningTradeItem::calculateOutstandingBatch($freshItems, '2026-10-31');
            $batchQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertLessThanOrEqual(3, count($batchQueries));
        $this->assertSame('60.00', (string) $batchPositions[(int) $firstItem->id]->toScale(2));
        $this->assertSame('75.00', (string) $batchPositions[(int) $lastItem->id]->toScale(2));
        $this->assertTrue($batchPositions[(int) $revItem->id]->isZero());

        // Historical cutoff before reversal (2026-10-11) restores $revItem = 55.00
        $historicalPositions = OpeningTradeItem::calculateOutstandingBatch($freshItems, '2026-10-11');
        $this->assertSame('55.00', (string) $historicalPositions[(int) $revItem->id]->toScale(2));
    }

    public function test_whole_batch_validation_enforced_across_all_items_before_chunking_and_tenant_isolation(): void
    {
        app(CompanyContext::class)->clear();
        $otherCompany = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة عزل الأرصدة',
            'name_en' => 'Mixed Opening Tenant Co',
            'base_currency_code' => 'ILS',
        ]);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        $customerA = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل شركة أ',
            'name_en' => 'Customer A',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        // Build 505 customer items for Company A; item #505 (in chunk 2) violates company or side.
        $companyAItems = new EloquentCollection;
        for ($i = 1; $i <= 504; $i++) {
            $item = new OpeningTradeItem([
                'company_id' => $this->company->id,
                'side' => OpeningTradeItem::SIDE_CUSTOMER,
                'customer_id' => $customerA->id,
                'opening_date' => '2026-10-01',
                'currency_code' => 'ILS',
                'amount_currency' => '10.000000',
                'status' => OpeningTradeItem::STATUS_POSTED,
            ]);
            $item->id = $i;
            $item->exists = true;
            $companyAItems->push($item);
        }

        $foreignChunk2Item = new OpeningTradeItem([
            'company_id' => $otherCompany->id,
            'side' => OpeningTradeItem::SIDE_CUSTOMER,
            'customer_id' => 999,
            'opening_date' => '2026-10-01',
            'currency_code' => 'ILS',
            'amount_currency' => '10.000000',
            'status' => OpeningTradeItem::STATUS_POSTED,
        ]);
        $foreignChunk2Item->id = 505;
        $foreignChunk2Item->exists = true;

        // Mixed company in chunk 2 must fail BEFORE running chunk 1 query (0 DB queries)
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            OpeningTradeItem::calculateOutstandingBatch($companyAItems->concat([$foreignChunk2Item]), '2026-10-31');
            $this->fail('Expected InvalidArgumentException for mixed company across chunk boundary.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('one company', $e->getMessage());
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // Mixed side in chunk 2 must fail BEFORE running chunk 1 query (0 DB queries)
        $vendorChunk2Item = new OpeningTradeItem([
            'company_id' => $this->company->id,
            'side' => OpeningTradeItem::SIDE_VENDOR,
            'vendor_id' => 777,
            'opening_date' => '2026-10-01',
            'currency_code' => 'ILS',
            'amount_currency' => '10.000000',
            'status' => OpeningTradeItem::STATUS_POSTED,
        ]);
        $vendorChunk2Item->id = 505;
        $vendorChunk2Item->exists = true;

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            OpeningTradeItem::calculateOutstandingBatch($companyAItems->concat([$vendorChunk2Item]), '2026-10-31');
            $this->fail('Expected InvalidArgumentException for mixed side across chunk boundary.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('one side', $e->getMessage());
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // CustomerStatementQuery::batchOpeningItemPositions rejects vendor side too
        $batchMethod = new ReflectionMethod(CustomerStatementQuery::class, 'batchOpeningItemPositions');
        $batchMethod->setAccessible(true);
        try {
            $batchMethod->invoke(app(CustomerStatementQuery::class), new EloquentCollection([$vendorChunk2Item]), '2026-10-31');
            $this->fail('Expected InvalidArgumentException for vendor side in CustomerStatementQuery.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('customer side', $e->getMessage());
        }

        // An assigned key does not make an unsaved item persisted.
        $unsaved = new OpeningTradeItem([
            'company_id' => $this->company->id,
            'side' => OpeningTradeItem::SIDE_CUSTOMER,
            'customer_id' => $customerA->id,
            'opening_date' => '2026-10-01',
            'currency_code' => 'ILS',
            'amount_currency' => '10.000000',
            'status' => OpeningTradeItem::STATUS_POSTED,
        ]);
        $unsaved->id = 505;
        try {
            OpeningTradeItem::calculateOutstandingBatch([$unsaved], '2026-10-31');
            $this->fail('Expected InvalidArgumentException for unsaved OpeningTradeItem.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('persisted', $e->getMessage());
        }

        // Cross-tenant CustomerStatementQuery::execute fails closed
        app(CompanyContext::class)->setCompany($otherCompany, $this->owner);
        $this->expectException(NoActiveCompanyException::class);
        app(CustomerStatementQuery::class)->execute($customerA, '2026-10-01', '2026-10-31');
    }

    public function test_compute_currency_aging_fails_closed_when_opening_position_missing(): void
    {
        $item = new OpeningTradeItem([
            'company_id' => $this->company->id,
            'side' => OpeningTradeItem::SIDE_CUSTOMER,
            'opening_date' => '2026-10-01',
            'due_date' => '2026-10-15',
            'currency_code' => 'ILS',
            'amount_currency' => '100.000000',
        ]);
        $item->id = 4242;

        $computeMethod = new ReflectionMethod(CustomerStatementQuery::class, 'computeCurrencyAging');
        $computeMethod->setAccessible(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing opening trade position for item [4242].');
        $computeMethod->invoke(
            app(CustomerStatementQuery::class),
            'ILS',
            CarbonImmutable::parse('2026-10-31', 'Asia/Hebron')->toMutable()->startOfDay(),
            'Asia/Hebron',
            new EloquentCollection,
            new EloquentCollection([$item]),
            [],
            []
        );
    }

    public function test_public_share_with_cleared_company_context_batches_opening_items_cleanly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));
        $this->company->update(['timezone' => 'Asia/Hebron']);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل مشاركة أرصدة افتتاحية',
            'name_en' => 'Shared Opening Customer',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        $openActive = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-10-01',
            amount: '300.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'share-open-active',
            originalReference: 'SHARE-OP-1',
            dueDate: '2026-10-15',
        );
        $openToReverse = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-10-02',
            amount: '120.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'share-open-rev',
            originalReference: 'SHARE-OP-2',
            dueDate: '2026-10-15',
        );
        app(ReverseOpeningTradeItemAction::class)->execute($openToReverse->fresh(), $this->owner, 'Share reversal', '2026-10-05');

        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '100.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'share-open-pay',
            'allocations' => [['opening_trade_item_id' => $openActive->id, 'allocated_amount' => '100.00']],
        ]);

        $shareResult = app(PublicShareService::class)->createShare(
            $this->company,
            $this->owner,
            PublicShare::SUBJECT_CUSTOMER_STATEMENT,
            $customer->id,
            password: 'share-password-123'
        );

        // Clear CompanyContext completely (public-share guest mode)
        app(CompanyContext::class)->clear();

        $freshOpeningItems = CompanyScope::executeWithoutScope(
            static fn (): EloquentCollection => OpeningTradeItem::query()
                ->where('company_id', $customer->company_id)
                ->where('customer_id', $customer->id)
                ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
                ->get()
        );

        // Even WITHOUT executeWithoutScope and WITHOUT preloaded relations, batching works safely under cleared context
        $directBatch = OpeningTradeItem::calculateOutstandingBatch($freshOpeningItems, '2026-10-31');
        $this->assertSame('200.00', (string) $directBatch[(int) $openActive->id]->toScale(2));
        $this->assertTrue($directBatch[(int) $openToReverse->id]->isZero());

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $sharedStmt = CompanyScope::executeWithoutScope(
                static fn (): array => app(CustomerStatementQuery::class)->executeForShare($shareResult['share'], $customer->fresh())
            );
            $shareQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertLessThanOrEqual(14, count($shareQueries));
        $this->assertSame('200.00', $sharedStmt['currencies']['ILS']['closing_balance']);
        $this->assertSame('200.00', $sharedStmt['currencies']['ILS']['aging']['days_1_30']);
        $this->assertSame('200.00', $sharedStmt['currencies']['ILS']['aging']['total']);
    }

    public function test_matched_http_print_pdf_and_report_protocols_with_batched_opening_items(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Hebron'));
        $this->company->update(['timezone' => 'Asia/Hebron']);

        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name_ar' => 'عميل بروتوكول الطباعة',
            'name_en' => 'Protocol Customer',
            'preferred_locale' => 'ar',
            'active' => true,
            'created_by' => $this->owner->id,
        ]);

        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_CUSTOMER,
            partyId: (int) $customer->id,
            openingDate: '2026-09-01',
            amount: '300.00',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'proto-open-1',
            originalReference: 'PROTO-OP-1',
            dueDate: '2026-10-15',
        );
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-10',
            'payment_method' => 'cash',
            'amount' => '100.00',
            'exchange_rate' => '1',
            'idempotency_key' => 'proto-pay-1',
            'allocations' => [['opening_trade_item_id' => $opening->id, 'allocated_amount' => '100.00']],
        ]);
        app(PostSalesInvoiceAction::class)->execute(
            app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
                'customer_id' => $customer->id,
                'currency_code' => 'USD',
                'exchange_rate' => '3.50',
                'issue_date' => '2026-10-05',
                'due_date' => '2026-11-15',
                'lines' => [['item_description' => 'USD Service', 'quantity' => '1', 'unit_price' => '50.00']],
            ]),
            $this->owner
        );

        $this->activateUser($this->owner);

        // 1. Livewire statement HTML route
        $htmlResp = $this->get(route('customers.statement', [
            'publicId' => $customer->public_id,
            'from' => '2026-09-01',
            'to' => '2026-10-31',
        ]))->assertOk();
        $this->assertStringContainsString('200.00', $htmlResp->getContent());
        $this->assertStringContainsString('50.00', $htmlResp->getContent());

        // 2. Print HTML (AR RTL and EN LTR) + PDF (AR and EN)
        foreach (['ar' => 'rtl', 'en' => 'ltr'] as $locale => $dir) {
            $printHtml = $this->get(route('pdf.statement', $customer->public_id).'?'.http_build_query([
                'locale' => $locale,
                'format' => 'print',
                'from' => '2026-09-01',
                'to' => '2026-10-31',
            ]))->assertOk()->getContent();
            $this->assertStringContainsString('dir="'.$dir.'"', $printHtml);
            $this->assertStringContainsString('PROTO-OP-1', $printHtml);

            $pdfBytes = $this->get(route('pdf.statement', $customer->public_id).'?'.http_build_query([
                'locale' => $locale,
                'format' => 'pdf',
                'from' => '2026-09-01',
                'to' => '2026-10-31',
            ]))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
            $this->assertStringStartsWith('%PDF-', $pdfBytes);
        }

        // 3. Report query wrapper
        $report = app(CustomerStatementReportQuery::class)->execute($this->company, [
            'customer_id' => $customer->id,
            'period' => ['start_date' => '2026-09-01', 'end_date' => '2026-10-31'],
            'per_page' => 10,
        ], $this->owner);
        $this->assertSame('200.00', $report->totals['ILS']['closing_balance']);
        $this->assertSame('200.00', $report->totals['ILS']['aging']['days_1_30']);
        $this->assertSame('50.00', $report->totals['USD']['closing_balance']);

        // 4. Protected calculateAging() override path also batches opening items
        $subclass = new class extends CustomerStatementQuery
        {
            public int $calls = 0;

            protected function calculateAging(Customer $customer, string $currency, ?string $asOfDate = null): array
            {
                $this->calls++;

                return parent::calculateAging($customer, $currency, $asOfDate);
            }
        };
        $overrideStmt = $subclass->execute($customer->fresh(), '2026-09-01', '2026-10-31');
        $this->assertSame(2, $subclass->calls);
        $this->assertSame('200.00', $overrideStmt['currencies']['ILS']['aging']['total']);
        $this->assertSame('50.00', $overrideStmt['currencies']['USD']['aging']['total']);
    }

    private function insertSyntheticOpeningItem(
        int $customerId,
        string $openingDate,
        ?string $dueDate,
        string $currencyCode,
        string $amountCurrency,
        int $postingBatchId,
        string $ref,
    ): OpeningTradeItem {
        $id = DB::table('opening_trade_items')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'company_id' => $this->company->id,
            'side' => OpeningTradeItem::SIDE_CUSTOMER,
            'customer_id' => $customerId,
            'vendor_id' => null,
            'opening_date' => $openingDate,
            'original_reference' => $ref,
            'due_date' => $dueDate,
            'currency_code' => $currencyCode,
            'amount_currency' => $amountCurrency,
            'exchange_rate' => '1.0000000000',
            'carrying_value_base' => $amountCurrency,
            'party_snapshot' => json_encode(['name_ar' => 'اختبار', 'name_en' => 'Test'], JSON_THROW_ON_ERROR),
            'company_snapshot' => json_encode(['name_ar' => 'شركة', 'name_en' => 'Company'], JSON_THROW_ON_ERROR),
            'control_route' => json_encode(['system_key' => 'accounts_receivable'], JSON_THROW_ON_ERROR),
            'created_by' => $this->owner->id,
            'source_identity' => 'manual',
            'idempotency_key' => 'synth-'.Str::ulid(),
            'idempotency_payload_hash' => hash('sha256', $ref.Str::ulid()),
            'posting_batch_id' => $postingBatchId,
            'status' => OpeningTradeItem::STATUS_POSTED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return OpeningTradeItem::query()->findOrFail($id);
    }

    /**
     * Untouched e4563731 single-item OpeningTradeItem::calculateOutstanding oracle.
     */
    private function oracleOpeningOutstanding(OpeningTradeItem $item, ?string $asOfDate = null): BigDecimal
    {
        if ($asOfDate !== null && $item->opening_date->toDateString() > $asOfDate) {
            return BigDecimal::zero();
        }
        if ($item->hasCanonicalReversal()) {
            $revBatch = $item->reversalPostingBatch;
            $revDate = $revBatch?->posting_date?->toDateString()
                ?? ($item->reversed_at ? Carbon::parse($item->reversed_at)->toDateString() : Carbon::parse($item->opening_date)->toDateString());
            if ($asOfDate === null || $revDate <= $asOfDate) {
                return BigDecimal::zero();
            }
        }

        $prefix = $item->isCustomerSide() ? 'customer' : 'vendor';
        $rows = DB::table($prefix.'_payment_allocations as a')
            ->join($prefix.'_payments as p', 'p.id', '=', 'a.'.$prefix.'_payment_id')
            ->join('posting_batches as pb', 'pb.id', '=', 'p.posting_batch_id')
            ->leftJoin('posting_batches as pr', 'pr.id', '=', 'p.reversal_posting_batch_id')
            ->leftJoin($prefix.'_payment_application_events as e', 'e.id', '=', 'a.application_event_id')
            ->leftJoin('posting_batches as eb', 'eb.id', '=', 'e.posting_batch_id')
            ->leftJoin('posting_batches as er', 'er.id', '=', 'e.reversal_posting_batch_id')
            ->where('a.company_id', $item->company_id)
            ->where('p.company_id', $item->company_id)
            ->where('a.opening_trade_item_id', $item->id);
        if ($asOfDate === null) {
            $rows->where('p.is_reversed', false)
                ->where(fn ($q) => $q->whereNull('a.application_event_id')
                    ->orWhere(fn ($e) => $e->whereNotNull('e.applied_at')->whereNull('e.reversed_at')->whereNull('e.reversal_posting_batch_id')));
        } else {
            $rows->where('pb.posting_date', '<=', $asOfDate)
                ->where(fn ($q) => $q->whereNull('pr.id')->orWhere('pr.posting_date', '>', $asOfDate))
                ->where(fn ($q) => $q->whereNull('a.application_event_id')->orWhere(fn ($e) => $e
                    ->whereNotNull('e.applied_at')
                    ->whereRaw('COALESCE(eb.posting_date, e.application_date) <= ?', [$asOfDate])
                    ->where(fn ($r) => $r
                        ->where(fn ($notRev) => $notRev->whereNull('er.id')->whereNull('e.reversed_at'))
                        ->orWhereRaw('COALESCE(er.posting_date, pr.posting_date) > ?', [$asOfDate]))));
        }
        $allocated = BigDecimal::zero();
        foreach ($rows->get(['a.allocated_amount']) as $row) {
            $allocated = $allocated->plus($row->allocated_amount);
        }
        $remaining = BigDecimal::of($item->amount_currency)->minus($allocated);

        return $remaining->isPositive() ? $remaining : BigDecimal::zero();
    }

    private function makeOracleStatementQuery(): CustomerStatementQuery
    {
        $oracleFn = fn (OpeningTradeItem $item, ?string $asOf): BigDecimal => $this->oracleOpeningOutstanding($item, $asOf);

        return new class($oracleFn) extends CustomerStatementQuery
        {
            /** @var \Closure(OpeningTradeItem, ?string): BigDecimal */
            private \Closure $oracle;

            /** @param \Closure(OpeningTradeItem, ?string): BigDecimal $oracle */
            public function __construct(\Closure $oracle)
            {
                $this->oracle = $oracle;
            }

            protected function calculateAging(Customer $customer, string $currency, ?string $asOfDate = null): array
            {
                $companyTz = $customer->relationLoaded('company')
                    ? ($customer->company?->timezone ?: config('app.timezone', 'UTC'))
                    : (Company::query()->whereKey($customer->company_id)->value('timezone') ?: config('app.timezone', 'UTC'));
                $today = $asOfDate === null ? Carbon::now($companyTz)->startOfDay() : Carbon::parse($asOfDate, $companyTz)->startOfDay();
                $todayDate = $today->toDateString();

                $invoices = SalesInvoice::query()
                    ->where('company_id', $customer->company_id)
                    ->where('customer_id', $customer->id)
                    ->where('currency_code', $currency)
                    ->where('issue_date', '<=', $todayDate)
                    ->where(fn ($q) => $q->where('status', 'posted')->orWhere(fn ($v) => $v->where('status', 'void')->whereHas('voidPostingBatch', fn ($b) => $b->where('posting_date', '>', $todayDate))))
                    ->get();

                $openingItems = OpeningTradeItem::query()
                    ->where('company_id', $customer->company_id)
                    ->where('customer_id', $customer->id)
                    ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
                    ->whereNotNull('posting_batch_id')
                    ->with(['postingBatch', 'reversalPostingBatch'])
                    ->where('currency_code', $currency)
                    ->where('opening_date', '<=', $todayDate)
                    ->get();

                $minorUnits = in_array($currency, ['JOD', 'KWD', 'BHD', 'OMR'], true) ? 3 : 2;
                $buckets = [
                    'unspecified' => BigDecimal::zero(),
                    'current' => BigDecimal::zero(),
                    'days_1_30' => BigDecimal::zero(),
                    'days_31_60' => BigDecimal::zero(),
                    'days_61_90' => BigDecimal::zero(),
                    'days_90_plus' => BigDecimal::zero(),
                ];

                $receivable = app(ReceivablePositionAsOf::class);
                foreach ($invoices as $inv) {
                    $outstanding = $receivable->outstanding($inv, $todayDate);
                    if ($outstanding->isLessThanOrEqualTo(0)) {
                        continue;
                    }
                    $this->bucket($buckets, $outstanding, $inv->due_date, $today, $companyTz);
                }

                foreach ($openingItems as $item) {
                    $outstanding = ($this->oracle)($item, $todayDate);
                    if ($outstanding->isLessThanOrEqualTo(0)) {
                        continue;
                    }
                    $this->bucket($buckets, $outstanding, $item->due_date, $today, $companyTz);
                }

                $total = $buckets['unspecified']
                    ->plus($buckets['current'])
                    ->plus($buckets['days_1_30'])
                    ->plus($buckets['days_31_60'])
                    ->plus($buckets['days_61_90'])
                    ->plus($buckets['days_90_plus']);

                return [
                    'unspecified' => (string) $buckets['unspecified']->toScale($minorUnits),
                    'current' => (string) $buckets['current']->toScale($minorUnits),
                    'days_1_30' => (string) $buckets['days_1_30']->toScale($minorUnits),
                    'days_31_60' => (string) $buckets['days_31_60']->toScale($minorUnits),
                    'days_61_90' => (string) $buckets['days_61_90']->toScale($minorUnits),
                    'days_90_plus' => (string) $buckets['days_90_plus']->toScale($minorUnits),
                    'total' => (string) $total->toScale($minorUnits),
                ];
            }

            /** @param array<string, BigDecimal> $buckets */
            private function bucket(array &$buckets, BigDecimal $outstanding, mixed $dueDateValue, Carbon $today, string $companyTz): void
            {
                if ($dueDateValue === null) {
                    $buckets['unspecified'] = $buckets['unspecified']->plus($outstanding);

                    return;
                }
                $diffDays = Carbon::parse($dueDateValue, $companyTz)->startOfDay()->diffInDays($today, false);
                $bucket = match (true) {
                    $diffDays <= 0 => 'current',
                    $diffDays <= 30 => 'days_1_30',
                    $diffDays <= 60 => 'days_31_60',
                    $diffDays <= 90 => 'days_61_90',
                    default => 'days_90_plus',
                };
                $buckets[$bucket] = $buckets[$bucket]->plus($outstanding);
            }
        };
    }
}
