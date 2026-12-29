<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Sales\SaleQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class SaleQuoteTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    public function test_bilingual_quote_and_explicit_prior_selection_are_read_only(): void
    {
        $this->assistantSaleFixture();
        $service = app(SaleQuote::class);
        foreach ([self::SALE_EN, self::SALE_AR] as $text) {
            $quote = $service->start($this->company, $this->owner, $text);
            $this->assertArrayHasKey('terms', $quote);
            $this->assertSame('172.00', $quote['terms']['total']);
            $this->assertSame('72.00', $quote['terms']['due']);
            $offer = $quote['terms']['lines'][0]['offer'];
            $this->assertSame('INV-1032', $offer['source']['source_number']);
            $revised = $service->revise($this->company, $this->owner, $quote, ['kind' => 'choose', 'choice_ref' => $offer['choice_ref']]);
            $this->assertSame('168.00', $revised['terms']['total']);
            $this->assertSame('68.00', $revised['terms']['due']);
            $service->recheck($this->company, $this->owner, $revised);
        }
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }
}
