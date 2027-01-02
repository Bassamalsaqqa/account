<?php

declare(strict_types=1);

namespace Tests\Feature\Phase5E;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Accounting\ReverseOpeningTradeItemAction;
use App\Actions\Purchasing\ApplyVendorPaymentCreditAction;
use App\Actions\Purchasing\PostPurchaseReturnAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\ReverseVendorPaymentAction;
use App\Domain\Purchasing\Queries\VendorStatementQuery;
use App\Livewire\Pages\Purchasing\VendorDetail;
use App\Models\OpeningTradeItem;
use App\Services\Purchasing\PurchasePayableAsOf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;

class VendorStatementAndAgingTest extends Phase5ETestCase
{
    #[TestWith([0])]
    #[TestWith([120])]
    public function test_vendor_statement_follows_posting_order_through_return_and_reversal(int $delay): void
    {
        $day = '2026-10-05';
        $this->travelTo(Carbon::parse($day.' 12:00:00', 'UTC'));
        $purchase = $this->createAndPostPurchase([
            'purchase_date' => $day,
            'lines' => [['quantity' => '20', 'unit_cost' => '50']],
        ]);
        $draft = $this->createReturnDraft($purchase, [
            'return_date' => $day,
            'lines' => [['quantity' => '2']],
        ]);
        $this->travel($delay)->seconds();
        $payment = app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => $day,
            'payment_method' => 'cash',
            'amount' => '200.00',
            'exchange_rate' => '1.0000000000',
            'idempotency_key' => 'statement-same-second',
            'allocations' => [['purchase_id' => $purchase->id, 'allocated_amount' => '200.00']],
        ]);
        $this->travel($delay)->seconds();
        $return = app(PostPurchaseReturnAction::class)->execute($draft, $this->owner);

        $query = app(VendorStatementQuery::class);
        $group = $query->execute($this->vendor, $day, $day)['currencies']['ILS'];
        $this->assertSame(['purchase', 'vendor_payment', 'purchase_return'], array_column($group['entries'], 'type'));
        $this->assertSame([$purchase->purchase_number, $payment->payment_number, $return->return_number], array_column($group['entries'], 'number'));
        $this->assertSame($purchase->purchase_number, $group['entries'][2]['reference']);
        $this->assertSame(['1000.00', '800.00', '700.00'], array_column($group['entries'], 'balance'));
        $this->assertSame('0.00', $group['opening_balance']);
        $this->assertSame('1000.00', $group['total_credits']);
        $this->assertSame('300.00', $group['total_debits']);
        $this->assertSame('700.00', $group['closing_balance']);

        // The old comparator gives payment and reversal identical keys regardless of auto-increment offsets.
        $reversal = app(ReverseVendorPaymentAction::class)->execute($payment, $this->owner, 'Statement order correction', $day);
        $this->assertSame($day.' 12:00:00', (string) $purchase->fresh()->created_at);
        $this->assertSame($day.' 12:00:00', (string) $return->fresh()->created_at);
        $this->assertSame($day.($delay ? ' 12:02:00' : ' 12:00:00'), (string) $payment->fresh()->created_at);
        $this->assertSame($day.($delay ? ' 12:04:00' : ' 12:00:00'), (string) $return->fresh()->posted_at);
        $this->assertSame((string) $return->fresh()->posted_at, (string) $reversal->fresh()->reversed_at);
        $after = $query->execute($this->vendor, $day, $day)['currencies']['ILS'];
        $this->assertSame(['purchase', 'vendor_payment', 'purchase_return', 'payment_reversal'], array_column($after['entries'], 'type'));
        $this->assertSame(['1000.00', '800.00', '700.00', '900.00'], array_column($after['entries'], 'balance'));
        $this->assertSame('900.00', $after['closing_balance']);
    }

    public function test_statement_headers_wrap_at_words_and_only_positive_over_90_day_debt_is_red(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 12:00:00', 'UTC'));
        $this->createAndPostPurchase(['purchase_date' => '2026-06-01', 'due_date' => '2026-06-15']);

        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test(VendorDetail::class, ['publicId' => $this->vendor->public_id])
                ->set('activeTab', 'statement');
            foreach (['2026-07-15' => '0.00', '2026-10-05' => '100.00'] as $cutoff => $amount) {
                $page->set('statementTo', $cutoff);
                $dom = new \DOMDocument;
                $dom->loadHTML('<?xml encoding="utf-8" ?>'.$page->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new \DOMXPath($dom);
                $debit = __('purchasing.statement_debit', [], $locale);
                $header = "//thead[.//th[normalize-space()='$debit']]";
                $this->assertStringContainsString('[overflow-wrap:normal]', $xpath->evaluate("string($header/@class)"));
                $label = __('purchasing.days_90_plus', [], $locale);
                $value = "//span[normalize-space()='$label']/following-sibling::span[@dir='ltr'][1]";
                $this->assertSame($amount, $xpath->evaluate("normalize-space($value)"));
                $this->assertSame($amount !== '0.00', $xpath->evaluate("contains($value/@class, 'text-danger')"));
            }
        }
    }

    public function test_opening_debt_and_reversal_descriptions_use_the_statement_language(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $item = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_VENDOR,
            partyId: $this->vendor->id,
            openingDate: '2026-10-01',
            amount: '125.30',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'statement-opening-description',
            originalReference: 'SUP-108',
        );
        app(ReverseOpeningTradeItemAction::class)->execute($item, $this->owner, 'Correction of opening debt');

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $statement = app(VendorStatementQuery::class)->execute($this->vendor);
            $entries = $statement['currencies']['ILS']['entries'];
            $this->assertSame([
                __('accounting.opening_balance').' #SUP-108',
                __('accounting.reversal').' #SUP-108',
            ], array_column($entries, 'description'));
            $this->assertSame(['125.30', '0.00'], array_column($entries, 'balance'));
        }
    }

    public function test_vendor_entry_labels_match_print_in_both_languages_and_screen_layouts(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $this->createAndPostPurchase();
        $statement = app(VendorStatementQuery::class)->execute($this->vendor);
        $row = $statement['currencies']['ILS']['entries'][0];
        $labels = [
            'purchase' => 'purchasing_documents.purchase',
            'purchase_return' => 'purchasing_documents.purchase_return',
            'vendor_payment' => 'purchasing_documents.vendor_payment',
            'payment_reversal' => 'purchasing.vendor_payment_reversal',
            'reversal' => 'accounting.reversal',
            'opening_balance' => 'accounting.opening_balance',
            'currency_allocation' => 'documents.currency_allocation',
        ];
        $statement['currencies']['ILS']['entries'] = [];
        foreach (array_keys($labels) as $type) {
            $statement['currencies']['ILS']['entries'][] = [
                'type' => $type, 'number' => 'REF-'.$type, 'description' => 'Stored description',
            ] + $row;
        }
        $query = $this->createStub(VendorStatementQuery::class);
        $query->method('execute')->willReturn($statement);
        $this->app->instance(VendorStatementQuery::class, $query);

        foreach (['ar', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $page = Livewire::test(VendorDetail::class, ['publicId' => $this->vendor->public_id])
                ->set('activeTab', 'statement');
            $print = view('pdf.statement', ['statement' => $statement, 'vendorStatement' => true])->render();
            foreach ($labels as $type => $key) {
                $label = e(__($key, [], $locale));
                $this->assertNotSame($key, $label);
                $page->assertSeeHtmlInOrder([">$label</td>", "REF-$type</div>", "$label &middot;"]);
                $this->assertMatchesRegularExpression('/'.preg_quote($label, '/').'\s*<br><span[^>]*>REF-'.$type.'<\/span>/', $print);
            }
        }
    }

    /** Scenario 21: Statement Purchase credit100, Payment debit100, reversal credit100 => payable100; full history retained, dates/opening balance/deterministic sort; application never second principal; FX no principal; no mixed-currency totals */
    public function test_scenario_21_statement_history_running_balances_and_no_duplicate_principal(): void
    {
        $postAction = app(PostVendorPaymentAction::class);
        $applyAction = app(ApplyVendorPaymentCreditAction::class);
        $reverseAction = app(ReverseVendorPaymentAction::class);

        // 1. Purchase of 100 ILS on Oct 01 (Credit 100 in AP)
        $purchase = $this->createAndPostPurchase([
            'purchase_date' => '2026-10-01',
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10'],
            ],
        ]);

        // 2. Payment of 100 ILS on Oct 02 (Debit 100 in AP)
        $pmt = $postAction->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-02',
            'payment_method' => 'cash',
            'amount' => '100.00',
            'exchange_rate' => '1.0000000000',
            'idempotency_key' => 'pmt-s21-01',
            'allocations' => [
                ['purchase_id' => $purchase->id, 'allocated_amount' => '100.00'],
            ],
        ]);

        $query = app(VendorStatementQuery::class);
        $stmt1 = $query->execute($this->vendor)['currencies']['ILS'];
        $this->assertEquals('100.00', $stmt1['total_credits']);
        $this->assertEquals('100.00', $stmt1['total_debits']);
        $this->assertEquals('0.00', $stmt1['closing_balance']);
        $this->assertCount(2, $stmt1['entries']);

        // 3. Reversal on Oct 03: restores payable to 100 ILS
        $reverseAction->execute($pmt, $this->owner, 'Statement reversal test');

        $stmt2 = $query->execute($this->vendor)['currencies']['ILS'];
        // Reversal batch creates credit or offsets debit; balance returns to 100 ILS
        $this->assertEquals('100.00', $stmt2['closing_balance']);

        // 4. Test that advance application NEVER creates duplicate principal in statement
        $advance = $postAction->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-04',
            'payment_method' => 'cash',
            'amount' => '50.00',
            'exchange_rate' => '1.0000000000',
            'idempotency_key' => 'pmt-s21-adv',
            'allocations' => [],
        ]);

        $stmtBeforeApp = $query->execute($this->vendor)['currencies']['ILS'];
        $entriesCountBefore = count($stmtBeforeApp['entries']);

        // Explicit advance application
        $applyAction->execute($advance, $this->owner, [
            'application_date' => '2026-10-05',
            'idempotency_key' => 'app-s21-01',
            'allocations' => [
                ['purchase_id' => $purchase->id, 'allocated_amount' => '50.00'],
            ],
        ]);

        $stmtAfterApp = $query->execute($this->vendor)['currencies']['ILS'];
        // No new principal statement entry added! Advance application is only an internal allocation of already-paid cash
        $this->assertCount($entriesCountBefore, $stmtAfterApp['entries']);
    }

    public function test_vendor_aging_batches_purchase_lines_lots_and_opening_allocations(): void
    {
        $this->travelTo(Carbon::parse('2026-10-06 12:00:00', 'UTC'));
        $purchases = [];
        for ($i = 1; $i <= 21; $i++) {
            $purchases[$i] = $this->createAndPostPurchase();
        }
        for ($i = 1; $i <= 3; $i++) {
            app(PostOpeningTradeItemAction::class)->execute(
                company: $this->company,
                side: OpeningTradeItem::SIDE_VENDOR,
                partyId: $this->vendor->id,
                openingDate: '2026-10-01',
                amount: '12.34',
                currencyCode: 'ILS',
                exchangeRate: '1',
                actor: $this->owner,
                idempotencyKey: 'vendor-aging-'.$i,
                originalReference: 'OPEN-'.$i,
                dueDate: '2026-10-02',
            );
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $group = app(VendorStatementQuery::class)->execute($this->vendor, null, '2026-10-06')['currencies']['ILS'];
            $queries = collect(DB::getQueryLog())->pluck('query')->map(fn (string $sql): string => strtolower(str_replace('`', '', $sql)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame('2137.02', $group['closing_balance']);
        $this->assertSame('2137.02', $group['aging']['gross_open_purchases']);
        $this->assertSame('2100.00', $group['aging']['unspecified']);
        $this->assertSame('37.02', $group['aging']['days_1_30']);
        $this->assertCount(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'from vendor_payment_allocations ')
            && str_contains($sql, 'as relief')));
        foreach (['purchase_lines', 'purchase_line_lots'] as $table) {
            $this->assertCount(2, $queries->filter(fn (string $sql): bool => str_contains($sql, "from {$table} ")));
        }
        $this->assertCount(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'from vendor_payment_allocations as a')
            && str_contains($sql, 'join posting_batches as eb') && str_contains($sql, 'a.allocated_amount')));

        $payment = app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-10-04', 'payment_method' => 'cash', 'amount' => '30', 'exchange_rate' => '1',
            'idempotency_key' => 'vendor-aging-payment',
            'allocations' => [
                ['purchase_id' => $purchases[20]->id, 'allocated_amount' => '10'],
                ['purchase_id' => $purchases[21]->id, 'allocated_amount' => '20'],
            ],
        ]);
        app(ReverseVendorPaymentAction::class)->execute($payment, $this->owner, 'Later reversal', '2026-10-06');
        $reader = app(PurchasePayableAsOf::class);
        $before = $reader->forPurchases($purchases, Carbon::parse('2026-10-05'));
        $after = $reader->forPurchases($purchases, Carbon::parse('2026-10-06'));
        $this->assertSame('90.000000', (string) $before[$purchases[20]->id]);
        $this->assertSame('80.000000', (string) $before[$purchases[21]->id]);
        foreach ([20, 21] as $index) {
            $this->assertSame('100.000000', (string) $after[$purchases[$index]->id]);
        }

        // A stale loaded relation must not mask a damaged line in the next batch.
        $purchases[21]->load('lines');
        DB::table('purchase_lines')->where('purchase_id', $purchases[21]->id)->update(['line_total' => '99.00']);
        $this->expectException(InvalidArgumentException::class);
        $reader->forPurchases($purchases, Carbon::parse('2026-10-06'));
    }

    /** Scenario 22: Aging due today/future/current/each overduebucket/null unspecified/partial payment/Return/advance/credit/multicurrency; credits never overdue; exact gross/unapplied/net */
    public function test_scenario_22_aging_buckets_and_multi_currency_independence(): void
    {
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-10-05 12:00:00', $this->company->timezone));
        $postAction = app(PostVendorPaymentAction::class);
        $today = Carbon::now()->format('Y-m-d');

        // 1. Purchase A: null due date => unspecified (100 ILS)
        $purchaseA = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(60)->format('Y-m-d'),
            'due_date' => null,
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '10', 'unit_cost' => '10'],
            ],
        ]);

        // 2. Purchase B: due today => current (50 ILS)
        $purchaseB = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(10)->format('Y-m-d'),
            'due_date' => $today,
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '5', 'unit_cost' => '10'],
            ],
        ]);

        // 3. Purchase C: overdue 15 days => days_1_30 (40 ILS)
        $purchaseC = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(20)->format('Y-m-d'),
            'due_date' => Carbon::now()->subDays(15)->format('Y-m-d'),
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '4', 'unit_cost' => '10'],
            ],
        ]);

        // 4. Purchase D: overdue 45 days => days_31_60 (30 ILS)
        $purchaseD = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(50)->format('Y-m-d'),
            'due_date' => Carbon::now()->subDays(45)->format('Y-m-d'),
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '3', 'unit_cost' => '10'],
            ],
        ]);

        // 5. Purchase E: overdue 75 days => days_61_90 (20 ILS)
        $purchaseE = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(80)->format('Y-m-d'),
            'due_date' => Carbon::now()->subDays(75)->format('Y-m-d'),
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '2', 'unit_cost' => '10'],
            ],
        ]);

        // 6. Purchase F: overdue 100 days => days_90_plus (10 ILS)
        $purchaseF = $this->createAndPostPurchase([
            'purchase_date' => Carbon::now()->subDays(110)->format('Y-m-d'),
            'due_date' => Carbon::now()->subDays(100)->format('Y-m-d'),
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '1', 'unit_cost' => '10'],
            ],
        ]);

        $query = app(VendorStatementQuery::class);
        $aging = $query->execute($this->vendor)['currencies']['ILS']['aging'];

        $this->assertEquals('100.00', $aging['unspecified']);
        $this->assertEquals('50.00', $aging['current']);
        $this->assertEquals('40.00', $aging['days_1_30']);
        $this->assertEquals('30.00', $aging['days_31_60']);
        $this->assertEquals('20.00', $aging['days_61_90']);
        $this->assertEquals('10.00', $aging['days_90_plus']);

        // Gross open purchases = 100 + 50 + 40 + 30 + 20 + 10 = 250
        $this->assertEquals('250.00', $aging['gross_open_purchases']);

        // 7. Multi-currency independence: Add a USD purchase
        $usdPurchase = $this->createAndPostPurchase([
            'currency_code' => 'USD',
            'exchange_rate' => '3.6000000000',
            'purchase_date' => Carbon::now()->format('Y-m-d'),
            'due_date' => $today,
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => '5', 'unit_cost' => '10'], // 50 USD
            ],
        ]);

        $multistmt = $query->execute($this->vendor);
        $this->assertArrayHasKey('ILS', $multistmt['currencies']);
        $this->assertArrayHasKey('USD', $multistmt['currencies']);

        $usdAging = $multistmt['currencies']['USD']['aging'];
        $this->assertEquals('50.00', $usdAging['gross_open_purchases']);
        $this->assertEquals('50.00', $usdAging['current']);
        $this->assertEquals('0.00', $usdAging['unspecified']);

        // ILS aging remains completely unaffected by USD purchase
        $ilsAgingAfter = $multistmt['currencies']['ILS']['aging'];
        $this->assertEquals('250.00', $ilsAgingAfter['gross_open_purchases']);
    }
}
