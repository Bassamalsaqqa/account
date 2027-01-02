<?php

declare(strict_types=1);

namespace Tests\Feature\Phase5E;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\VoidPurchaseAction;
use App\Actions\Purchasing\VoidPurchaseReturnAction;
use App\Domain\Purchasing\Queries\VendorBalanceQuery;
use App\Domain\Purchasing\Queries\VendorStatementQuery;
use App\Models\OpeningTradeItem;
use Brick\Math\BigDecimal;
use Carbon\Carbon;

class VendorStatementYearBoundaryTest extends Phase5ETestCase
{
    public function test_december_purchase_disappears_on_its_january_void_business_date(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 12:00:00', $this->company->timezone));
        $purchase = $this->createAndPostPurchase([
            'purchase_date' => '2026-12-30',
            'due_date' => '2026-12-31',
        ]);
        $before = $this->balances();
        app(VoidPurchaseAction::class)->execute($purchase, $this->owner, 'Duplicate receipt', '2027-01-01');

        $query = app(VendorStatementQuery::class);
        $december = $query->execute($this->vendor, '2026-12-01', '2026-12-31')['currencies']['ILS'];
        $this->assertSame([$purchase->purchase_number], array_column($december['entries'], 'number'));
        $this->assertSame('100.00', $december['aging']['current']);
        $this->assertReconciled($december, $before['ILS'], '100.00');
        $this->assertSame([], $query->execute($this->vendor, null, '2027-01-01')['currencies']);
    }

    public function test_return_keeps_its_pre_range_purchase_reference_until_the_void_date(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 12:00:00', $this->company->timezone));
        $purchase = $this->createAndPostPurchase([
            'purchase_date' => '2026-12-20',
            'due_date' => '2026-12-30',
        ]);
        $return = $this->createAndPostReturn($purchase, [
            'return_date' => '2026-12-31',
            'lines' => [['quantity' => '2']],
        ]);
        $before = $this->balances();
        app(VoidPurchaseReturnAction::class)->execute($return, $this->owner, 'Goods retained', '2027-01-02');

        $query = app(VendorStatementQuery::class);
        foreach (['2026-12-31', '2027-01-01'] as $cutoff) {
            $group = $query->execute($this->vendor, '2026-12-31', $cutoff)['currencies']['ILS'];
            $this->assertSame('100.00', $group['opening_balance']);
            $this->assertSame(['purchase_return'], array_column($group['entries'], 'type'));
            $this->assertSame($return->return_number, $group['entries'][0]['number']);
            $this->assertSame($purchase->purchase_number, $group['entries'][0]['reference']);
            $this->assertSame('20.00', $group['total_debits']);
            $this->assertSame('80.00', $group['aging']['days_1_30']);
            $this->assertReconciled($group, $before['ILS'], '80.00');
        }

        $after = $query->execute($this->vendor, '2026-12-31', '2027-01-02')['currencies']['ILS'];
        $this->assertSame([], $after['entries']);
        $this->assertSame('100.00', $after['aging']['days_1_30']);
        $this->assertReconciled($after, $this->balances()['ILS'], '100.00');
    }

    public function test_partial_opening_settlement_and_foreign_advance_reconcile_separately(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 12:00:00', $this->company->timezone));
        $opening = app(PostOpeningTradeItemAction::class)->execute(
            company: $this->company,
            side: OpeningTradeItem::SIDE_VENDOR,
            partyId: $this->vendor->id,
            openingDate: '2026-12-01',
            amount: '125.30',
            currencyCode: 'ILS',
            exchangeRate: '1',
            actor: $this->owner,
            idempotencyKey: 'year-end-opening',
            dueDate: '2026-12-01',
        );
        $this->createAndPostPurchase([
            'purchase_date' => '2026-12-31',
            'due_date' => '2027-01-10',
            'currency_code' => 'USD',
            'exchange_rate' => '3.6000000000',
            'lines' => [['quantity' => '3', 'unit_cost' => '10']],
        ]);
        $before = $this->balances();
        $payments = app(PostVendorPaymentAction::class);
        $payments->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2027-01-01',
            'payment_method' => 'cash',
            'amount' => '40.15',
            'exchange_rate' => '1.0000000000',
            'idempotency_key' => 'year-end-partial',
            'allocations' => [[
                'kind' => 'opening_trade_item',
                'opening_trade_item_id' => $opening->id,
                'allocated_amount' => '40.15',
            ]],
        ]);
        $payments->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id,
            'money_account_id' => $this->usdCashAccount->id,
            'payment_date' => '2027-01-02',
            'payment_method' => 'cash',
            'amount' => '50.25',
            'exchange_rate' => '3.6000000000',
            'idempotency_key' => 'year-end-advance',
            'allocations' => [],
        ]);

        $query = app(VendorStatementQuery::class);
        $december = $query->execute($this->vendor, null, '2026-12-31')['currencies'];
        $this->assertSame('125.30', $december['ILS']['aging']['days_1_30']);
        $this->assertReconciled($december['ILS'], $before['ILS'], '125.30');
        $this->assertReconciled($december['USD'], $before['USD'], '30.00');

        $january = $query->execute($this->vendor, '2027-01-01', '2027-01-02')['currencies'];
        $after = $this->balances();
        $this->assertSame('125.30', $january['ILS']['opening_balance']);
        $this->assertSame('85.15', $january['ILS']['aging']['days_31_60']);
        $this->assertReconciled($january['ILS'], $after['ILS'], '85.15');
        $this->assertSame('30.00', $january['USD']['opening_balance']);
        $this->assertSame('30.00', $january['USD']['aging']['current']);
        $this->assertSame(['-20.25'], array_column($january['USD']['entries'], 'balance'));
        $this->assertReconciled($january['USD'], $after['USD'], '30.00', '50.25');
    }

    /** @return array<string, string> */
    private function balances(): array
    {
        // Capture current principal before later events change the independent balance query.
        $balances = app(VendorBalanceQuery::class)->execute([$this->vendor->id]);

        return array_map(static fn (array $row): string => (string) BigDecimal::of($row['balance'])->toScale(2), $balances[$this->vendor->id]);
    }

    /** @param  array<string, mixed>  $group */
    private function assertReconciled(array $group, string $balance, string $gross, string $advance = '0.00'): void
    {
        $aging = $group['aging'];
        $this->assertSame($balance, $group['closing_balance']);
        $this->assertSame($balance, $aging['signed_vendor_balance']);
        $this->assertSame($gross, $aging['gross_open_purchases']);
        $this->assertSame($advance, $aging['unapplied_credit_position']);
        $this->assertSame($balance, (string) BigDecimal::of($gross)->minus($advance));
        $this->assertSame(BigDecimal::of($balance)->isPositive() ? $balance : '0.00', $aging['net_payable']);
        $this->assertSame(BigDecimal::of($balance)->isNegative() ? substr($balance, 1) : '0.00', $aging['net_vendor_credit']);
        $this->assertSame($balance, (string) BigDecimal::of($aging['net_payable'])->minus($aging['net_vendor_credit']));
        $sum = BigDecimal::zero();
        foreach (['unspecified', 'current', 'days_1_30', 'days_31_60', 'days_61_90', 'days_90_plus'] as $bucket) {
            $sum = $sum->plus($aging[$bucket]);
        }
        $this->assertSame($gross, (string) $sum);
    }
}
