<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Inventory\PostOpeningStockAction;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\AiCompanyPolicy;
use App\Models\ProductBarcode;
use App\Models\Warehouse;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantStockLookupTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_price_words_in_report_names_preserve_report_access_and_never_start_sales(bool $enabled): void
    {
        $this->freezeTime();
        $this->startWebAssistant();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        config(['assistant_platform.profiles_enabled' => true, 'assistant_platform.catalogue_prices_enabled' => $enabled,
            'ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true]);
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update([
            'settings' => ['questions' => ['enabled' => true, 'allowed_reports' => ['inventory.stock', 'sales.last-invoice']]],
        ]);
        $this->products[0]->update(['name_en' => 'Price Tags', 'name_ar' => 'بطاقات السعر']);
        $this->customer->update(['name_en' => 'Price Brothers', 'name_ar' => 'دار السعر']);
        $ask = fn (string $text) => $this->api('profiles/ask', [
            'profile_version' => 1, 'request_key' => (string) Str::uuid(), 'text' => $text,
        ], $enabled ? ['X-Assistant-Catalogue-Price' => '1'] : []);

        foreach (['How much stock of Price Tags?', 'شو مخزون بطاقات السعر؟'] as $text) {
            $rows = $ask($text)->assertOk()->assertJsonPath('metric', 'inventory.stock')->json('rows');
            self::assertContains('44 test-ream', array_column($rows, 'value'));
        }
        foreach (['Show last invoice for Price Brothers', 'شو آخر فاتورة للزبون دار السعر؟'] as $text) {
            $rows = $ask($text)->assertOk()->assertJsonPath('metric', 'sales.last-invoice')->json('rows');
            self::assertContains($this->priorInvoice->invoice_number, array_column($rows, 'value'));
        }
        foreach (['Show me the last price of Price Tags', 'شو تكلفة بطاقات السعر؟'] as $text) {
            $ask($text)->assertForbidden()->assertJsonMissingPath('rows');
        }

        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo(['inventory.stock.view', 'sales.invoice.view']);
        $ask('How much stock of Price Tags?')->assertForbidden()->assertJsonMissingPath('rows');
        $ask('شو آخر فاتورة للزبون دار السعر؟')->assertForbidden()->assertJsonMissingPath('rows');
        $this->assertDatabaseCount('assistant_operations', 0);
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_typed_stock_lookup_preserves_barcode_zeros_filters_warehouses_and_rechecks_access_on_replay(): void
    {
        $this->freezeTime();
        $this->startWebAssistant();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        config(['assistant_platform.profiles_enabled' => true, 'ai_assistant.enabled' => true, 'ai_assistant.questions.enabled' => true]);
        AiCompanyPolicy::where('company_id', $this->company->id)->sole()->update([
            'settings' => ['questions' => ['enabled' => true, 'allowed_reports' => ['inventory.stock']]],
        ]);

        [$paper, $notebook] = $this->products;
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $paper->id, 'barcode' => '0034']);
        ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $notebook->id, 'barcode' => '34']);
        $shop = Warehouse::create(['company_id' => $this->company->id, 'code' => 'SHOP',
            'name_ar' => 'المستودع الثاني', 'name_en' => 'Second Warehouse', 'active' => true, 'created_by' => $this->owner->id]);
        app(PostOpeningStockAction::class)->execute(company: $this->company, product: $paper,
            warehouse: $shop, quantity: Quantity::of(7), unitCostBase: '4', user: $this->owner,
            idempotencyKey: (string) Str::ulid(), unitId: $paper->base_unit_id);

        $ask = ['profile_version' => 1, 'request_key' => (string) Str::uuid(), 'text' => 'شو عندي من ٠٠٣٤؟'];
        $all = $this->api('profiles/ask', $ask)->assertOk()->assertJsonPath('kind', 'insight')
            ->assertJsonPath('metric', 'inventory.stock')->json('rows');
        $values = array_column($all, 'value');
        self::assertContains('51 test-ream', $values);
        self::assertContains('204.00', $values);
        self::assertStringNotContainsString('test-notebook', implode("\n", $values));

        $short = $this->api('profiles/ask', ['profile_version' => 1, 'request_key' => (string) Str::uuid(),
            'text' => 'شو عندي من ٣٤؟'])->assertOk()->assertJsonPath('metric', 'inventory.stock')->json('rows');
        self::assertContains('50 test-notebook', array_column($short, 'value'));
        self::assertNotContains('51 test-ream', array_column($short, 'value'));

        $main = $this->api('profiles/ask', ['profile_version' => 1, 'request_key' => (string) Str::uuid(),
            'text' => 'شو عندي من ٠٠٣٤ في المستودع الرئيسي؟'])->assertOk()->assertJsonPath('metric', 'inventory.stock')->json('rows');
        self::assertContains('44 test-ream', array_column($main, 'value'));
        self::assertContains('176.00', array_column($main, 'value'));

        $filtered = $this->api('profiles/ask', ['profile_version' => 1, 'request_key' => (string) Str::uuid(),
            'text' => 'شو عندي من ٠٠٣٤ في المستودع الثاني؟'])->assertOk()->assertJsonPath('metric', 'inventory.stock')->json('rows');
        self::assertContains('7 test-ream', array_column($filtered, 'value'));
        self::assertNotContains('44 test-ream', array_column($filtered, 'value'));
        self::assertContains('28.00', array_column($filtered, 'value'));

        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.stock.view');
        $this->api('profiles/ask', $ask)->assertForbidden()->assertJsonMissingPath('rows')->assertDontSee('test-ream');
    }
}
