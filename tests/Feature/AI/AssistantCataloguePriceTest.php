<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Company\CreateCompanyAction;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\Insights\CataloguePrice;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AssistantCataloguePriceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Product $paper;

    private CataloguePrice $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'المتجر']);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->paper = app(ProductCatalogService::class)->createProduct($this->company, [
            'sku' => 'P-01', 'name_ar' => 'الورق', 'name_en' => 'Paper',
            'base_unit_id' => Unit::where('code', 'piece')->sole()->id,
            'default_sale_price_base' => '12.345000', 'default_purchase_cost_base' => '8.123456',
        ], $this->owner->id);
        $this->reader = app(CataloguePrice::class);
    }

    public function test_exact_bilingual_lookups_are_read_only_and_exclude_costs(): void
    {
        $this->freezeTime();
        $this->company->base_currency_code = 'USD';
        DB::enableQueryLog();
        foreach (['ar' => 'طلّعلي سعر الورق من غير فاتورة', 'en' => 'Show me the price of Paper without an invoice'] as $locale => $text) {
            app()->setLocale($locale);
            $answer = $this->reader->answer($this->company, $this->owner, $text);
            self::assertNotNull($answer);
            self::assertSame('catalogue.sale-price', $answer['metric']);
            self::assertSame(now('UTC')->toIso8601ZuluString(), $answer['as_of']);
            self::assertSame($locale === 'ar' ? 'الورق' : 'Paper', $answer['rows'][0]['value']);
            self::assertCount(3, $answer['rows']);
            self::assertSame(['label' => __('assistant_price.price'), 'value' => '12.35', 'currency' => 'ILS'], $answer['rows'][2]);
            self::assertStringNotContainsString('8.123456', json_encode($answer, JSON_THROW_ON_ERROR));
        }
        foreach (DB::getQueryLog() as $query) {
            self::assertMatchesRegularExpression('/^(?:\(\s*)?select\b/i', trim($query['query']));
        }
    }

    public function test_conversion_unit_override_zero_and_missing_are_distinct(): void
    {
        app()->setLocale('en');
        $unit = Unit::create(['code' => 'pack12', 'name_ar' => 'رزمة', 'name_en' => 'Pack', 'active' => true]);
        $pack = app(ProductCatalogService::class)->addOrUpdateAlternateUnit($this->paper, $unit->id, '12', true, false);
        $read = fn () => $this->reader->answer($this->company, $this->owner, 'What is the sale price of P-01?');
        $answer = $read();
        self::assertSame('Pack', $answer['rows'][1]['value']);
        self::assertSame('148.14', $answer['rows'][2]['value']);
        $pack->update(['default_sale_price_base' => '0']);
        self::assertSame('0.00', $read()['rows'][2]['value']);
        $pack->update(['default_sale_price_base' => null]);
        $this->paper->update(['default_sale_price_base' => null]);
        self::assertSame(['label' => __('assistant_price.price'), 'value' => 'No sale price set', 'currency' => null], $read()['rows'][2]);
    }

    public function test_unknown_ambiguous_and_unsupported_attempts_never_fall_through(): void
    {
        self::assertNull($this->reader->answer($this->company, $this->owner, 'Sell 2 Paper'));
        self::assertFalse(CataloguePrice::recognizes('Use the last ream price for Al Nada Books'));
        foreach (['Price of Pap', 'Show me the last price of Paper', 'سعر شراء الورق', 'Price of Paper and sell two', 'Price of P-01 in USD'] as $text) {
            $this->reject($text);
        }
        app(ProductCatalogService::class)->createProduct($this->company, [
            'sku' => 'P-02', 'name_en' => 'Paper', 'base_unit_id' => $this->paper->base_unit_id,
        ], $this->owner->id);
        $this->reject('Price of Paper');
    }

    public function test_inactive_or_multiple_defaults_never_fall_back_to_base(): void
    {
        $unit = Unit::create(['code' => 'pack12', 'name_ar' => 'رزمة', 'active' => true]);
        $pack = app(ProductCatalogService::class)->addOrUpdateAlternateUnit($this->paper, $unit->id, '12', true, false);
        $unit->update(['active' => false]);
        $this->reject('Price of Paper');
        $unit->update(['active' => true]);
        $pack->update(['active' => false]);
        $this->reject('Price of Paper');
        $pack->update(['active' => true]);
        $this->paper->productUnits()->where('is_base', true)->update(['is_default_sale' => true]);
        $this->reject('Price of Paper');
    }

    public function test_policy_and_assistant_grants_are_rechecked_after_discovery(): void
    {
        self::assertTrue($this->reader->available($this->company, $this->owner));
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo(['inventory.stock.view', 'inventory.product.manage']);
        self::assertFalse($this->reader->available($this->company, $this->owner));
        $role->givePermissionTo('inventory.product.manage');
        self::assertTrue($this->reader->available($this->company, $this->owner));
        $role->revokePermissionTo('ai.assistant.use');
        self::assertFalse($this->reader->available($this->company, $this->owner));
        $this->expectException(AuthorizationException::class);
        $this->reader->answer($this->company, $this->owner, 'Price of Paper');
    }

    public function test_another_company_cannot_read_the_active_catalogue(): void
    {
        app(CompanyContext::class)->clear();
        $other = app(CreateCompanyAction::class)->execute(User::factory()->create(), ['name_ar' => 'متجر آخر']);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        self::assertFalse($this->reader->available($other, $this->owner));
        $this->expectException(AuthorizationException::class);
        $this->reader->answer($other, $this->owner, 'Price of Paper');
    }

    private function reject(string $text): void
    {
        self::assertTrue(CataloguePrice::recognizes($text));
        try {
            $this->reader->answer($this->company, $this->owner, $text);
            self::fail('Expected a refused catalogue lookup.');
        } catch (AssistantUnavailable $exception) {
            self::assertContains($exception->reason, ['question_invalid', 'entity_missing', 'entity_ambiguous']);
        }
    }
}
