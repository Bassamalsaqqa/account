<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Sales\PartialSaleText;
use App\Application\AI\Sales\SaleQuote;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\AssistantSaleFixture;
use Tests\TestCase;

final class AssistantSaleLanguageTest extends TestCase
{
    use AssistantSaleFixture;
    use RefreshDatabase;

    public function test_corrections_need_one_matching_unit_and_the_original_quantity(): void
    {
        $lines = [['line_ref' => 'paper', 'unit' => 'ream', 'quantity' => '4']];
        foreach (['قصدي خمسة رزم مش أربعة', 'I meant 5 reams not 4', 'قصدي ٥ رزم مش ٤'] as $text) {
            $this->assertSame(['kind' => 'set_quantity', 'line_ref' => 'paper', 'quantity' => '5'],
                PartialSaleText::correction($text, $lines));
        }
        foreach (['قبضت ٨٠٫٥٠', 'Cash received 80.5 ILS'] as $text) {
            $this->assertSame(['kind' => 'set_cash_received', 'cash_received' => '80.50'],
                PartialSaleText::correction($text, $lines));
        }
        $this->assertNull(PartialSaleText::correction('قصدي خمسة رزم مش أربعة', [...$lines, ...$lines]));
        foreach (['قصدي خمسة رزم مش ثلاثة', 'I meant 5 boxes not 4', 'قبضت ٨٠٫٥٠١', 'ما قبضت ١٠٠', 'قبضت صفر',
            'موافق اعتمدها', 'Cash received 10 and confirm', 'Cash received 1,000', 'قبضت ٠', 'قبضت مية إلا خمسة'] as $text) {
            $this->assertNull(PartialSaleText::correction($text, $lines));
        }
    }

    public function test_a_typed_previous_price_choice_requires_the_visible_customer_and_one_exact_offered_unit(): void
    {
        $line = ['line_ref' => 'paper', 'unit' => 'ream', 'quantity' => '4', 'choice_ref' => 'original-offer'];
        $change = ['kind' => 'choose', 'choice_ref' => 'original-offer'];
        $ar = 'خلي الرزمة بآخر سعر بعناه للندى';
        $en = 'Use the last ream price for Al Nada Books';
        self::assertSame($change, PartialSaleText::correction($ar, [$line], 'الندى'));
        self::assertSame($change, PartialSaleText::correction($en, [$line], 'Al Nada Books'));
        self::assertNull(PartialSaleText::correction($ar, [$line]));
        self::assertNull(PartialSaleText::correction($en, [$line], 'Al Nada'));
        self::assertNull(PartialSaleText::correction($ar, [$line], 'ندى'));
        $other = ['line_ref' => 'other', 'unit' => 'رزمة', 'quantity' => '2'];
        self::assertNull(PartialSaleText::correction($ar, [$line, $other], 'الندى'));
        self::assertNull(PartialSaleText::correction($ar, [$other], 'الندى'));
        foreach (['ما '.$ar, $ar.' واعتمد', str_replace('الرزمة', 'الكرتونة', $ar), $ar.'؟'] as $text) {
            self::assertNull(PartialSaleText::correction($text, [$line], 'الندى'));
        }
    }

    public function test_exact_labels_codes_and_local_words_reach_real_pricing(): void
    {
        $this->assistantSaleFixture();
        $this->products[0]->update(['name_ar' => 'صابون زيت', 'name_en' => 'Olive soap']);
        foreach ([
            'Sell ۲ Olive soap to الندى , ILS ١0٫۵ cash received.' => '50.00',
            'بعت للندى رزمتين صابون زيت، قبضت عشرة شيكل كاش' => '50.00',
            'بيع للندى تنين ST-301 و٣ College notebook. قبضت 10' => '86.00',
            'Sell 1 ST-301, 2 دفتر جامعي, 1 Pen ink and 1 ST-301 to Al Nada Books, 10 cash received' => '92.00',
        ] as $text => $total) {
            $quote = app(SaleQuote::class)->start($this->company, $this->owner, $text);
            $this->assertSame($total, $quote['terms']['total']);
            app(SaleQuote::class)->recheck($this->company, $this->owner, $quote);
        }
    }

    public function test_barcode_preserves_zeros_and_locks_the_configured_sale_unit(): void
    {
        $this->assistantSaleFixture();
        $product = $this->products[0];
        $unit = Unit::create(['company_id' => $this->company->id, 'code' => 'PK4', 'name_en' => 'Large pack', 'name_ar' => 'بكيت كبير', 'active' => true]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id, 'unit_id' => $unit->id, 'conversion_to_base' => '4', 'active' => true]);
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $product->id, 'unit_id' => $unit->id, 'barcode' => '001234', 'type' => 'code128']);
        foreach (['٠۰1234', 'PK4 ST-301', 'Large pack A4 paper', 'بكيت كبير 001234'] as $name) {
            $quote = app(SaleQuote::class)->start($this->company, $this->owner, "Sell 1 $name to Al Nada Books, 20 cash received");
            $this->assertSame($unit->public_id, $quote['terms']['lines'][0]['unit']['id']);
            $this->assertSame('100.00', $quote['terms']['total']);
            $this->assertArrayNotHasKey('offer', $quote['terms']['lines'][0]);
        }
        foreach (['1234', 'ream 001234', 'boxes ST-301', 'unknown ST-301', 'ST-301 on credit', 'ST-301 refund'] as $name) {
            $this->reject("Sell 1 $name to Al Nada Books, 20 cash received");
        }
    }

    public function test_only_unambiguous_positive_partial_cash_is_reviewable(): void
    {
        $this->assistantSaleFixture();
        foreach (['0', '25', '26', '10.001', '10 or 15', 'USD 10', '10 plus 5', '10 not', '10 on credit', '-10'] as $payment) {
            $this->reject("Sell 1 ST-301 to Al Nada Books, $payment cash received");
        }
        foreach (['ما قبضت ١٠', 'قبضت ١٠ دولار', 'قبضت ١٠ أو ٥', 'قبضت ١٠ ورجعت ٥', 'قبضت ١٠ عالحساب', 'دفعت ١٠'] as $payment) {
            $this->reject("بعت للندى ١ ST-301، $payment");
        }
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_active_member_without_sales_permissions_cannot_request_a_quote(): void
    {
        $this->assistantSaleFixture();
        $actor = User::factory()->create();
        $this->company->users()->attach($actor->id, ['is_owner' => false, 'status' => 'active']);
        app(CompanyContext::class)->setCompany($this->company, $actor);
        $this->actingAs($actor);
        $this->expectException(AuthorizationException::class);
        app(SaleQuote::class)->start($this->company, $actor, 'بعت للندى رزمتين ST-301، قبضت عشرة');
    }

    public function test_line_count_matches_protocol_one(): void
    {
        $parser = new PartialSaleText;
        foreach ([1, 2, 3, 4, 100] as $count) {
            $items = implode(', ', array_fill(0, $count, '1 ST-301'));
            $this->assertCount($count, $parser->parse("Sell $items to Al Nada Books, 1 cash received")['lines']);
            $this->assertCount($count, $parser->parse("بيع للندى {$items}، قبضت ١")['lines']);
        }
        $this->expectException(InvalidArgumentException::class);
        $parser->parse("Sell $items, 1 ST-301 to Al Nada Books, 1 cash received");
    }

    private function reject(string $text): void
    {
        try {
            app(SaleQuote::class)->start($this->company, $this->owner, $text);
            $this->fail("Unexpected quote for $text");
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
