<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\UpdateQuotationAction;
use App\Models\Quotation;
use App\Models\TaxRate;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantRecordsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['protocol_version' => 1, 'record_version' => 1];

    private const LIFECYCLE = 'X-Assistant-Record-Status';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true]);
    }

    /** @param array<string,mixed> $data */
    private function requestRecord(string $verb, array $data = []): TestResponse
    {
        return $this->api('records/'.$verb, self::VERSION + $data);
    }

    /** @return array<string,mixed> */
    private function proposal(string $action = 'customer.create'): array
    {
        $form = match ($action) {
            'customer.create' => ['name_ar' => null, 'name_en' => 'Rose Books', 'code' => 'C-01', 'phone' => '00501',
                'preferred_locale' => 'en', 'currency' => 'ILS'],
            'vendor.create' => ['name_ar' => 'ورّاق', 'name_en' => null, 'code' => 'v-01', 'phone' => null,
                'preferred_locale' => 'ar', 'currency' => 'ILS'],
            'product.create' => ['name_ar' => null, 'name_en' => 'Exercise book', 'sku' => 'BOOK-01', 'unit_code' => 'test-ream',
                'barcode' => '0001234', 'sale_price' => '3.00', 'track_expiry' => true],
            'sale.draft', 'quotation.draft' => ['customer' => 'Al Nada Books', 'document_locale' => 'en',
                'lines' => [['product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => null, 'tax_code' => null]]]
                + ($action === 'sale.draft' ? ['warehouse' => null, 'due_date' => null] : ['expiry_date' => null]),
        };

        return ['action' => $action, 'form' => $form, 'request_key' => (string) Str::uuid()];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private function parentOf(array $review): array
    {
        return ['request_key' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision']);
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private function event(array $review, ?string $id = null): array
    {
        $data = self::VERSION + $this->parentOf($review) + ['client_event_id' => $id ?? (string) Str::uuid()]
            + Arr::only($review, ['review_digest', 'action_ref']);

        return $data + ['payload_digest' => Json::computeDigest($data)];
    }

    /** @param array<string,mixed> $event
     * @return array<string,mixed> */
    private function lookup(array $event): array
    {
        return Arr::only($event, ['request_key', 'operation_ref', 'client_event_id', 'payload_digest']) + ['lookup_id' => (string) Str::uuid()];
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        $tables = ['posting_batches', 'posting_lines', 'stock_movements', 'customer_payments', 'assistant_charge_attempts'];

        return array_combine($tables, array_map(static fn (string $table) => DB::table($table)->count(), $tables));
    }

    #[TestWith(['customer.create', 'customers', 'C-01'])]
    #[TestWith(['vendor.create', 'vendors', 'V-01'])]
    #[TestWith(['product.create', 'products', 'BOOK-01'])]
    #[TestWith(['sale.draft', 'sales_invoices', null])]
    #[TestWith(['quotation.draft', 'quotations', null])]
    public function test_only_a_current_human_save_creates_one_record_and_recovery_survives_a_stop(string $action, string $table, ?string $number): void
    {
        $before = $this->counts();
        $initial = DB::table($table)->count();
        $sequences = DB::table('document_sequences')->orderBy('id')->get()->toJson();
        $this->requestRecord('capabilities')->assertOk()->assertHeader('X-Assistant-Shop-Date')
            ->assertJsonPath('kind', 'record_capabilities')->assertJsonFragment([$action]);
        $input = $this->proposal($action);
        $review = $this->requestRecord('prepare', $input)->assertOk()->assertJsonPath('kind', 'record_review')->json();
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $this->requestRecord('prepare', $input)->assertOk()->assertExactJson($review);
        $this->assertDatabaseCount($table, $initial);
        self::assertSame($sequences, DB::table('document_sequences')->orderBy('id')->get()->toJson());
        $event = $this->event($review);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->requestRecord('status', ['payload_digest' => 'sha256:'.str_repeat('0', 64)] + $this->lookup($event))
            ->assertOk()->assertJsonPath('state', 'unknown');
        $this->requestRecord('confirm', ['action_ref' => str_repeat('A', 43)] + $event)->assertConflict();
        $draft = str_ends_with($action, '.draft');
        $saved = $this->requestRecord('confirm', $event)->assertOk()->assertHeader(self::LIFECYCLE, $draft ? 'draft' : 'active')
            ->assertJsonPath('kind', 'record_result')->assertJsonPath('state', 'saved')->assertJsonPath('action', $action)
            ->assertJsonPath('company_id', $this->company->public_id)->assertJsonMissingPath('terms')->assertJsonMissingPath('action_ref')->json();
        foreach (['request_key', 'client_event_id', 'operation_ref', 'review_ref', 'revision', 'payload_digest', 'review_digest'] as $field) {
            self::assertSame($event[$field], $saved[$field]);
        }
        $record = DB::table($table)->where('company_id', $this->company->id)->where('public_id', $saved['record']['id'])->sole();
        if ($draft) {
            self::assertSame('draft', $record->status);
            self::assertSame('50.00', $review['terms']['total']);
            self::assertSame('50.000000', $record->grand_total_currency);
        }
        if ($action === 'quotation.draft') {
            self::assertNotEmpty($record->quotation_number);
            $number = $record->quotation_number;
        } else {
            self::assertSame($sequences, DB::table('document_sequences')->orderBy('id')->get()->toJson());
        }
        if ($action === 'product.create') {
            $this->assertDatabaseHas('product_barcodes', ['product_id' => $record->id, 'barcode' => '0001234']);
        }
        self::assertSame($number, $saved['record']['number']);
        $this->requestRecord('confirm', $this->event($review))->assertConflict();
        config(['assistant_platform.records_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->requestRecord('confirm', $event)->assertOk()->assertExactJson($saved);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertExactJson($saved);
        $this->requestRecord('cancel', $this->parentOf($review))->assertOk()->assertExactJson($saved);
        $this->requestRecord('status', ['request_key' => (string) Str::uuid()] + $this->lookup($event))->assertConflict();
        $this->assertDatabaseCount($table, $initial + 1);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        self::assertSame($before, $this->counts());
    }

    public function test_revising_requires_the_same_family_and_invalidates_the_old_event_across_every_profile(): void
    {
        $form = $this->proposal();
        $review = $this->requestRecord('prepare', $form)->assertOk()->json();
        $event = $this->event($review);
        $parent = $this->parentOf($review);
        $this->api('workflows/cancel', ['workflow_version' => 1] + $parent)->assertForbidden();
        $this->api('cancel', $parent)->assertForbidden();
        $this->requestRecord('revise', $parent + $this->proposal('vendor.create'))->assertConflict();
        $form['form']['phone'] = '000600';
        $edit = $parent + $form;
        $new = $this->requestRecord('revise', $edit)->assertOk()->assertJsonPath('terms.phone', '000600')
            ->assertJsonPath('revision', 2)->json();
        $this->requestRecord('confirm', $event)->assertConflict();
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->requestRecord('prepare', $form)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($review))->assertConflict();
        $next = $this->event($new);
        $this->travel(8)->minutes();
        $this->requestRecord('confirm', $next)->assertConflict();
        $this->requestRecord('revise', $edit)->assertOk()->assertExactJson($new);
        $this->requestRecord('confirm', $next)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($new))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->requestRecord('status', $this->lookup($next))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseMissing('customers', ['code' => 'C-01']);
    }

    public function test_the_workspace_renders_existing_detail_routes_and_recovery_controls(): void
    {
        $page = $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk()->assertSee('savedRecordUrl()', false)
            ->assertSee('recordInterrupted', false)->assertSee('recordPaused', false);
        self::assertTrue($page->viewData('assistantWorkspace')['records']);
        $page->assertSee('x-model="line.unit_price"', false)
            ->assertSee('x-bind:aria-describedby=', false);
        foreach (['customers', 'vendors', 'products', 'quotations', 'invoices'] as $section) {
            self::assertStringContainsString('RECORD_ID', route($section.'.show', 'RECORD_ID', false));
        }
    }

    public function test_web_record_creation_requires_a_code_and_hides_unavailable_manual_prices(): void
    {
        $this->company->languages()->where('locale', 'en')->update(['enabled' => false]);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.change_price');
        $page = $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertOk();
        self::assertFalse($page->viewData('assistantWorkspace')['canChangePrice']);
        $html = $page->getContent();
        self::assertSame(1, preg_match('/<input\b(?=[^>]*\bx-model="recordForm\.sku")(?=[^>]*\srequired\b)[^>]*>/u', $html));
        foreach (['preferred_locale', 'document_locale'] as $key) {
            self::assertSame(1, preg_match('/<select\b[^>]*x-model="recordForm\.'.$key.'"[^>]*>(.*?)<\/select>/s', $html, $selection));
            self::assertStringContainsString('value="ar"', $selection[1]);
            self::assertStringNotContainsString('value="en"', $selection[1]);
        }
        $page->assertDontSee('x-model="line.unit_price"', false);
    }

    public function test_a_later_catalogue_edit_does_not_rewrite_the_receipt_or_override_withdrawn_view_access(): void
    {
        $review = $this->requestRecord('prepare', $this->proposal())->assertOk()->json();
        $event = $this->event($review);
        $saved = $this->requestRecord('confirm', $event)->assertOk()->assertJsonPath('record.number', 'C-01')->json();
        $id = DB::table('customers')->where('company_id', $this->company->id)->where('public_id', $saved['record']['id'])->value('id');
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        app(CustomerCatalogService::class)->save($this->company, $this->owner, ['code' => 'C-02', 'name_en' => 'New Books'], $id);
        config(['assistant_platform.records_enabled' => false]);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertHeader(self::LIFECYCLE, 'changed')
            ->assertExactJson($saved)->assertDontSee('New Books');
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('customers.view');
        $this->requestRecord('status', $this->lookup($event))->assertForbidden()->assertDontSee($saved['record']['id']);
        $this->requestRecord('cancel', $this->parentOf($review))->assertForbidden()->assertDontSee('C-01');
        $this->requestRecord('confirm', $event)->assertForbidden()->assertDontSee('C-01');
        $this->assertDatabaseHas('customers', ['id' => $id, 'code' => 'C-02']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_only_existing_record_work_offers_a_recovery_route_to_a_catalogue_viewer(bool $created): void
    {
        if ($created) {
            $review = $this->requestRecord('prepare', $this->proposal())->assertOk()->json();
            $this->requestRecord('confirm', $this->event($review))->assertOk();
        }
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->syncPermissions(['customers.view']);
        config(['assistant_platform.enabled' => false, 'assistant_platform.records_enabled' => false]);
        auth()->forgetGuards();
        $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId)
            ->get('/assistant')->assertStatus($created ? 200 : 404);
    }

    public function test_an_expired_review_can_only_be_replaced_by_an_explicit_fresh_review(): void
    {
        $form = $this->proposal();
        $original = $this->requestRecord('prepare', $form)->assertOk()->json();
        $old = $this->event($original);
        $this->travel(8)->minutes();
        $this->requestRecord('confirm', $old)->assertConflict();
        $this->requestRecord('prepare', $form)->assertConflict();
        $change = $this->parentOf($original) + $form;
        $fresh = $this->requestRecord('revise', $change)->assertOk()->assertJsonPath('revision', 2)->json();
        $this->requestRecord('revise', $change)->assertOk()->assertExactJson($fresh);
        self::assertNotSame($original['action_ref'], $fresh['action_ref']);
        self::assertGreaterThan(now('UTC')->toIso8601ZuluString(), $fresh['expires_at']);
        $this->requestRecord('confirm', $old)->assertConflict();
        $this->requestRecord('status', $this->lookup($old))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseMissing('customers', ['code' => 'C-01']);
        $this->requestRecord('confirm', $this->event($fresh))->assertOk();
    }

    public function test_product_approval_keeps_the_reviewed_language_if_display_locale_changes(): void
    {
        $this->owner->forceFill(['locale' => 'ar'])->save();
        $review = $this->requestRecord('prepare', $this->proposal('product.create'))
            ->assertOk()->assertJsonPath('terms.unit.label', 'رزمة')->json();
        $this->owner->forceFill(['locale' => 'en'])->save();
        $this->requestRecord('confirm', $this->event($review))->assertOk()->assertHeader(self::LIFECYCLE, 'active');
        $this->assertDatabaseHas('products', ['sku' => 'BOOK-01']);
    }

    public function test_a_long_multilingual_draft_can_be_saved_and_recovered_without_truncating_the_evidence(): void
    {
        $long = str_repeat('𠮷', 198);
        $unit = str_repeat('𠮷', 31).'U';
        $tax = str_repeat('𠮷', 31).'T';
        $this->warehouse->update(['name_en' => $long.' W']);
        $this->customer->update(['name_en' => $long.' C']);
        $this->products[0]->update(['name_en' => $long.' P']);
        DB::table('units')->where('id', $this->products[0]->base_unit_id)
            ->update(['code' => $unit, 'name_en' => str_repeat('𠮷', 100)]);
        TaxRate::create(['company_id' => $this->company->id, 'code' => $tax, 'name_ar' => 'ضريبة',
            'calculation' => 'exclusive', 'active' => true, 'rate' => '16']);
        $request = $this->proposal('sale.draft');
        $request['form']['warehouse'] = $long.' W';
        $request['form']['customer'] = $long.' C';
        $request['form']['lines'] = array_fill(0, 12, [
            'product' => $long.' P', 'unit_code' => $unit, 'tax_code' => $tax, 'quantity' => '12000', 'unit_price' => null,
        ]);
        $before = $this->counts();
        $review = $this->requestRecord('prepare', $request)->assertOk()->assertJsonPath('terms.total', '4176000.00')->json();
        $event = $this->event($review);
        $result = $this->requestRecord('confirm', $event)->assertOk()->assertHeader(self::LIFECYCLE, 'draft')->json();
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertHeader(self::LIFECYCLE, 'draft')->assertExactJson($result);
        $this->assertDatabaseCount('sales_invoices', 2);
        self::assertSame($before, $this->counts());
        $receipt = DB::table('assistant_operations')->where('operation_ref', $event['operation_ref'])->value('sealed_receipt');
        self::assertGreaterThan(65535, strlen($receipt));
    }

    #[TestWith(['quotation.draft', 'name_ar'])]
    #[TestWith(['sale.draft', 'name_en'])]
    public function test_a_unit_beyond_the_snapshot_capacity_cannot_reach_approval(string $action, string $field): void
    {
        DB::table('units')->where('id', $this->products[0]->base_unit_id)->update([$field => str_repeat('𠮷', 128)]);
        $this->requestRecord('prepare', $this->proposal($action))->assertStatus(422)->assertJsonPath('code', 'CANNOT_PREPARE');
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_product_without_a_mobile_catalogue_sku_cannot_reach_approval(): void
    {
        $request = $this->proposal('product.create');
        $request['form']['sku'] = null;
        $this->requestRecord('prepare', $request)->assertStatus(422)->assertJsonPath('code', 'CANNOT_PREPARE');
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    #[TestWith(['sale.draft'])]
    #[TestWith(['quotation.draft'])]
    public function test_an_oversized_catalogue_sku_is_not_a_valid_draft_snapshot(string $action): void
    {
        $this->products[0]->update(['sku' => str_repeat('X', 65)]);
        $request = $this->proposal($action);
        $request['form']['lines'][0]['product'] = 'A4 paper';
        $this->requestRecord('prepare', $request)->assertStatus(422)->assertJsonPath('code', 'CANNOT_PREPARE');
        $this->assertDatabaseCount('assistant_operations', 0);
    }

    public function test_tax_code_cannot_be_reassigned_by_revising_a_quantity(): void
    {
        $data = ['company_id' => $this->company->id, 'code' => 'VAT16', 'name_ar' => 'ضريبة',
            'calculation' => 'exclusive', 'active' => true, 'rate' => '16'];
        $first = TaxRate::create($data);
        $request = $this->proposal('sale.draft');
        $request['form']['lines'][0]['tax_code'] = 'VAT16';
        $review = $this->requestRecord('prepare', $request)->assertOk()->json();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        DB::table('tax_rates')->where('id', $first->id)->update(['code' => 'VAT-OLD']);
        TaxRate::create($data);
        $request['form']['lines'][0]['quantity'] = '4';
        $this->requestRecord('revise', $this->parentOf($review) + $request)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($review))->assertOk();
    }

    public function test_draft_recovery_compares_saved_conversion_even_if_the_total_is_the_same(): void
    {
        $catalogue = app(ProductCatalogService::class);
        $product = $catalogue->createProduct($this->company, ['name_en' => 'Markers', 'sku' => 'MK',
            'base_unit_id' => $this->products[1]->base_unit_id, 'product_type' => 'stock',
            'track_stock' => true, 'active' => true], $this->owner->id);
        $unitId = $this->products[2]->base_unit_id;
        $mapping = $catalogue->addOrUpdateAlternateUnit($product, $unitId, '5', false, false);
        $request = $this->proposal('quotation.draft');
        $request['form']['lines'][0] = ['product' => 'MK', 'unit_code' => 'test-box', 'quantity' => '2', 'unit_price' => '33.00', 'tax_code' => null];
        $review = $this->requestRecord('prepare', $request)->assertOk()->json();
        $event = $this->event($review);
        $result = $this->requestRecord('confirm', $event)->assertOk()->assertHeader(self::LIFECYCLE, 'draft')->json();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $document = Quotation::where('public_id', $result['record']['id'])->sole();
        $catalogue->addOrUpdateAlternateUnit($product, $unitId, '6', false, false);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertHeader(self::LIFECYCLE, 'draft');
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $updated = app(UpdateQuotationAction::class)->execute($document, $this->owner, ['lines' => [[
            'product_id' => $product->id, 'product_unit_id' => $mapping->id, 'item_description' => 'Markers',
            'quantity' => '2', 'unit_price' => '33.00',
        ]]]);
        self::assertSame('12.000000', $updated->lines->sole()->quantity_base);
        self::assertSame($document->grand_total_currency, $updated->grand_total_currency);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertHeader(self::LIFECYCLE, 'changed')->assertExactJson($result);
    }

    public function test_unchanged_customer_reference_cannot_be_reassigned_by_editing_the_quantity(): void
    {
        $form = $this->proposal('quotation.draft');
        $review = $this->requestRecord('prepare', $form)->assertOk()->json();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->customer->update(['name_en' => 'Old address']);
        app(CustomerCatalogService::class)->save($this->company, $this->owner, ['name_en' => 'Al Nada Books', 'name_ar' => 'أخرى']);
        $form['form']['lines'][0]['quantity'] = '3';
        $this->requestRecord('revise', $this->parentOf($review) + $form)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($review))->assertOk();
        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_unavailable_budget_changed_catalogue_and_missing_permissions_block_saves(): void
    {
        config(['assistant_platform.records_enabled' => false]);
        $this->requestRecord('capabilities')->assertNotFound();
        config(['assistant_platform.records_enabled' => true]);
        $review = $this->requestRecord('prepare', $this->proposal('sale.draft'))->assertOk()->json();
        $event = $this->event($review);
        DB::table('assistant_platform')->update(['enabled' => false]);
        $this->requestRecord('confirm', $event)->assertStatus(503);
        DB::table('assistant_platform')->update(['enabled' => true]);
        $this->products[0]->update(['default_sale_price_base' => '27']);
        $this->requestRecord('confirm', $event)->assertConflict();
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.invoice.create');
        $this->requestRecord('confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_failure_recording_the_result_restores_quotation_number_and_all_rows(): void
    {
        $review = $this->requestRecord('prepare', $this->proposal('quotation.draft'))->assertOk()->json();
        $event = $this->event($review);
        $before = DB::table('document_sequences')->orderBy('id')->get()->toJson();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->requestRecord('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($before, DB::table('document_sequences')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('quotations', 0);
        $this->assertDatabaseCount('quotation_lines', 0);
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'known_absent');
    }
}
