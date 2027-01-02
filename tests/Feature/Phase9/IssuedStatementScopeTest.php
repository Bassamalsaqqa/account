<?php

declare(strict_types=1);

namespace Tests\Feature\Phase9;

use App\Actions\Sales\CreateSalesInvoiceDraftAction;
use App\Actions\Sales\PostSalesInvoiceAction;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Models\Customer;
use App\Models\PublicShare;
use App\Models\SalesInvoice;
use App\Services\Sales\IssuedFinancialShares;
use App\Services\Sales\PublicShareService;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Phase5E\Phase5ETestCase;

class IssuedStatementScopeTest extends Phase5ETestCase
{
    private function invoice(Customer $customer, string $date, string $currency, string $amount): SalesInvoice
    {
        $draft = app(CreateSalesInvoiceDraftAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $customer->id,
            'currency_code' => $currency,
            'exchange_rate' => $currency === 'USD' ? '3.5' : '1',
            'issue_date' => $date,
            'lines' => [['item_description' => 'Statement fixture', 'quantity' => '1', 'unit_price' => $amount]],
        ]);

        return app(PostSalesInvoiceAction::class)->execute($draft, $this->owner);
    }

    public function test_issued_statement_freezes_inclusive_rows_by_currency_and_enforces_expiry_and_revocation(): void
    {
        RateLimiter::clear('financial-ip:'.hash('sha256', '127.0.0.1'));
        $customer = Customer::create([
            'company_id' => $this->company->id, 'created_by' => $this->owner->id,
            'name_ar' => 'عميل الاختبار', 'name_en' => 'Statement customer', 'active' => true,
        ]);
        $from = '2026-10-02';
        $to = '2026-10-04';
        $this->invoice($customer, '2026-10-01', 'ILS', '11');
        $ils = $this->invoice($customer, $from, 'ILS', '23');
        $usd = $this->invoice($customer, $to, 'USD', '37');
        $this->invoice($customer, '2026-10-05', 'USD', '41');

        $service = app(PublicShareService::class);
        $expires = now('UTC')->addMinutes(5)->startOfSecond();
        $issued = $service->createShare(
            $this->company, $this->owner, PublicShare::SUBJECT_CUSTOMER_STATEMENT, $customer->id,
            expiresAt: $expires, password: 'statement-pass', scope: ['from' => $from, 'to' => $to, 'locale' => 'en'],
        );
        // Issued grants serve sealed content. Only legacy grants use executeForShare().
        $this->assertSame(IssuedFinancialShares::PROFILE, $issued['share']->access_profile);
        $url = $issued['url'];
        $json = $url.'?format=json';
        $password = ['password' => 'statement-pass'];
        $this->post($url, $password)->assertRedirect();
        $original = $this->get($json)->assertOk()
            ->assertJsonPath('document.from_date', $from)
            ->assertJsonPath('document.to_date', $to)
            ->json();
        $currencies = $original['statement']['currencies'];
        $this->assertEqualsCanonicalizing(['ILS', 'USD'], array_keys($currencies));
        $this->assertSame([$ils->invoice_number], array_column($currencies['ILS']['entries'], 'number'));
        $this->assertSame([$usd->invoice_number], array_column($currencies['USD']['entries'], 'number'));
        $this->assertSame('11.00', $currencies['ILS']['opening_balance']);
        $this->assertSame('34.00', $currencies['ILS']['closing_balance']);
        $this->assertSame('37.00', $currencies['USD']['closing_balance']);

        $later = $this->invoice($customer, '2026-10-03', 'USD', '53');
        $live = app(CustomerStatementQuery::class)->execute($customer, $from, $to);
        $this->assertContains($later->invoice_number, array_column($live['currencies']['USD']['entries'], 'number'));
        $this->assertSame($original, $this->get($json)->assertOk()->json());

        $this->travelTo($expires, function () use ($url, $json, $password): void {
            $this->get($json)->assertNotFound();
            $this->post($url, $password)->assertNotFound();
        });

        $this->post($url, $password)->assertRedirect();
        $this->get($json)->assertOk();
        $service->revokeShare($issued['share'], $this->owner);
        $this->get($json)->assertNotFound();
        $this->post($url, $password)->assertNotFound();
    }
}
