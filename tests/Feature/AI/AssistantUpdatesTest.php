<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateQuotationAction;
use App\Models\Quotation;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantUpdatesTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const V = ['protocol_version' => 1, 'update_version' => 1];

    private const STATUS = 'X-Assistant-Record-Status';

    private Quotation $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.updates_enabled' => true]);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->source = $this->accepted();
    }

    private function accepted(): Quotation
    {
        $day = now($this->company->timezone);
        $quote = app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'issue_date' => $day->toDateString(), 'expiry_date' => $day->copy()->addDays(3)->toDateString(),
            'document_locale' => 'en', 'include_product_images' => false,
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper',
                'quantity' => '2', 'unit_price' => '25.00']],
        ]);
        AssistantPlatformFixture::acceptQuotation($this->company, $this->owner, $quote->public_id);

        return $quote->refresh();
    }

    /** @param array<string,mixed> $data */
    private function callUpdate(string $verb, array $data = []): TestResponse
    {
        $response = $this->api('updates/'.$verb, self::V + $data);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);

        return $response;
    }

    /** @return array<string,mixed> */
    private function proposal(?string $warehouse = null): array
    {
        return ['action' => 'quotation.convert', 'request_key' => (string) Str::uuid(),
            'form' => ['quotation_number' => $this->source->quotation_number, 'warehouse' => $warehouse]];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private static function parentOf(array $review): array
    {
        return Arr::only($review, ['operation_ref', 'review_ref', 'revision']) + ['request_key' => (string) Str::uuid()];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed> */
    private static function approval(array $review): array
    {
        $input = self::V + self::parentOf($review) + Arr::only($review, ['review_digest', 'action_ref'])
            + ['client_event_id' => (string) Str::uuid()];

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @param array<string,mixed> $event
     * @return array<string,mixed> */
    private function lookup(array $event): array
    {
        return Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest'])
            + ['lookup_id' => (string) Str::uuid()];
    }

    private function economicState(): string
    {
        $snapshot = [];
        foreach (['posting_batches', 'posting_lines', 'stock_movements', 'inventory_balances',
            'inventory_cost_states', 'document_sequences', 'customer_payments', 'customer_payment_allocations'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }

        return hash('sha256', serialize($snapshot));
    }

    public function test_updates_require_distinct_authority_but_a_stopped_review_can_be_cancelled(): void
    {
        $review = $this->callUpdate('prepare', $this->proposal())->assertOk()->json();
        config(['assistant_platform.updates_enabled' => false]);
        $this->callUpdate('capabilities')->assertNotFound();
        $this->callUpdate('prepare', $this->proposal())->assertNotFound();
        $this->api('records/capabilities', ['record_version' => 1])->assertOk();
        $event = self::approval($review);
        $this->callUpdate('confirm', $event)->assertNotFound();
        $this->callUpdate('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->callUpdate('cancel', self::parentOf($review))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_conversion_uses_exact_accepted_terms_and_reconciles_one_unposted_invoice_during_a_pause(): void
    {
        $before = $this->economicState();
        $this->products[0]->update(['default_sale_price_base' => '42']);
        $this->callUpdate('capabilities')->assertOk()->assertJsonPath('actions', ['quotation.convert', 'customer.edit', 'vendor.edit']);
        $this->api('records/capabilities', ['record_version' => 1])->assertOk()->assertJsonMissing(['quotation.convert']);
        $review = $this->callUpdate('prepare', $this->proposal())->assertOk()
            ->assertJsonPath('terms.total', '50.00')->assertJsonPath('terms.lines.0.basis', 'quotation')
            ->assertJsonPath('terms.source.id', $this->source->public_id)->assertJsonMissingPath('record_version')->json();
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseHas('quotations', ['id' => $this->source->id, 'status' => 'accepted', 'converted_to_invoice_id' => null]);
        $priorEvent = self::approval($review);
        $edit = self::parentOf($review) + $this->proposal('WH-SECOND');
        $next = $this->callUpdate('revise', $edit)->assertOk()->assertJsonPath('revision', 2)->json();
        $this->callUpdate('revise', $edit)->assertOk()->assertExactJson($next);
        $this->callUpdate('confirm', $priorEvent)->assertConflict();
        $this->callUpdate('status', $this->lookup($priorEvent))->assertOk()->assertJsonPath('state', 'cancelled');
        $event = self::approval($next);
        $this->callUpdate('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'known_absent');
        $this->api('records/status', ['record_version' => 1] + $this->lookup($event))->assertForbidden();
        $this->api('records/cancel', ['record_version' => 1] + self::parentOf($next))->assertForbidden();
        $this->assertSame($before, $this->economicState());
        $result = $this->callUpdate('confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft')
            ->assertJsonPath('record.number', null)->assertJsonMissingPath('terms')->json();
        self::assertNotSame($this->source->public_id, $result['record']['id']);
        $invoice = DB::table('sales_invoices')->where('public_id', $result['record']['id'])->sole();
        self::assertSame($this->source->id, $invoice->quotation_id);
        self::assertSame('draft', $invoice->status);
        self::assertNull($invoice->invoice_number);
        $this->assertDatabaseHas('warehouses', ['id' => $invoice->warehouse_id, 'company_id' => $this->company->id, 'code' => 'WH-SECOND']);
        self::assertNull($invoice->posting_batch_id);
        $this->assertDatabaseHas('quotations', ['id' => $this->source->id, 'status' => 'converted', 'converted_to_invoice_id' => $invoice->id]);
        $this->callUpdate('confirm', self::approval($next))->assertConflict();
        $this->callUpdate('prepare', $this->proposal())->assertStatus(422);
        config(['assistant_platform.records_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->callUpdate('confirm', $event)->assertOk()->assertExactJson($result);
        $this->callUpdate('status', $this->lookup($event))->assertOk()->assertExactJson($result);
        $this->callUpdate('cancel', self::parentOf($next))->assertOk()->assertExactJson($result);
        $this->assertDatabaseCount('sales_invoices', 2);
        self::assertSame($before, $this->economicState());
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.quote.view');
        $this->callUpdate('status', $this->lookup($event))->assertForbidden();
    }

    public function test_another_accepted_source_is_never_silently_substituted_on_revision(): void
    {
        $second = $this->accepted();
        $review = $this->callUpdate('prepare', $this->proposal())->assertOk()->json();
        $edit = self::parentOf($review) + $this->proposal();
        $edit['form']['quotation_number'] = $second->quotation_number;
        $this->callUpdate('revise', $edit)->assertConflict();
        $event = self::approval($review);
        $this->callUpdate('cancel', self::parentOf($review))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->callUpdate('confirm', $event)->assertConflict();
        $this->assertDatabaseCount('sales_invoices', 1);
    }

    public function test_failed_receipt_restores_the_source_draft_links_and_event_claim_for_recovery(): void
    {
        $review = $this->callUpdate('prepare', $this->proposal())->assertOk()->json();
        $event = self::approval($review);
        $before = $this->economicState();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->callUpdate('confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseHas('quotations', ['id' => $this->source->id, 'status' => 'accepted', 'converted_to_invoice_id' => null]);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->callUpdate('status', $this->lookup($event))->assertOk()->assertJsonPath('state', 'known_absent');
        self::assertSame($before, $this->economicState());
    }

    #[TestWith(['customer.edit'])]
    #[TestWith(['vendor.edit'])]
    public function test_change_is_explicit_recoverable_and_limited_to_reviewed_values(string $action): void
    {
        $party = $action === 'customer.edit'
            ? $this->customer
            : app(VendorCatalogService::class)->save($this->company, $this->owner, ['name_ar' => 'الورق', 'code' => 'V-005', 'preferred_locale' => 'ar']);
        $priorInvoice = $this->priorInvoice->refresh()->getRawOriginal();
        $before = $this->economicState();
        $input = ['request_key' => (string) Str::uuid(), 'action' => $action,
            'form' => ['party' => $party->name_ar, 'changes' => ['phone' => '00203']]];
        $review = $this->callUpdate('prepare', $input)->assertOk()->assertJsonMissingPath('terms.credit_limit')
            ->assertJsonPath('terms.party.id', $party->public_id)->assertJsonPath('terms.before.phone', $party->phone)
            ->assertJsonPath('terms.after.phone', '00203')->json();
        $edit = self::parentOf($review) + $input;
        $edit['form']['changes'] = ['phone' => '00204', 'name_en' => 'New paper name', 'preferred_locale' => 'en'];
        $next = $this->callUpdate('revise', $edit)->assertOk()->assertJsonPath('revision', 2)
            ->assertJsonPath('terms.after.name_en', 'New paper name')->assertJsonPath('terms.after.name_ar', $party->name_ar)->json();
        $this->callUpdate('confirm', self::approval($review))->assertConflict();
        self::assertSame($review['terms']['before']['phone'], $party->refresh()->phone);
        $event = self::approval($next);
        $receipt = $this->callUpdate('confirm', $event)->assertOk()->assertHeader(self::STATUS, 'active')
            ->assertJsonPath('record.id', $party->public_id)->assertJsonPath('record.number', $party->code)
            ->assertJsonMissingPath('terms')->json();
        $this->callUpdate('confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->callUpdate('confirm', self::approval($next))->assertConflict();
        self::assertSame('00204', $party->refresh()->phone);
        self::assertSame('New paper name', $party->name_en);
        self::assertSame('en', $party->preferred_locale);
        self::assertSame($priorInvoice, $this->priorInvoice->refresh()->getRawOriginal());
        self::assertSame($before, $this->economicState());
        $party->update(['phone' => '00205']);
        config(['assistant_platform.enabled' => false]);
        $lookup = $this->lookup($event);
        $this->callUpdate('status', $lookup)->assertOk()->assertHeader(self::STATUS, 'changed')->assertExactJson($receipt);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->owner->roles()->firstOrFail()->syncPermissions([$action === 'customer.edit' ? 'customers.view' : 'vendors.view']);
        $this->callUpdate('status', $lookup)->assertOk()->assertExactJson($receipt);
        $this->owner->roles()->firstOrFail()->syncPermissions([]);
        $this->callUpdate('status', $lookup)->assertForbidden();
    }

    public function test_a_long_existing_name_cannot_be_truncated_or_leaked_during_a_phone_change(): void
    {
        $this->customer->update(['name_en' => str_repeat('x', 201)]);
        $this->callUpdate('prepare', ['action' => 'customer.edit', 'request_key' => (string) Str::uuid(),
            'form' => ['party' => $this->customer->name_ar, 'changes' => ['phone' => '00501']]])
            ->assertStatus(422)->assertDontSee(str_repeat('x', 40));
        $this->assertDatabaseCount('assistant_operations', 0);
        self::assertSame(str_repeat('x', 201), $this->customer->refresh()->name_en);
    }

    public function test_a_failed_vendor_receipt_rolls_back_and_the_same_review_can_then_succeed_once(): void
    {
        $party = app(VendorCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => 'مورد القرطاسية', 'phone' => '0001', 'code' => '0016', 'email' => 'paper@example.test',
            'tax_number' => '000320', 'address_en' => 'Test district', 'default_currency_code' => 'ILS',
        ]);
        $original = $party->refresh()->getRawOriginal();
        $request = ['action' => 'vendor.edit', 'request_key' => (string) Str::uuid(),
            'form' => ['party' => '0016', 'changes' => ['phone' => '0002']]];
        $review = $this->callUpdate('prepare', $request)->assertOk()->assertDontSee('paper@example.test')
            ->assertDontSee('000320')->assertDontSee('Test district')->json();
        $approval = self::approval($review);
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->callUpdate('confirm', $approval)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($original, $party->refresh()->getRawOriginal());
        $this->callUpdate('status', $this->lookup($approval))->assertOk()->assertJsonPath('state', 'known_absent');
        $result = $this->callUpdate('confirm', $approval)->assertOk()->json();
        $this->callUpdate('confirm', $approval)->assertOk()->assertExactJson($result);
        $skip = ['phone', 'updated_by', 'updated_at'];
        self::assertSame(Arr::except($original, $skip), Arr::except($party->refresh()->getRawOriginal(), $skip));
        self::assertSame('0002', $party->phone);
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    public function test_an_edit_cannot_switch_parties_or_overwrite_a_concurrent_change(): void
    {
        $other = app(CustomerCatalogService::class)->save($this->company, $this->owner, ['name_en' => 'Other books']);
        $input = ['request_key' => (string) Str::uuid(), 'action' => 'customer.edit',
            'form' => ['party' => $this->customer->name_en, 'changes' => ['phone' => '00203']]];
        $review = $this->callUpdate('prepare', $input)->assertOk()->json();
        $edit = self::parentOf($review) + $input;
        $edit['form']['party'] = $other->name_en;
        $this->callUpdate('revise', $edit)->assertConflict();
        $this->customer->update(['phone' => '00300']);
        $this->callUpdate('confirm', self::approval($review))->assertConflict();
        $this->callUpdate('revise', self::parentOf($review) + $input)->assertConflict();
        self::assertSame('00300', $this->customer->refresh()->phone);
        self::assertNull($other->refresh()->phone);
    }
}
