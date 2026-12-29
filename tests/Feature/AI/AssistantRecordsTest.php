<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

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
        $new = $this->requestRecord('revise', $parent + $form)->assertOk()->assertJsonPath('terms.phone', '000600')
            ->assertJsonPath('revision', 2)->json();
        $this->requestRecord('confirm', $event)->assertConflict();
        $this->requestRecord('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->requestRecord('prepare', $form)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($review))->assertConflict();
        $next = $this->event($new);
        $this->travel(8)->minutes();
        $this->requestRecord('confirm', $next)->assertConflict();
        $this->requestRecord('cancel', $this->parentOf($new))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->requestRecord('status', $this->lookup($next))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseMissing('customers', ['code' => 'C-01']);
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
