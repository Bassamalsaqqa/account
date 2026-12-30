<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\TradeRegisterReturn;
use Tests\TestCase;

final class TradeRegisterReturnTest extends TestCase
{
    public function test_only_sales_retain_partial_status_and_a_valid_issue_date(): void
    {
        $filters = ['q' => 'ABC', 'status' => 'partial', 'date' => '2028-02-29', 'customer' => 3, 'page' => 2];
        request()->headers->set('referer', route('invoices.index', $filters));
        $this->assertSame(route('invoices.index', $filters).'#return-trade-ABC', TradeRegisterReturn::sales('ABC'));

        foreach (['2026-02-29', ['2026-01-01'], ''] as $invalid) {
            request()->headers->set('referer', route('invoices.index', ['date' => $invalid]));
            $this->assertSame(route('invoices.index').'#return-trade-ABC', TradeRegisterReturn::sales('ABC'));
        }

        request()->headers->set('referer', route('purchases.index', $filters));
        $this->assertSame(
            route('purchases.index', ['q' => 'ABC', 'page' => 2]).'#return-trade-ABC',
            TradeRegisterReturn::purchases('ABC'),
        );
    }

    public function test_payment_returns_preserve_only_their_own_filters_and_the_selected_row(): void
    {
        $filters = ['q' => 'A ١٢', 'customer' => 3, 'account' => 5, 'per_page' => 100, 'page' => 2];
        request()->headers->set('referer', route('payments.index', $filters + ['status' => 'posted', 'vendor' => 4]));
        $this->assertSame(route('payments.index', $filters).'#return-trade-ABC', TradeRegisterReturn::receipts('ABC'));

        request()->headers->set('referer', route('vendor-payments.index', [
            'q' => ['invalid'], 'vendor' => 9, 'customer' => 3, 'account' => 5, 'page' => -1,
        ]));
        $this->assertSame(
            route('vendor-payments.index', ['vendor' => 9, 'account' => 5]).'#return-trade-DEF',
            TradeRegisterReturn::vendorPayments('DEF'),
        );
        $this->assertSame(route('payments.index'), TradeRegisterReturn::receipts('ABC'));

        request()->headers->set('referer', 'https://other.invalid/vendor-payments?account=5');
        $this->assertSame(route('vendor-payments.index'), TradeRegisterReturn::vendorPayments('DEF'));
    }
}
