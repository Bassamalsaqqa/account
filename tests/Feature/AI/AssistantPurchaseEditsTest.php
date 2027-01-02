<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\VoidPurchaseAction;
use App\Models\DocumentSequence;
use App\Models\PostingBatch;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPurchaseEditsTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const CREATE = ['protocol_version' => 1, 'purchase_version' => 1];

    private const EDIT = ['protocol_version' => 1, 'amendment_version' => 1];

    private const LINE = ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null];

    private const FORM = ['vendor' => 'Paper', 'vendor_invoice_number' => '00023', 'warehouse' => null,
        'document_locale' => 'en', 'due_date' => null, 'lines' => [self::LINE]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.purchases_enabled' => true,
            'assistant_platform.amendments_enabled' => true]);
        foreach (['Paper', 'Other'] as $name) {
            Vendor::create(['company_id' => $this->company->id, 'name_en' => $name, 'name_ar' => $name,
                'status' => 'active', 'created_by' => $this->owner->id]);
        }
    }

    private function tenant(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function confirmation(array $review): array
    {
        $event = ($review['action'] === 'purchase.draft' ? self::CREATE : self::EDIT)
            + ['request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
            + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $event + ['payload_digest' => Json::computeDigest($event)];
    }

    /** @return array<string,mixed> */
    private function original(string $reference = '00023'): array
    {
        $review = $this->api('purchases/prepare', self::CREATE + ['action' => 'purchase.draft',
            'request_key' => (string) Str::uuid(), 'form' => ['vendor_invoice_number' => $reference] + self::FORM])->assertOk()->json();

        return $this->api('purchases/confirm', $this->confirmation($review))->assertOk()->json();
    }

    private function openSource(string $source): TestResponse
    {
        return $this->api('amendments/open', self::EDIT + ['action' => 'purchase.edit', 'source' => $source]);
    }

    /**
     * @param  array<string,mixed>  $changes
     * @param  array<string,mixed>  $parent
     */
    private function propose(string $source, array $changes, array $parent = []): TestResponse
    {
        return $this->api($parent ? 'amendments/revise' : 'amendments/prepare', self::EDIT
            + Arr::only($parent, ['operation_ref', 'review_ref', 'revision'])
            + ['action' => 'purchase.edit', 'request_key' => (string) Str::uuid(),
                'form' => ['source' => $source, 'proposed' => $changes + self::FORM]]);
    }

    /** @param array<string,mixed> $saved */
    private function lookup(array $saved): TestResponse
    {
        $original = $saved['action'] === 'purchase.draft';

        return $this->api($original ? 'purchases/status' : 'amendments/status', ($original ? self::CREATE : self::EDIT)
            + ['lookup_id' => (string) Str::uuid()] + Arr::only($saved, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_revision_replay_and_successors_keep_one_unnumbered_draft_and_immutable_receipts(): void
    {
        $effects = fn () => [StockMovement::count(), PostingBatch::count(), DocumentSequence::orderBy('id')->pluck('next_number')->all()];
        $before = $effects();
        $original = $this->original();
        $source = $original['operation_ref'];
        $opened = $this->openSource($source)->assertOk()->assertJsonPath('kind', 'draft_source')
            ->assertJsonPath('source', $original['record'] + ['operation_ref' => $source])->json();
        $change = ['lines' => [['unit_cost' => '1.05'] + self::LINE]];
        $review = $this->propose($source, $change)->assertOk()->assertJsonPath('terms.before', $opened['terms'])
            ->assertJsonPath('terms.after.total', '2.10')->json();
        $other = $this->propose($source, ['vendor_invoice_number' => '00024'])->assertOk()->json();
        $change['lines'][] = ['product' => 'ST-302', 'unit_cost' => '0.00'] + self::LINE;
        $revision = $this->propose($source, $change, $review)->assertOk()->assertJsonPath('revision', 2)->json();
        $this->api('amendments/confirm', $this->confirmation($review))->assertConflict();
        $event = $this->confirmation($revision);
        $saved = $this->api('amendments/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'draft')
            ->assertJsonPath('record', $original['record'])->assertJsonMissingPath('terms')->json();
        $this->api('amendments/confirm', $event)->assertOk()->assertExactJson($saved);
        $this->api('amendments/confirm', $this->confirmation($other))->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $this->openSource($source)->assertConflict();
        $this->openSource($saved['operation_ref'])->assertOk()->assertJsonPath('terms', $revision['terms']['after']);
        $next = $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00025'])->assertOk()->json();
        $latest = $this->api('amendments/confirm', $this->confirmation($next))->assertOk()->assertJsonPath('record', $original['record'])->json();
        foreach ([$original, $saved] as $prior) {
            $this->lookup($prior)->assertOk()->assertHeader('X-Assistant-Record-Status', 'changed')->assertExactJson($prior);
        }
        $this->tenant();
        $purchase = Purchase::sole();
        self::assertNull($purchase->purchase_number);
        self::assertSame('00025', $purchase->vendor_invoice_number);
        self::assertFalse($purchase->paymentAllocations()->exists());
        self::assertSame($before, $effects());
        $posted = app(PostPurchaseAction::class)->execute($purchase, $this->owner);
        $this->lookup($latest)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($latest);
        $this->tenant();
        app(VoidPurchaseAction::class)->execute($posted, $this->owner, 'Correct supplier reference');
        $this->lookup($latest)->assertOk()->assertHeader('X-Assistant-Record-Status', 'cancelled')->assertExactJson($latest);
    }

    public function test_no_op_alias_duplicate_reference_and_identity_changes_are_rejected(): void
    {
        $source = $this->original()['operation_ref'];
        $this->original('00024');
        foreach ([[], ['lines' => [['product' => 'A4 paper', 'quantity' => '2.000000'] + self::LINE]],
            ['vendor_invoice_number' => '00024'], ['vendor' => 'Other'], ['document_locale' => 'ar'],
            ['lines' => [['unit_cost' => '1.001'] + self::LINE]], ['payment' => '1.00']] as $change) {
            $this->propose($source, $change)->assertUnprocessable();
        }
        $this->openSource($source)->assertOk()->assertJsonPath('terms.total', '2.04');
    }

    public function test_only_an_explicit_warehouse_change_is_allowed_and_cancellation_preserves_the_source(): void
    {
        $warehouse = Warehouse::create(['company_id' => $this->company->id, 'code' => 'WH-2',
            'name_en' => 'Second', 'name_ar' => 'الثاني', 'active' => true, 'is_default' => false,
            'is_transit' => false, 'created_by' => $this->owner->id]);
        $source = $this->original()['operation_ref'];
        $due = now($this->company->timezone)->addDays(7)->toDateString();
        $review = $this->propose($source, ['warehouse' => 'WH-2', 'due_date' => $due])->assertOk()
            ->assertJsonPath('terms.after.warehouse.id', $warehouse->public_id)->assertJsonPath('terms.after.form.due_date', $due)->json();
        $this->propose($source, ['due_date' => $due], $review)->assertUnprocessable();
        $saved = $this->api('amendments/confirm', $this->confirmation($review))->assertOk()->json();
        $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00024'])->assertUnprocessable();
        $next = $this->propose($saved['operation_ref'], ['warehouse' => 'WH-2'])->assertOk()->json();
        $this->api('amendments/cancel', self::EDIT + ['request_key' => (string) Str::uuid()]
            + Arr::only($next, ['operation_ref', 'review_ref', 'revision']))->assertOk()->assertJsonPath('state', 'cancelled');
        $this->openSource($saved['operation_ref'])->assertOk()->assertJsonPath('terms.form.due_date', $due);
    }

    public function test_explicit_default_can_be_cleared_only_with_an_actual_change(): void
    {
        $this->warehouse->update(['code' => 'WH-DEFAULT']);
        $source = $this->original()['operation_ref'];
        $this->propose($source, ['warehouse' => 'WH-DEFAULT'])->assertUnprocessable();
        $review = $this->propose($source, ['warehouse' => 'WH-DEFAULT', 'vendor_invoice_number' => '00024'])->assertOk()->json();
        $saved = $this->api('amendments/confirm', $this->confirmation($review))->assertOk()->json();
        $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00024'])->assertUnprocessable();
        $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00025'])->assertOk()
            ->assertJsonPath('terms.after.form.warehouse', null)->assertJsonPath('terms.after.warehouse.id', $this->warehouse->public_id);
    }

    public function test_a_committed_operation_from_another_workspace_cannot_be_opened_or_proposed(): void
    {
        $source = $this->original()['operation_ref'];
        DB::table('assistant_operations')->where('operation_ref', $source)->update(['workspace' => hash('sha256', 'other')]);
        $this->openSource($source)->assertForbidden()->assertJsonMissingPath('terms');
        $this->propose($source, ['vendor_invoice_number' => '00024'])->assertForbidden()->assertJsonMissingPath('terms');
    }

    public function test_failed_receipt_rolls_back_header_lines_and_predecessor_before_exact_retry(): void
    {
        $saved = $this->original();
        $review = $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00024'])->assertOk()->json();
        $event = $this->confirmation($review);
        $lines = DB::table('purchase_lines')->get()->toJson();
        $interrupt = true;
        DB::listen(static function ($query) use (&$interrupt): void {
            if ($interrupt && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $interrupt = false;
                throw new \RuntimeException;
            }
        });
        $this->api('amendments/confirm', $event)->assertStatus(500);
        self::assertFalse($interrupt);
        self::assertSame($lines, DB::table('purchase_lines')->get()->toJson());
        self::assertSame('00023', DB::table('purchases')->sole()->vendor_invoice_number);
        $this->assertDatabaseMissing('assistant_operations', ['draft_source_ref' => $saved['operation_ref']]);
        $this->lookup($saved)->assertOk()->assertHeader('X-Assistant-Record-Status', 'draft');
        $this->api('amendments/confirm', $event)->assertOk();
        self::assertSame('00024', DB::table('purchases')->sole()->vendor_invoice_number);
    }

    public function test_an_unexpected_frozen_response_blocks_every_edit_of_an_apparent_draft(): void
    {
        $saved = $this->original();
        $review = $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00024'])->assertOk()->json();
        DB::table('purchases')->where('company_id', $this->company->id)->update(['response_snapshot' => '{}']);
        $this->api('amendments/confirm', $this->confirmation($review))->assertConflict();
        $this->openSource($saved['operation_ref'])->assertUnprocessable()->assertJsonMissingPath('terms');
        $this->lookup($saved)->assertOk()->assertHeader('X-Assistant-Record-Status', 'changed')->assertExactJson($saved);
        self::assertSame('00023', DB::table('purchases')->sole()->vendor_invoice_number);
    }

    public function test_private_base_amount_drift_cannot_be_overwritten_or_reopened(): void
    {
        $saved = $this->original();
        $review = $this->propose($saved['operation_ref'], ['vendor_invoice_number' => '00024'])->assertOk()->json();
        DB::table('purchase_lines')->where('company_id', $this->company->id)->update(['line_total_base' => '2.040001']);
        $this->api('amendments/confirm', $this->confirmation($review))->assertConflict();
        $this->openSource($saved['operation_ref'])->assertUnprocessable()->assertJsonMissingPath('terms');
        $this->lookup($saved)->assertOk()->assertHeader('X-Assistant-Record-Status', 'changed')->assertExactJson($saved);
        self::assertSame('2.040001', DB::table('purchase_lines')->sole()->line_total_base);
    }

    public function test_changed_conversion_blocks_reordered_alias_revision_and_confirmation(): void
    {
        $source = $this->original()['operation_ref'];
        $this->tenant();
        $mapping = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $this->products[1]->id,
            'unit_id' => $this->products[2]->base_unit_id, 'conversion_to_base' => '10', 'active' => true]);
        $extra = ['product' => 'ST-302', 'unit_code' => 'test-box'] + self::LINE;
        $review = $this->propose($source, ['lines' => [self::LINE, $extra]])->assertOk()->json();
        $this->tenant();
        $mapping->update(['conversion_to_base' => '11']);
        $extra['product'] = 'College notebook';
        $this->propose($source, ['lines' => [$extra, self::LINE]], $review)->assertConflict();
        $this->api('amendments/confirm', $this->confirmation($review))->assertConflict();
        $this->openSource($source)->assertOk()->assertJsonPath('terms.total', '2.04');
    }

    public function test_source_snapshot_drift_blocks_even_a_replacement_line_list(): void
    {
        $source = $this->original()['operation_ref'];
        $review = $this->propose($source, ['lines' => [['product' => 'ST-302'] + self::LINE]])->assertOk()->json();
        $this->tenant();
        $this->products[0]->update(['name_ar' => 'ورق جديد']);
        $event = $this->confirmation($review);
        $this->api('amendments/confirm', $event)->assertConflict();
        $this->lookup($event + ['action' => 'purchase.edit'])->assertOk()->assertJsonPath('state', 'known_absent');
    }

    public function test_recovery_needs_current_cost_visibility_but_no_edit_grant_or_enabled_workflow(): void
    {
        $source = $this->original()['operation_ref'];
        $review = $this->propose($source, ['vendor_invoice_number' => '00024'])->assertOk()->json();
        $saved = $this->api('amendments/confirm', $this->confirmation($review))->assertOk()->json();
        $this->tenant();
        $role = $this->owner->roles()->firstOrFail();
        $role->revokePermissionTo('purchasing.purchase.edit_draft');
        $this->openSource($saved['operation_ref'])->assertForbidden();
        config(['assistant_platform.amendments_enabled' => false, 'assistant_platform.purchases_enabled' => false]);
        $this->lookup($saved)->assertOk()->assertHeader('X-Assistant-Record-Status', 'draft')->assertExactJson($saved);
        $this->tenant();
        $role->revokePermissionTo('purchasing.cost.view');
        $this->lookup($saved)->assertForbidden()->assertJsonMissingPath('record');
    }
}
