<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Purchasing\DeletePurchaseDraftAction;
use App\Actions\Sales\DeleteSalesInvoiceDraftAction;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\Vendor;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantEditWorkflowTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const VERSION = ['records' => 'record_version', 'drafts' => 'draft_version', 'catalog' => 'catalog_version',
        'directories' => 'directory_version', 'quotes' => 'quote_version', 'updates' => 'update_version', 'purchases' => 'purchase_version'];

    private const STATUS = 'X-Assistant-Record-Status';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.catalog_enabled' => true]);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return TestResponse<Response>
     */
    private function sendProfile(string $profile, string $verb, array $input): TestResponse
    {
        return $this->api($profile.'/'.$verb, [self::VERSION[$profile] => 1] + $input);
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function event(string $profile, array $review): array
    {
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $input = ['protocol_version' => 1, self::VERSION[$profile] => 1,
            'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /**
     * @param  array<string,mixed>  $event
     * @return TestResponse<Response>
     */
    private function statusOf(string $profile, array $event): TestResponse
    {
        return $this->sendProfile($profile, 'status', ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    /** @return array{array<string,mixed>,array<string,mixed>} */
    private function createDraft(string $family, ?string $price = null): array
    {
        $form = ['customer' => 'Al Nada Books', 'document_locale' => 'en', 'lines' => [[
            'product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => $price, 'tax_code' => null,
        ]]] + ($family === 'sale' ? ['warehouse' => null, 'due_date' => null] : ['expiry_date' => null]);
        $review = $this->sendProfile('records', 'prepare', ['action' => $family.'.draft',
            'request_key' => (string) Str::uuid(), 'form' => $form])->assertOk()->json();
        $event = $this->event('records', $review);

        return [$event, $this->sendProfile('records', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft')->json()];
    }

    /** @return TestResponse<Response> */
    private function openDraft(string $family, string $source): TestResponse
    {
        return $this->sendProfile('drafts', 'open', ['action' => $family.'.edit', 'source' => $source]);
    }

    /**
     * @param  array<string,mixed>  $opened
     * @param  array<string,mixed>  $parent
     * @return TestResponse<Response>
     */
    private function propose(array $opened, string $quantity, array $parent = []): TestResponse
    {
        $form = $opened['terms']['form'];
        $form['lines'][0]['quantity'] = $quantity;

        return $this->sendProfile('drafts', $parent ? 'revise' : 'prepare', [
            'action' => $opened['action'], 'request_key' => (string) Str::uuid(),
            'form' => ['source' => $opened['source']['operation_ref'], 'proposed' => $form],
        ] + Arr::only($parent, ['operation_ref', 'review_ref', 'revision']));
    }

    /** @return array<string,mixed> */
    private function effects(): array
    {
        $state = ['numbers' => DB::table('document_sequences')->orderBy('id')->get()->toJson()];
        foreach (['sales_invoices', 'quotations', 'products', 'posting_batches', 'posting_lines', 'stock_movements', 'customer_payments'] as $table) {
            $state[$table] = DB::table($table)->count();
        }

        return $state;
    }

    public function test_deleted_sale_recovers_only_with_current_view_and_matching_owner_deletion(): void
    {
        [$event, $saved] = $this->createDraft('sale');
        $opened = $this->openDraft('sale', $saved['operation_ref'])->assertOk()->json();
        $edit = $this->event('drafts', $this->propose($opened, '3')->assertOk()->json());
        $edited = $this->sendProfile('drafts', 'confirm', $edit)->assertOk()->json();
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $invoice = SalesInvoice::where('public_id', $saved['record']['id'])->sole();
        app(DeleteSalesInvoiceDraftAction::class)->execute($invoice, $this->owner);
        $before = $this->effects();
        $this->statusOf('records', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->statusOf('records', $event)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader(self::STATUS, 'removed');
        $this->statusOf('drafts', $edit)->assertOk()->assertExactJson($edited)->assertHeader(self::STATUS, 'removed');
        $this->sendProfile('records', 'confirm', $event)->assertOk()->assertExactJson($saved)->assertHeader(self::STATUS, 'removed');
        $this->assertDatabaseMissing('sales_invoices', ['public_id' => $invoice->public_id]);
        self::assertSame($before, $this->effects());

        $audit = DB::table('audit_events')->where('event_key', 'sales_invoice.draft_deleted')->where('subject_id', $invoice->id);
        self::assertSame(1, $audit->update(['subject_type' => Vendor::class]));
        $this->statusOf('records', $event)->assertForbidden()->assertJsonMissingPath('record');
        $audit->update(['subject_type' => SalesInvoice::class, 'event_key' => 'unknown']);
        $this->statusOf('records', $event)->assertForbidden()->assertJsonMissingPath('record');
        DB::table('audit_events')->where('subject_type', SalesInvoice::class)->where('subject_id', $invoice->id)
            ->where('event_key', 'unknown')->update(['event_key' => 'sales_invoice.draft_deleted']);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assistantOwnerRole()->revokePermissionTo('sales.invoice.view');
        $this->statusOf('records', $event)->assertForbidden()->assertJsonMissingPath('record');
    }

    #[TestWith(['sale', 'sales_invoices', 'invoice_number'])]
    #[TestWith(['quotation', 'quotations', 'quotation_number'])]
    public function test_only_the_latest_receipt_can_edit_even_after_restoring_the_original_terms(string $family, string $table, string $number): void
    {
        [$original, $a] = $this->createDraft($family);
        $before = $this->effects();
        $record = $a['record'];
        if ($family === 'sale') {
            self::assertNull($record['number']);
        } else {
            self::assertNotEmpty($record['number']);
        }
        $document = DB::table($table)->where('public_id', $record['id']);
        $opened = $this->openDraft($family, $a['operation_ref'])->assertOk()->assertHeader('X-Assistant-Shop-Date')
            ->assertJsonPath('kind', 'draft_source')->assertJsonPath('source.id', $record['id'])
            ->assertJsonPath('source.operation_ref', $a['operation_ref'])->assertJsonPath('terms.total', '50.00')->json();
        $this->propose($opened, '2')->assertStatus(422);
        $competing = $this->event('drafts', $this->propose($opened, '5')->assertOk()->json());
        $first = $this->propose($opened, '3')->assertOk()->assertJsonPath('terms.after.total', '75.00')->json();
        $revision = $this->propose($opened, '4', $first)->assertOk()->assertJsonPath('revision', 2)
            ->assertJsonPath('terms.before.total', '50.00')->assertJsonPath('terms.after.total', '100.00')->json();
        $this->sendProfile('drafts', 'confirm', $this->event('drafts', $first))->assertConflict();
        $event = $this->event('drafts', $revision);
        $this->sendProfile('catalog', 'confirm', $this->event('catalog', $revision))->assertForbidden();
        self::assertSame('50.000000', $document->sole()->grand_total_currency);
        $b = $this->sendProfile('drafts', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft')
            ->assertJsonPath('state', 'saved')->assertJsonPath('draft_version', 1)->assertJsonMissingPath('terms')->json();
        self::assertSame($record, $b['record']);
        self::assertSame('100.000000', $document->sole()->grand_total_currency);
        $this->sendProfile('drafts', 'confirm', $competing)->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');

        config(['assistant_platform.enabled' => false, 'assistant_platform.drafts_enabled' => false]);
        $this->statusOf('drafts', $event)->assertOk()->assertHeader(self::STATUS, 'draft')->assertExactJson($b);
        $this->sendProfile('drafts', 'confirm', $event)->assertOk()->assertExactJson($b);
        $this->statusOf('records', $original)->assertOk()->assertHeader(self::STATUS, 'changed')->assertExactJson($a);
        config(['assistant_platform.enabled' => true, 'assistant_platform.drafts_enabled' => true]);

        $latest = $this->openDraft($family, $b['operation_ref'])->assertOk()->assertJsonPath('terms.total', '100.00')->json();
        $restore = $this->propose($latest, '2')->assertOk()->assertJsonPath('terms.after.total', '50.00')->json();
        $c = $this->sendProfile('drafts', 'confirm', $this->event('drafts', $restore))->assertOk()->json();
        self::assertSame($record, $c['record']);
        $this->openDraft($family, $c['operation_ref'])->assertOk()->assertJsonPath('terms', $opened['terms']);
        $this->openDraft($family, $a['operation_ref'])->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $this->propose($opened, '6')->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $this->statusOf('records', $original)->assertOk()->assertHeader(self::STATUS, 'changed')->assertExactJson($a);
        $this->statusOf('drafts', $event)->assertOk()->assertHeader(self::STATUS, 'changed')->assertExactJson($b);
        $row = $document->sole();
        self::assertSame('draft', $row->status);
        self::assertSame($record['number'], $row->$number);
        self::assertSame('50.000000', $row->grand_total_currency);
        self::assertSame($before, $this->effects());
        $this->assertDatabaseCount('assistant_delivery_intents', 3);
        foreach ([[$a, $b], [$b, $c]] as [$prior, $latest]) {
            $this->assertDatabaseHas('assistant_operations', [
                'operation_ref' => $latest['operation_ref'], 'draft_source_ref' => $prior['operation_ref'],
                'company_id' => $this->company->id, 'actor_id' => $this->owner->id, 'state' => 'committed',
            ]);
        }
    }

    #[TestWith(['sale'])]
    #[TestWith(['quotation'])]
    public function test_withdrawn_manual_price_access_cannot_fall_back_to_catalogue_pricing(string $family): void
    {
        [, $saved] = $this->createDraft($family, '19.37');
        $opened = $this->openDraft($family, $saved['operation_ref'])->assertOk()->assertJsonPath('terms.total', '38.74')->json();
        $review = $this->propose($opened, '3')->assertOk()->json();
        $event = $this->event('drafts', $review);
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assistantOwnerRole()->revokePermissionTo('sales.invoice.change_price');
        $this->openDraft($family, $saved['operation_ref'])->assertForbidden()->assertJsonMissingPath('terms')->assertDontSee('19.37');
        $this->sendProfile('drafts', 'confirm', $event)->assertForbidden()->assertJsonMissingPath('terms');
        $this->propose($opened, '4', $review)->assertForbidden()->assertJsonMissingPath('terms');
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $event['operation_ref'], 'state' => 'awaiting_confirmation']);
        $opened['terms']['form']['lines'][0]['unit_price'] = null;
        $this->propose($opened, '3')->assertForbidden()->assertJsonMissingPath('terms');
    }

    public function test_an_edit_cannot_reuse_its_source_as_a_request_event_or_lookup_id(): void
    {
        [, $source] = $this->createDraft('sale');
        $ref = $source['operation_ref'];
        $opened = $this->openDraft('sale', $ref)->assertOk()->json();
        $review = $this->propose($opened, '3')->assertOk()->json();
        $event = $this->event('drafts', $review);
        $lookup = ['lookup_id' => $ref] + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']);
        $cancel = ['request_key' => $ref] + Arr::only($event, ['operation_ref', 'review_ref', 'revision']);
        $bad = ['client_event_id' => $ref] + Arr::except($event, ['payload_digest']);
        $bad['payload_digest'] = Json::computeDigest($bad);
        $second = $this->event('drafts', $this->propose($opened, '4')->assertOk()->json());
        $cancelSecond = ['request_key' => (string) Str::uuid()] + Arr::only($second, ['operation_ref', 'review_ref', 'revision']);
        $this->sendProfile('drafts', 'cancel', $cancelSecond)->assertOk()->assertJsonPath('state', 'cancelled');
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $second['operation_ref'],
            'state' => 'cancelled', 'sealed_review' => null, 'draft_source_ref' => null]);
        $this->sendProfile('drafts', 'status', ['lookup_id' => $ref]
            + Arr::only($second, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']))->assertBadRequest();
        $this->statusOf('drafts', $second)->assertOk()->assertJsonPath('state', 'cancelled');
        foreach (['awaiting_confirmation', 'committed'] as $state) {
            $this->sendProfile('drafts', 'status', $lookup)->assertBadRequest()->assertJsonMissingPath('record');
            $this->sendProfile('drafts', 'cancel', $cancel)->assertBadRequest();
            $this->sendProfile('drafts', 'confirm', $bad)->assertBadRequest();
            $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $event['operation_ref'], 'state' => $state]);
            $this->sendProfile('drafts', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft');
        }
        $this->assertDatabaseCount('assistant_delivery_intents', 2);
    }

    /** @param array<string,mixed> $form
     * @return array<string,mixed> */
    private function reviewRecord(string $profile, string $action, array $form): array
    {
        return $this->sendProfile($profile, 'prepare', ['action' => $action, 'form' => $form,
            'request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('action', $action)
            ->assertJsonMissingPath('private')->assertJsonMissingPath('line_evidence')->json();
    }

    #[TestWith(['unit', 'units'])]
    #[TestWith(['warehouse', 'warehouses'])]
    public function test_new_directory_records_and_name_changes_preserve_codes_and_economics(string $type, string $table): void
    {
        $this->sendProfile('directories', 'capabilities', [])->assertNotFound();
        config(['assistant_platform.directories_enabled' => true]);
        $this->sendProfile('directories', 'capabilities', [])->assertOk()->assertJsonFragment([$type.'.edit']);
        $form = ['code' => '0015', 'name_ar' => 'سجل تجريبي', 'name_en' => null]
            + ($type === 'unit' ? ['allows_fraction' => true, 'decimal_places' => 4] : []);
        $before = $this->effects();
        $review = $this->reviewRecord('directories', $type.'.create', $form);
        $event = $this->event('directories', $review);
        $this->statusOf('directories', $event)->assertOk()->assertJsonPath('state', 'known_absent');
        $create = $this->sendProfile('directories', 'confirm', $event)->assertOk()
            ->assertJsonPath('record.number', '0015')->assertHeader(self::STATUS, 'active')->json();
        $this->sendProfile('directories', 'confirm', $event)->assertOk()->assertExactJson($create);
        $row = DB::table($table)->where('company_id', $this->company->id)->where('code', '0015');
        self::assertSame($row->sole()->public_id, $create['record']['id']);
        $edit = $this->reviewRecord('directories', $type.'.edit', ['code' => '0015', 'changes' => ['name_en' => 'Test directory']]);
        self::assertSame($create['record']['id'], $edit['terms']['before']['id']);
        $next = $this->event('directories', $edit);
        $updated = $this->sendProfile('directories', 'confirm', $next)->assertOk()->assertHeader(self::STATUS, 'active')->json();
        self::assertSame($create['record'], $updated['record']);
        self::assertSame('Test directory', $row->sole()->name_en);
        self::assertSame($form['name_ar'], $row->sole()->name_ar);
        if ($type === 'unit') {
            self::assertSame(4, (int) $row->sole()->decimal_places);
        } else {
            self::assertFalse((bool) $row->sole()->is_default);
        }
        config(['assistant_platform.directories_enabled' => false]);
        $this->statusOf('directories', $event)->assertOk()->assertExactJson($create)->assertHeader(self::STATUS, 'changed');
        $this->statusOf('directories', $next)->assertOk()->assertExactJson($updated)->assertHeader(self::STATUS, 'active');
        if ($type === 'warehouse') {
            $row->update(['deleted_at' => now()]);
            $this->statusOf('directories', $next)->assertOk()->assertExactJson($updated)->assertHeader(self::STATUS, 'inactive');
        }
        self::assertSame($before, $this->effects());
    }

    #[TestWith(['accept', 'accepted'])]
    #[TestWith(['reject', 'rejected'])]
    public function test_marking_sent_is_a_state_record_only_and_reopening_retires_old_decisions(string $decision, string $status): void
    {
        [, $draft] = $this->createDraft('quotation');
        $this->sendProfile('quotes', 'capabilities', [])->assertNotFound();
        config(['assistant_platform.quotes_enabled' => true]);
        $this->sendProfile('quotes', 'capabilities', [])->assertOk()->assertJsonFragment(['quotation.mark_sent']);
        $before = $this->effects();
        $outbox = DB::table('assistant_message_outbox')->count();
        $target = ['quotation_number' => $draft['record']['number']];
        $send = $this->reviewRecord('quotes', 'quotation.mark_sent', $target);
        self::assertSame('status_only_no_contact', $send['terms']['effect']);
        $first = $this->event('quotes', $send);
        $receipt = $this->sendProfile('quotes', 'confirm', $first)->assertOk()->assertHeader(self::STATUS, 'sent')->json();
        self::assertSame($draft['record'], $receipt['record']);
        $old = $this->event('quotes', $this->reviewRecord('quotes', 'quotation.'.$decision, $target));
        foreach (['reopen' => 'draft', 'mark_sent' => 'sent', $decision => $status] as $action => $state) {
            if ($action === $decision) {
                $this->sendProfile('quotes', 'confirm', $old)->assertConflict();
            }
            $approval = $this->event('quotes', $this->reviewRecord('quotes', 'quotation.'.$action, $target));
            $result = $this->sendProfile('quotes', 'confirm', $approval)->assertOk()->assertHeader(self::STATUS, $state)->json();
            $this->sendProfile('quotes', 'confirm', $approval)->assertOk()->assertExactJson($result);
            $this->statusOf('quotes', $first)->assertOk()->assertHeader(self::STATUS, $state)->assertExactJson($receipt);
        }
        self::assertSame($before, $this->effects());
        self::assertSame($outbox, DB::table('assistant_message_outbox')->count());
        if ($decision === 'accept') {
            config(['assistant_platform.updates_enabled' => true]);
            $convert = $this->reviewRecord('updates', 'quotation.convert', $target + ['warehouse' => null]);
            $this->sendProfile('updates', 'confirm', $this->event('updates', $convert))->assertOk()->assertHeader(self::STATUS, 'draft');
            $this->statusOf('quotes', $first)->assertOk()->assertHeader(self::STATUS, 'converted')->assertExactJson($receipt);
        }
    }

    public function test_quotation_cannot_change_status_if_the_shop_became_read_only_after_review(): void
    {
        config(['assistant_platform.quotes_enabled' => true]);
        [, $draft] = $this->createDraft('quotation');
        $target = ['quotation_number' => $draft['record']['number']];
        $approval = $this->event('quotes', $this->reviewRecord('quotes', 'quotation.mark_sent', $target));
        $before = $this->effects();
        DB::table('platform_subscriptions')->insert([
            'company_id' => $this->company->id, 'plan' => 'Synthetic', 'fee' => '10.000000', 'currency' => 'ILS',
            'starts_on' => today()->subYear()->toDateString(), 'renews_on' => today()->subMonth()->toDateString(),
            'grace_days' => 0, 'reminder_days' => '[7,1]', 'enforcement_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['subscriptions.enforcement_enabled' => true]);

        $this->sendProfile('quotes', 'confirm', $approval)->assertForbidden();
        self::assertSame('draft', DB::table('quotations')->where('public_id', $draft['record']['id'])->value('status'));
        self::assertSame('awaiting_confirmation', DB::table('assistant_operations')->where('operation_ref', $approval['operation_ref'])->value('state'));
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $approval['request_key']]);
        self::assertSame($before, $this->effects());
    }

    public function test_same_second_quotation_round_trip_retires_an_edit_even_when_header_and_lines_match(): void
    {
        config(['assistant_platform.quotes_enabled' => true]);
        [, $draft] = $this->createDraft('quotation');
        $target = ['quotation_number' => $draft['record']['number']];
        $cycle = function () use ($target): void {
            foreach (['quotation.mark_sent', 'quotation.reopen'] as $action) {
                $event = $this->event('quotes', $this->reviewRecord('quotes', $action, $target));
                $this->sendProfile('quotes', 'confirm', $event)->assertOk();
            }
        };

        $cycle();
        $opened = $this->openDraft('quotation', $draft['operation_ref'])->assertOk()->json();
        $old = $this->event('drafts', $this->propose($opened, '5')->assertOk()->json());
        $document = DB::table('quotations')->where('public_id', $draft['record']['id']);
        $header = $document->first();
        $cycle();
        self::assertEquals($header, $document->first());
        $this->sendProfile('drafts', 'confirm', $old)->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $old['request_key']]);
        $current = $this->openDraft('quotation', $draft['operation_ref'])->assertOk()->json();
        $fresh = $this->event('drafts', $this->propose($current, '5')->assertOk()->json());
        $this->sendProfile('drafts', 'confirm', $fresh)->assertOk()->assertHeader(self::STATUS, 'draft');
    }

    public function test_deleted_purchase_preserves_creation_only_with_opt_in_current_scope_and_audit_proof(): void
    {
        config(['assistant_platform.purchases_enabled' => true]);
        Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper',
            'name_ar' => 'الورق', 'status' => 'active', 'created_by' => $this->owner->id]);
        $review = $this->reviewRecord('purchases', 'purchase.draft', ['vendor' => 'Paper',
            'vendor_invoice_number' => '00023', 'warehouse' => null, 'document_locale' => 'en', 'due_date' => null,
            'lines' => [['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null]]]);
        $event = $this->event('purchases', $review);
        $header = 'X-Assistant-Receipt-Lifecycle';
        $this->withHeader($header, '2');
        $saved = $this->sendProfile('purchases', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft')
            ->assertHeaderMissing($header)->json();
        $this->withoutHeader($header);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $purchase = Purchase::where('public_id', $saved['record']['id'])->sole();
        app(DeletePurchaseDraftAction::class)->execute($purchase, $this->owner);
        $before = $this->effects();
        $count = DB::table('purchases')->count();
        $this->statusOf('purchases', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader($header, '1');
        $this->statusOf('purchases', $event)->assertBadRequest()->assertJsonMissingPath('record');
        $this->withHeader($header, '2');
        $this->sendProfile('purchases', 'capabilities', [])->assertBadRequest();
        $cancel = ['request_key' => (string) Str::uuid()] + Arr::only($event, ['operation_ref', 'review_ref', 'revision']);
        foreach ([$this->statusOf('purchases', $event), $this->sendProfile('purchases', 'confirm', $event),
            $this->sendProfile('purchases', 'cancel', $cancel)] as $response) {
            $response->assertOk()->assertExactJson($saved)->assertHeader($header, '2')->assertHeader(self::STATUS, 'removed');
        }
        self::assertSame($before, $this->effects());
        self::assertSame($count, DB::table('purchases')->count());
        $this->assertDatabaseMissing('purchases', ['public_id' => $purchase->public_id]);

        $audit = DB::table('audit_events')->where('event_key', 'purchase.draft.deleted')->where('subject_id', $purchase->id);
        self::assertSame(1, $audit->update(['subject_type' => Vendor::class]));
        $this->statusOf('purchases', $event)->assertForbidden()->assertJsonMissingPath('record');
        $audit->update(['subject_type' => Purchase::class]);
        $duplicate = Arr::except((array) $audit->sole(), ['id', 'public_id']);
        $duplicateId = DB::table('audit_events')->insertGetId(['public_id' => (string) Str::ulid()] + $duplicate);
        $this->statusOf('purchases', $event)->assertForbidden()->assertJsonMissingPath('record');
        DB::table('audit_events')->where('id', $duplicateId)->delete();
        $creation = DB::table('audit_events')->where('event_key', 'purchase.draft.created')->where('subject_id', $purchase->id);
        self::assertSame(1, $creation->update(['actor_user_id' => null]));
        $this->statusOf('purchases', $event)->assertForbidden()->assertJsonMissingPath('record');
        $creation->update(['actor_user_id' => $this->owner->id]);
        $this->statusOf('purchases', $event)->assertOk()->assertExactJson($saved);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assistantOwnerRole()->revokePermissionTo('purchasing.cost.view');
        $this->statusOf('purchases', $event)->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_supplier_draft_save_is_exact_recoverable_and_separate_from_receiving_and_payment(): void
    {
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper',
            'name_ar' => 'الورق', 'status' => 'active', 'created_by' => $this->owner->id]);
        $form = ['vendor' => 'الورق', 'vendor_invoice_number' => '00023', 'warehouse' => null,
            'document_locale' => 'ar', 'due_date' => null, 'lines' => [
                ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null],
                ['product' => 'ST-302', 'unit_code' => null, 'quantity' => '1', 'unit_cost' => '0.00', 'tax_code' => null],
            ]];
        $effects = $this->effects();
        $payments = DB::table('vendor_payments')->count();
        $this->sendProfile('purchases', 'capabilities', [])->assertNotFound();
        config(['assistant_platform.purchases_enabled' => true]);
        $this->sendProfile('purchases', 'capabilities', [])->assertOk()->assertJsonPath('actions', ['purchase.draft']);
        $first = $this->reviewRecord('purchases', 'purchase.draft', $form);
        self::assertSame('2.04', $first['terms']['total']);
        self::assertSame($vendor->public_id, $first['terms']['vendor']['id']);
        self::assertSame(Json::computeDigest($form), Json::computeDigest($first['terms']['form']));
        $other = $this->reviewRecord('purchases', 'purchase.draft', $form);
        $form['lines'][0]['quantity'] = '3';
        $review = $this->sendProfile('purchases', 'revise', ['action' => 'purchase.draft',
            'request_key' => (string) Str::uuid(), 'form' => $form] + Arr::only($first, ['operation_ref', 'review_ref', 'revision']))
            ->assertOk()->assertJsonPath('terms.total', '3.06')->assertJsonPath('terms.lines.1.unit_cost', '0.00')->json();
        $this->sendProfile('purchases', 'confirm', $this->event('purchases', $first))->assertConflict();
        $filter = ['company_id' => $this->company->id, 'vendor_id' => $vendor->id, 'vendor_invoice_number' => '00023'];
        $this->assertDatabaseMissing('purchases', $filter);
        $event = $this->event('purchases', $review);
        $this->statusOf('purchases', $event)->assertOk()->assertJsonPath('state', 'known_absent');
        $receipt = $this->sendProfile('purchases', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'draft')
            ->assertJsonMissingPath('terms')->assertJsonMissingPath('line_evidence')->assertJsonPath('record.number', null)->json();
        $this->sendProfile('purchases', 'confirm', $this->event('purchases', $other))->assertConflict();
        config(['assistant_platform.purchases_enabled' => false, 'assistant_platform.enabled' => false]);
        $this->statusOf('purchases', $event)->assertOk()->assertHeader(self::STATUS, 'draft')->assertExactJson($receipt);
        $this->sendProfile('purchases', 'confirm', $event)->assertOk()->assertExactJson($receipt);
        $saved = DB::table('purchases')->where($filter)->sole();
        self::assertSame($receipt['record']['id'], $saved->public_id);
        self::assertSame('draft', $saved->status);
        self::assertNull($saved->purchase_number);
        self::assertSame('3.060000', $saved->grand_total_currency);
        self::assertSame(2, DB::table('purchase_lines')->where('purchase_id', $saved->id)->count());
        self::assertSame($effects, $this->effects());
        self::assertSame($payments, DB::table('vendor_payments')->count());
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $this->assistantOwnerRole()->revokePermissionTo('purchasing.cost.view');
        $this->statusOf('purchases', $event)->assertForbidden()->assertJsonMissingPath('record')->assertDontSee('3.06');
    }

    public function test_failed_receipt_rolls_back_the_edit_and_leaves_the_same_approval_retryable(): void
    {
        [, $saved] = $this->createDraft('quotation');
        $opened = $this->openDraft('quotation', $saved['operation_ref'])->assertOk()->json();
        $event = $this->event('drafts', $this->propose($opened, '3')->assertOk()->json());
        $before = $this->effects();
        $lines = DB::table('quotation_lines')->get()->toJson();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->sendProfile('drafts', 'confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($lines, DB::table('quotation_lines')->get()->toJson());
        self::assertSame('50.000000', DB::table('quotations')->sole()->grand_total_currency);
        self::assertSame($before, $this->effects());
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $event['request_key']]);
        $this->statusOf('drafts', $event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->sendProfile('drafts', 'confirm', $event)->assertOk();
        self::assertSame('75.000000', DB::table('quotations')->sole()->grand_total_currency);
    }

    /**
     * @param  array<string,string>  $changes
     * @return TestResponse<Response>
     */
    private function productEdit(array $changes): TestResponse
    {
        return $this->sendProfile('catalog', 'prepare', ['action' => 'product.edit', 'request_key' => (string) Str::uuid(),
            'form' => ['sku' => 'ST-301', 'changes' => $changes]]);
    }

    public function test_product_edit_preserves_unrelated_fields_and_recovers_without_cost_or_stock_effects(): void
    {
        $product = $this->products[0];
        $product->update(['default_purchase_cost_base' => '13.876543']);
        $target = DB::table('products')->where('id', $product->id);
        $before = (array) $target->sole();
        $effects = $this->effects();
        $this->productEdit(['sale_price' => '25.00'])->assertStatus(422);
        $review = $this->productEdit(['name_en' => 'Premium paper', 'sale_price' => '27.39'])->assertOk()
            ->assertJsonPath('terms.before.sale_price', '25.00')->assertJsonPath('terms.after.sale_price', '27.39')
            ->assertJsonPath('terms.after.name_ar', $product->name_ar)->assertJsonMissingPath('private')
            ->assertDontSee('purchase_cost')->assertDontSee('13.876543')->json();
        $event = $this->event('catalog', $review);
        $this->sendProfile('records', 'confirm', $this->event('records', $review))->assertForbidden();
        self::assertSame($before, (array) $target->sole());
        $result = $this->sendProfile('catalog', 'confirm', $event)->assertOk()->assertHeader(self::STATUS, 'active')
            ->assertJsonPath('catalog_version', 1)->assertJsonPath('state', 'saved')->assertJsonPath('record.id', $product->public_id)
            ->assertJsonPath('record.number', 'ST-301')->assertJsonMissingPath('terms')->assertDontSee('13.876543')->json();
        config(['assistant_platform.enabled' => false, 'assistant_platform.catalog_enabled' => false]);
        $this->statusOf('catalog', $event)->assertOk()->assertHeader(self::STATUS, 'active')->assertExactJson($result);
        $this->sendProfile('catalog', 'confirm', $event)->assertOk()->assertExactJson($result);
        $after = (array) $target->sole();
        self::assertSame('Premium paper', $after['name_en']);
        self::assertSame('27.390000', $after['default_sale_price_base']);
        $changed = ['name_en', 'default_sale_price_base', 'updated_at', 'updated_by'];
        self::assertSame(Arr::except($before, $changed), Arr::except($after, $changed));
        self::assertSame($effects, $this->effects());
        $this->assertDatabaseCount('assistant_delivery_intents', 1);
    }

    #[TestWith(['sku'])]
    #[TestWith(['unit'])]
    #[TestWith(['price'])]
    public function test_a_competing_product_change_invalidates_approval(string $field): void
    {
        $product = $this->products[0];
        $event = $this->event('catalog', $this->productEdit(['name_en' => 'New paper'])->assertOk()->json());
        if ($field === 'unit') {
            DB::table('units')->where('id', $product->base_unit_id)->update(['code' => 'new-ream']);
        } else {
            $product->update($field === 'sku' ? ['sku' => 'ST-901'] : ['default_sale_price_base' => '26.01']);
        }
        $target = DB::table('products')->where('id', $product->id);
        $before = (array) $target->sole();
        $this->sendProfile('catalog', 'confirm', $event)->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        self::assertSame($before, (array) $target->sole());
        $this->assertDatabaseCount('assistant_delivery_intents', 0);
    }
}
