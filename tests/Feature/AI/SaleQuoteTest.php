<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Application\AI\Sales\SaleQuote;
use App\Application\AI\Sales\StaleQuote;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;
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
            $this->assertSame(['unit_price', 'source', 'total', 'due'], $revised['changes']);
            $this->assertSame(array_column($quote['terms']['lines'], 'line_ref'), array_column($revised['terms']['lines'], 'line_ref'));
            $this->assertSame('168.00', $revised['terms']['total']);
            $this->assertSame('68.00', $revised['terms']['due']);
            $service->recheck($this->company, $this->owner, $revised);
        }
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_distinct_units_use_one_locked_snapshot_and_are_refreshed_on_the_next_quote(): void
    {
        $this->assistantSaleFixture();
        $service = app(UnitConversionService::class);
        $lines = [];
        foreach ($this->products as $product) {
            $lines[] = ['product' => $product->id, 'unit' => $product->base_unit_id, 'quantity' => Quantity::of('1')];
        }
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $selections = $service->resolveQuoteUnits($this->company->id, $lines);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(3, $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('for update', strtolower($query['query']));
        }
        foreach ($lines as $i => $line) {
            $this->assertSame($line['product'], $selections[$i]->product->id);
            $this->assertSame($line['unit'], $selections[$i]->unit->id);
        }
        $selections[1]->update(['is_default_sale' => false]);
        $this->expectException(InvalidArgumentException::class);
        $service->resolveQuoteUnits($this->company->id, $lines);
    }

    public function test_alternate_and_default_mappings_share_the_locked_declared_base_constraints(): void
    {
        $this->assistantSaleFixture();
        $product = $this->products[0];
        $base = ProductUnit::where('product_id', $product->id)->sole();
        $base->update(['is_default_sale' => false]);
        $base->unit->update(['allows_fraction' => true, 'decimal_places' => 2]);
        $lines = [];
        foreach (['pair', 'bundle'] as $name) {
            $unit = Unit::create(['company_id' => $this->company->id, 'code' => $name, 'name_en' => $name,
                'name_ar' => $name, 'allows_fraction' => true, 'decimal_places' => 2, 'active' => true]);
            ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id,
                'unit_id' => $unit->id, 'is_default_sale' => $name === 'pair', 'conversion_to_base' => $name === 'pair' ? '2' : '3']);
            $lines[] = ['product' => $product->id, 'unit' => $unit->id, 'quantity' => Quantity::of('0.5')];
        }
        $service = app(UnitConversionService::class);
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $resolved = $service->resolveQuoteUnits($this->company->id, $lines);
            $this->assertCount(3, DB::getQueryLog());
            $this->assertSame(array_column($lines, 'unit'), array_column($resolved, 'unit_id'));
        } finally {
            DB::disableQueryLog();
        }
        $base->unit->update(['allows_fraction' => false, 'decimal_places' => 0]);
        $this->expectException(InvalidQuantityException::class);
        $service->resolveQuoteUnits($this->company->id, $lines);
    }

    public function test_repeated_unit_still_rejects_a_fraction_on_the_second_line(): void
    {
        $this->assistantSaleFixture();
        $this->expectException(InvalidQuantityException::class);
        app(SaleQuote::class)->start($this->company, $this->owner,
            'Sell 1 reams ST-301, 1.5 reams ST-301 to Al Nada Books, ILS 1 cash received');
    }

    public function test_repeated_units_reuse_locked_reads_but_keep_independent_choices_and_recheck_history(): void
    {
        $this->assistantSaleFixture();
        $service = app(SaleQuote::class);
        $text = 'Sell 1 reams ST-301, 2 reams ST-301 to Al Nada Books, ILS 1 cash received';
        $quote = $service->start($this->company, $this->owner, $text);
        [$first, $second] = $quote['terms']['lines'];
        $this->assertNotSame($first['line_ref'], $second['line_ref']);
        $this->assertNotSame($first['offer']['choice_ref'], $second['offer']['choice_ref']);
        $this->assertSame($first['offer']['source'], $second['offer']['source']);
        $revised = $service->revise($this->company, $this->owner, $quote, ['kind' => 'choose', 'choice_ref' => $second['offer']['choice_ref']]);
        $this->assertSame('catalogue', $revised['terms']['lines'][0]['basis']['kind']);
        $this->assertSame('selected_prior', $revised['terms']['lines'][1]['basis']['kind']);
        $this->products[0]->update(['default_sale_price_base' => '26']);
        $this->expectException(StaleQuote::class);
        $service->recheck($this->company, $this->owner, $revised);
    }

    public function test_prior_excludes_a_different_unit_currency_and_void_and_becomes_stale_after_a_new_sale(): void
    {
        $this->assistantSaleFixture();
        $product = $this->products[0];
        $carton = Unit::create(['company_id' => $this->company->id, 'code' => 'test-carton', 'name_ar' => 'كرتونة', 'name_en' => 'Carton', 'active' => true]);
        $large = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id, 'unit_id' => $carton->id,
            'conversion_to_base' => '4', 'active' => true]);
        $line = ['product_id' => $product->id, 'item_description' => 'A4 paper', 'quantity' => '1', 'unit_price' => '20'];
        $header = ['warehouse_id' => $this->warehouse->id, 'issue_date' => now($this->company->timezone)->subDay()->toDateString()];
        $this->invoice('20', '1', 'ILS', $header + ['lines' => [['product_unit_id' => $large->id] + $line]]);
        $this->invoice('20', '3.5', 'USD', $header + ['lines' => [$line]]);
        $void = $this->invoice('20', '1', 'ILS', $header + ['lines' => [$line]]);
        app(VoidSalesInvoiceAction::class)->execute($void, $this->owner, 'Synthetic correction');
        $service = app(SaleQuote::class);
        $quote = $service->start($this->company, $this->owner, self::SALE_EN);
        $offer = $quote['terms']['lines'][0]['offer'];
        $this->assertSame($this->priorInvoice->public_id, $offer['source']['source_invoice_id']);
        $selected = $service->revise($this->company, $this->owner, $quote, ['kind' => 'choose', 'choice_ref' => $offer['choice_ref']]);
        $this->invoice('20', '1', 'ILS', $header + ['lines' => [$line]]);
        $fresh = $service->revise($this->company, $this->owner, $selected, ['kind' => 'refresh']);
        $this->assertSame('catalogue', $fresh['terms']['lines'][0]['basis']['kind']);
        $this->assertSame('20.00', $fresh['terms']['lines'][0]['offer']['source']['unit_price']);
        $this->assertSame('172.00', $fresh['terms']['total']);
        $this->expectException(StaleQuote::class);
        $service->recheck($this->company, $this->owner, $selected);
    }

    public function test_an_automatic_drawer_is_not_an_explicit_choice_when_another_drawer_opens(): void
    {
        $this->assistantSaleFixture();
        $service = app(SaleQuote::class);
        $original = $service->start($this->company, $this->owner, self::SALE_EN);
        $this->assertSame($this->cash->public_id, $original['terms']['cash_account']['id']);
        app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'cash', 'name_ar' => 'الصندوق الثاني', 'name_en' => 'Second drawer', 'currency_code' => 'ILS',
        ]);
        try {
            $service->recheck($this->company, $this->owner, $original);
            $this->fail('The automatic drawer is now ambiguous.');
        } catch (StaleQuote) {
            $choice = $service->revise($this->company, $this->owner, $original, ['kind' => 'refresh']);
            $this->assertSame('cash_account', $choice['choice']['field']);
            $this->assertCount(2, $choice['choice']['options']);
            $picked = $service->revise($this->company, $this->owner, $choice, [
                'kind' => 'choose', 'choice_ref' => $choice['choice']['options'][0]['choice_ref'],
            ]);
            $service->recheck($this->company, $this->owner, $picked);
            $this->assertArrayHasKey('terms', $picked);
        }
    }

    public function test_ambiguous_cash_requires_a_fresh_choice_even_on_refresh(): void
    {
        $this->assistantSaleFixture();
        $second = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
            'account_type' => 'cash', 'name_ar' => 'الصندوق الثاني', 'name_en' => 'Second drawer', 'currency_code' => 'ILS',
        ]);
        $service = app(SaleQuote::class);
        $choice = $service->start($this->company, $this->owner, self::SALE_EN);
        $this->assertSame('cash_account', $choice['choice']['field']);
        $this->assertCount(2, $choice['choice']['options']);
        $second->update(['is_active' => false]);
        $fresh = $service->revise($this->company, $this->owner, $choice, ['kind' => 'refresh']);
        $this->assertCount(1, $fresh['choice']['options']);
        $quote = $service->revise($this->company, $this->owner, $fresh, ['kind' => 'choose', 'choice_ref' => $fresh['choice']['options'][0]['choice_ref']]);
        $this->assertSame($this->cash->public_id, $quote['terms']['cash_account']['id']);
        $this->expectException(InvalidArgumentException::class);
        $service->revise($this->company, $this->owner, $fresh, ['kind' => 'choose', 'choice_ref' => $choice['choice']['options'][0]['choice_ref']]);
    }

    public function test_exact_edits_preserve_the_line_and_reject_changed_catalogue_on_recheck(): void
    {
        $this->assistantSaleFixture();
        $service = app(SaleQuote::class);
        $quote = $service->start($this->company, $this->owner, self::SALE_AR);
        $ref = $quote['terms']['lines'][0]['line_ref'];
        $quote = $service->revise($this->company, $this->owner, $quote, ['kind' => 'set_unit_price', 'line_ref' => $ref, 'unit_price' => '24.00']);
        $quote = $service->revise($this->company, $this->owner, $quote, ['kind' => 'set_cash_received', 'cash_received' => '80.50']);
        $this->assertSame('87.50', $quote['terms']['due']);
        $quote = $service->revise($this->company, $this->owner, $quote, ['kind' => 'set_quantity', 'quantity' => '5', 'line_ref' => $ref]);
        $this->assertSame('111.50', $quote['terms']['due']);
        $this->assertSame($ref, $quote['terms']['lines'][0]['line_ref']);
        $this->assertSame('manual', $quote['terms']['lines'][0]['basis']['kind']);
        $this->products[0]->update(['default_sale_price_base' => '26']);
        $this->expectException(StaleQuote::class);
        $service->recheck($this->company, $this->owner, $quote);
    }

    public function test_clerk_without_price_grant_cannot_select_or_enter_a_price(): void
    {
        $this->assistantSaleFixture();
        $actor = User::factory()->create();
        $this->company->users()->attach($actor->id, ['is_owner' => false, 'status' => 'active']);
        app(CompanyContext::class)->setCompany($this->company, $actor);
        $this->actingAs($actor);
        $role = Role::create(['name' => 'Quote clerk', 'guard_name' => 'web', 'company_id' => $this->company->id]);
        $role->givePermissionTo(['sales.invoice.view', 'sales.invoice.create', 'sales.invoice.post', 'money.receipt.create', 'money.receipt.allocate', 'reports.sales.view']);
        $actor->assignRole($role);
        $service = app(SaleQuote::class);
        $quote = $service->start($this->company, $actor, self::SALE_EN);
        $this->assertArrayNotHasKey('offer', $quote['terms']['lines'][0]);
        $this->expectException(AuthorizationException::class);
        $service->revise($this->company, $actor, $quote, ['kind' => 'set_unit_price', 'unit_price' => '24.00', 'line_ref' => $quote['terms']['lines'][0]['line_ref']]);
    }

    public function test_invalid_payment_stock_or_unrecognized_instructions_cannot_produce_a_review(): void
    {
        $this->assistantSaleFixture();
        foreach ([self::SALE_AR.' لا، خلّيها عالحساب', str_replace('100', '172', self::SALE_EN),
            str_replace('4 reams', '45 reams', self::SALE_EN), str_replace('100', '100.001', self::SALE_EN)] as $text) {
            try {
                app(SaleQuote::class)->start($this->company, $this->owner, $text);
                $this->fail('Invalid payment, stock or instructions accepted.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('sales_invoices', 1);
            }
        }
    }
}
