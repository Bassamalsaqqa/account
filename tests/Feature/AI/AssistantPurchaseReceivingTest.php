<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\VoidPurchaseAction;
use App\Actions\Purchasing\VoidPurchaseReturnAction;
use App\Models\DocumentSequence;
use App\Models\PostingBatch;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\Vendor;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPurchaseReceivingTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private const CREATE = ['protocol_version' => 1, 'purchase_version' => 1];

    private const EDIT = ['protocol_version' => 1, 'amendment_version' => 1];

    private const RECEIVE = ['protocol_version' => 1, 'receiving_version' => 1];

    private const LINE = ['product' => 'ST-301', 'unit_code' => null, 'quantity' => '2', 'unit_cost' => '1.02', 'tax_code' => null];

    private const FORM = ['vendor' => 'Paper', 'vendor_invoice_number' => '00023', 'warehouse' => null,
        'document_locale' => 'en', 'due_date' => null, 'lines' => [self::LINE]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.purchases_enabled' => true,
            'assistant_platform.amendments_enabled' => true, 'assistant_platform.receiving_enabled' => true]);
        Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper', 'name_ar' => 'Paper',
            'status' => 'active', 'created_by' => $this->owner->id]);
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
        $version = match ($review['action']) {
            'purchase.draft' => self::CREATE,
            'purchase.edit' => self::EDIT,
            'purchase.receive_unpaid' => self::RECEIVE,
            'purchase.return' => ['protocol_version' => 1, 'return_version' => 1],
            default => self::fail('Unexpected fixture variant.'),
        };
        $event = $version + ['request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()]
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

    /**
     * @param array<string,mixed> $choice
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function review(string $source, array $choice = ['received_in_full' => true]): TestResponse
    {
        return $this->api('receiving/prepare', self::RECEIVE + ['action' => 'purchase.receive_unpaid',
            'request_key' => (string) Str::uuid(), 'form' => ['source' => $source] + $choice]);
    }

    /**
     * @param array<string,mixed> $event
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function lookup(array $event): TestResponse
    {
        return $this->api('receiving/status', self::RECEIVE + ['lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }

    public function test_receipt_requires_explicit_full_delivery_and_current_post_authority(): void
    {
        $source = $this->original()['operation_ref'];
        foreach ([[], ['received_in_full' => false], ['received_in_full' => 1], ['received_in_full' => 'true'],
            ['received_in_full' => true, 'paid' => '1.00']] as $choice) {
            $this->review($source, $choice)->assertUnprocessable();
        }
        $event = $this->confirmation($this->review($source)->assertOk()->json());
        $this->tenant();
        $this->assistantOwnerRole()->revokePermissionTo('purchasing.purchase.post');
        $this->api('receiving/confirm', $event)->assertForbidden()->assertJsonMissingPath('record');
        self::assertNull(DB::table('purchases')->sole()->purchase_number);
    }

    public function test_source_receipt_and_supplier_snapshot_are_rechecked_at_confirmation(): void
    {
        $source = $this->original()['operation_ref'];
        $event = $this->confirmation($this->review($source)->assertOk()->json());
        $receipt = DB::table('assistant_operations')->where('operation_ref', $source);
        $saved = $receipt->value('sealed_receipt');
        $receipt->update(['sealed_receipt' => 'invalid']);
        $this->api('receiving/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $receipt->update(['sealed_receipt' => $saved]);
        DB::table('vendors')->where('company_id', $this->company->id)->where('name_en', 'Paper')->update(['phone' => '1234567']);
        $this->api('receiving/confirm', $event)->assertConflict();
        self::assertNull(DB::table('purchases')->sole()->purchase_number);
        self::assertSame(0, DB::table('stock_movements')->where('source_type', 'purchase')->count());
    }

    public function test_two_deliveries_require_fresh_valuation_and_remain_recoverable_after_payment(): void
    {
        $first = $this->original();
        $second = $this->original('00024');
        $review = $this->review($first['operation_ref'])->assertOk()->assertJsonPath('terms.received_in_full', true)
            ->assertJsonPath('terms.settlement', 'unpaid')->assertJsonPath('terms.paid', '0.00')
            ->assertJsonPath('terms.amount_due', '2.04')->assertJsonPath('terms.invoice.total', '2.04')->json();
        $stale = $this->confirmation($this->review($second['operation_ref'])->assertOk()->json());
        $event = $this->confirmation($review);
        $saved = $this->api('receiving/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonPath('record.id', $first['record']['id'])->assertJsonMissingPath('line_evidence')->json();
        $this->api('receiving/confirm', $event)->assertOk()->assertExactJson($saved);
        $this->api('receiving/confirm', $stale)->assertConflict();
        $next = $this->confirmation($this->review($second['operation_ref'])->assertOk()->json());
        $other = $this->api('receiving/confirm', $next)->assertOk()->assertJsonPath('record.id', $second['record']['id'])->json();
        self::assertNotSame($saved['record']['number'], $other['record']['number']);
        $this->tenant();
        self::assertSame(2, Purchase::count());
        self::assertSame(2, StockMovement::where('source_type', 'purchase')->count());
        self::assertSame(2, PostingBatch::where('source_type', 'purchase')->count());
        self::assertSame(0, DB::table('vendor_payments')->count());
        $purchase = Purchase::where('public_id', $first['record']['id'])->sole();
        self::assertTrue($purchase->calculateOutstanding()->isEqualTo('2.04'));
        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $purchase->vendor_id, 'money_account_id' => $this->cash->id, 'payment_method' => 'cash',
            'payment_date' => $purchase->purchase_date->toDateString(), 'amount' => '2.04', 'exchange_rate' => '1',
            'idempotency_key' => (string) Str::uuid(), 'allocations' => [['purchase_id' => $purchase->id, 'allocated_amount' => '2.04']],
        ]);
        self::assertTrue($purchase->refresh()->calculateOutstanding()->isZero());
        $role = $this->assistantOwnerRole();
        $role->revokePermissionTo('purchasing.purchase.post');
        config(['assistant_platform.receiving_enabled' => false]);
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($saved);
        $this->tenant();
        $role->revokePermissionTo('purchasing.cost.view');
        $this->lookup($event)->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_receiving_recovery_distinguishes_partial_return_and_checks_void_unit_cost(): void
    {
        config(['assistant_platform.inventory_enabled' => true, 'assistant_platform.returns_enabled' => true,
            'assistant_platform.purchase_returns_enabled' => true]);
        $event = $this->confirmation($this->review($this->original()['operation_ref'])->assertOk()->json());
        $saved = $this->api('receiving/confirm', $event)->assertOk()->json();
        $review = $this->api('returns/prepare', ['return_version' => 1, 'request_key' => (string) Str::uuid(),
            'action' => 'purchase.return', 'form' => ['purchase_number' => $saved['record']['number'],
                'sku' => 'ST-301', 'quantity' => '1', 'reason' => 'Unopened ream']])->assertOk()->json();
        $this->api('returns/confirm', $this->confirmation($review))->assertOk();
        $this->lookup($event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->tenant();
        $purchase = Purchase::sole();
        app(VoidPurchaseReturnAction::class)->execute($purchase->returns()->sole(), $this->owner, 'Wrong bill');
        $this->lookup($event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->tenant();
        app(VoidPurchaseAction::class)->execute($purchase, $this->owner, 'Duplicate delivery');
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        self::assertSame(1, DB::table('stock_movements')->where('source_type', 'purchase_void')
            ->update(['unit_cost_base' => '1.020001']));
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->api('receiving/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_void_after_lost_confirmation_preserves_receiving_and_requires_inverse_journal(): void
    {
        $event = $this->confirmation($this->review($this->original()['operation_ref'])->assertOk()->json());
        $saved = $this->api('receiving/confirm', $event)->assertOk()->json();
        $this->tenant();
        $this->travel(1)->minute();
        $purchase = app(VoidPurchaseAction::class)->execute(Purchase::sole(), $this->owner, 'Duplicate delivery');
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        $this->api('receiving/confirm', $event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        self::assertSame(1, DB::table('posting_batches')->where('reversal_of_id', $purchase->posting_batch_id)->count());
        self::assertSame(1, DB::table('stock_movements')->where('source_type', 'purchase_void')->count());
        self::assertSame(1, DB::table('posting_lines')->where('posting_batch_id', $purchase->void_posting_batch_id)
            ->where('line_number', 1)->update(['transaction_amount' => '2.040001']));
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_only_the_latest_edit_can_receive_free_stock_without_a_journal(): void
    {
        $original = $this->original();
        $source = $original['operation_ref'];
        $edit = $this->api('amendments/prepare', self::EDIT + ['action' => 'purchase.edit', 'request_key' => (string) Str::uuid(),
            'form' => ['source' => $source, 'proposed' => ['lines' => [['unit_cost' => '0.00'] + self::LINE]] + self::FORM]])->assertOk()->json();
        $latest = $this->api('amendments/confirm', $this->confirmation($edit))->assertOk()->json();
        $this->review($source)->assertConflict();
        $review = $this->review($latest['operation_ref'])->assertOk()->assertJsonPath('terms.amount_due', '0.00')->json();
        $saved = $this->api('receiving/confirm', $this->confirmation($review))->assertOk()
            ->assertJsonPath('record.id', $original['record']['id'])->json();
        $this->tenant();
        $purchase = Purchase::sole();
        self::assertNotEmpty($purchase->purchase_number);
        self::assertNull($purchase->posting_batch_id);
        self::assertSame(0, PostingBatch::where('source_type', 'purchase')->count());
        self::assertSame('2.000000', StockMovement::where('source_type', 'purchase')->sole()->quantity_delta_base);
        $this->lookup($saved)->assertOk()->assertExactJson($saved);
        $this->tenant();
        $void = app(VoidPurchaseAction::class)->execute($purchase, $this->owner, 'Free delivery cancelled');
        self::assertNull($void->void_posting_batch_id);
        $this->lookup($saved)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->lookup($saved)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
    }

    public function test_receipt_failure_rolls_back_all_effects_and_allows_exact_retry(): void
    {
        $event = $this->confirmation($this->review($this->original()['operation_ref'])->assertOk()->json());
        $this->tenant();
        $effects = fn () => [StockMovement::count(), PostingBatch::count(), DocumentSequence::orderBy('id')->pluck('next_number')->all(),
            DB::table('command_receipts')->count(), DB::table('inventory_cost_states')->orderBy('id')->get()->toJson()];
        $before = $effects();
        $interrupt = true;
        DB::listen(static function ($query) use (&$interrupt): void {
            if ($interrupt && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $interrupt = false;
                throw new \RuntimeException;
            }
        });
        $this->api('receiving/confirm', $event)->assertStatus(500);
        self::assertFalse($interrupt);
        $this->tenant();
        self::assertSame($before, $effects());
        self::assertTrue(Purchase::sole()->isDraft());
        $this->api('receiving/confirm', $event)->assertOk();
    }

    public function test_changed_or_missing_proof_never_returns_success_or_known_absence(): void
    {
        $source = $this->original()['operation_ref'];
        $event = $this->confirmation($this->review($source)->assertOk()->json());
        $this->api('receiving/confirm', $event)->assertOk();
        $command = DB::table('command_receipts')->where('idempotency_key', 'assistant-record:'.$event['request_key']);
        $stock = DB::table('stock_movements')->where('source_type', 'purchase');
        $batch = DB::table('posting_batches')->where('source_type', 'purchase')->sole();
        $journal = DB::table('posting_lines')->where('posting_batch_id', $batch->id)->where('line_number', 1);
        $draft = DB::table('assistant_operations')->where('operation_ref', $source);
        foreach ([[$stock, 'quantity_delta_base', '3.000000'], [$journal, 'debit_base', '3.00'],
            [$draft, 'sealed_receipt', 'invalid'], [$command, 'request_hash', str_repeat('0', 64)]] as [$query, $column, $value]) {
            $original = $query->value($column);
            $query->update([$column => $value]);
            $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record')->assertJsonMissingPath('state');
            $query->update([$column => $original]);
            $this->lookup($event)->assertOk();
        }
        $command->delete();
        $this->api('receiving/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('state');
    }
}
