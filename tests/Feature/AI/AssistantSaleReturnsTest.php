<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\VoidSalesReturnAction;
use App\Application\AI\Records\SaleReturnForm;
use App\Application\AI\Records\SaleReturns;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\SalesReturn;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantSaleReturnsTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
            'assistant_platform.returns_enabled' => true]);
        $this->context();
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,string> */
    private function form(string $quantity = '2'): array
    {
        return ['invoice_number' => (string) $this->priorInvoice->invoice_number, 'sku' => 'ST-301',
            'quantity' => $quantity, 'reason' => 'Unopened reams'];
    }

    private function prepareReturn(string $quantity = '2'): TestResponse
    {
        return $this->review('returns', 'sale.return', $this->form($quantity));
    }

    public function test_lost_ack_replays_one_restock_and_credit_and_tracks_ordinary_void(): void
    {
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $review = $this->prepareReturn()->assertOk()->assertJsonMissingPath('private')
            ->assertDontSee('cogs')->assertDontSee('cost')->assertDontSee('profit')
            ->assertJsonPath('terms.invoice.id', $this->priorInvoice->public_id)
            ->assertJsonPath('terms.customer.id', $this->customer->public_id)
            ->assertJsonPath('terms.product.id', $this->products[0]->public_id)
            ->assertJsonPath('terms.warehouse.id', $this->warehouse->public_id)
            ->assertJsonPath('terms.sold', '6.000000')->assertJsonPath('terms.returned', '0.000000')
            ->assertJsonPath('terms.remaining', '4.000000')->assertJsonPath('terms.quantity_base', '2.000000')
            ->assertJsonPath('terms.total', '48.00')->assertJsonPath('terms.outstanding_before', '144.00')
            ->assertJsonPath('terms.outstanding_after', '96.00')->assertJsonPath('terms.disposition', 'restock')->json();
        $event = $this->event($review, 'returns');
        $this->lookup($event, 'returns')->assertOk()->assertJsonPath('state', 'known_absent');
        $this->assertDatabaseCount('sales_returns', 0);
        $this->api('returns/confirm', $event)->assertOk();
        $receipt = $this->lookup($event, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertDontSee('cost')->assertDontSee('cogs')->json();
        $this->api('returns/confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->context();
        $return = SalesReturn::query()->sole();
        $key = 'assistant-record:'.$event['request_key'];
        $id = Ulid::fromBinary(substr(hash('sha256', 'assistant-sale-return-v1|'.$this->company->id.'|'.$key, true), 0, 16));
        self::assertSame((string) $id, $return->public_id);
        self::assertTrue(SaleReturns::hasEvidence($this->company->id, $key));
        self::assertFalse(SaleReturns::hasEvidence($this->company->id, $key.'-other'));
        self::assertEquals(['id' => $return->public_id, 'number' => $return->return_number], $receipt['record']);
        self::assertSame('96.000000', (string) $this->priorInvoice->fresh()->calculateOutstanding());
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'sales_return', 'source_id' => $return->id,
            'quantity_delta_base' => '2.000000', 'value_delta_base' => '8.000000']);
        $this->assertDatabaseCount('customer_payments', 0);
        app(VoidSalesReturnAction::class)->execute($return, $this->owner, 'Wrong invoice');
        self::assertSame('144.000000', (string) $this->priorInvoice->fresh()->calculateOutstanding());
        config(['assistant_platform.returns_enabled' => false]);
        $this->lookup($event, 'returns')->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'void');
        $this->api('returns/confirm', $event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'void');
    }

    public function test_revising_only_the_reason_preserves_credit_and_retires_the_original_approval(): void
    {
        $first = $this->prepareReturn()->assertOk()->json();
        $form = ['reason' => 'عبوتان مغلقتان'] + $this->form();
        $request = ['return_version' => 1, 'request_key' => (string) Str::uuid(), 'action' => 'sale.return', 'form' => $form]
            + Arr::only($first, ['operation_ref', 'review_ref', 'revision']);
        $next = $this->api('returns/revise', $request)->assertOk()->assertJsonPath('revision', $first['revision'] + 1)->json();
        self::assertEquals(['form' => $form] + $first['terms'], $next['terms']);
        self::assertNotSame($first['review_digest'], $next['review_digest']);
        $this->api('returns/revise', $request)->assertOk()->assertExactJson($next);
        $this->api('returns/confirm', $this->event($first, 'returns'))->assertConflict();
        $this->assertDatabaseCount('sales_returns', 0);

        $this->api('returns/confirm', $this->event($next, 'returns'))->assertOk();
        $this->assertDatabaseHas('sales_returns', ['reason' => $form['reason'], 'grand_total_currency' => '48.000000']);
        $this->assertDatabaseCount('sales_returns', 1);
    }

    public function test_collection_during_review_blocks_unfunded_credit(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'money_account_id' => $this->cash->id, 'payment_date' => now($this->company->timezone)->toDateString(),
            'payment_method' => 'cash', 'amount' => '120.00', 'exchange_rate' => '1', 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['sales_invoice_id' => $this->priorInvoice->id, 'allocated_amount' => '120.00']],
        ]);
        $this->api('returns/confirm', $event)->assertConflict();
        $this->prepareReturn()->assertUnprocessable();
        $this->prepareReturn('1')->assertOk()->assertJsonPath('terms.outstanding_after', '0.00');
        $this->assertDatabaseCount('sales_returns', 0);
    }

    public function test_delivery_failure_rolls_back_all_effects_and_permits_exact_retry(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $effects = static function (): array {
            $rows = [];
            foreach (['sales_returns', 'sales_return_lines', 'sales_return_lot_allocations', 'document_sequences',
                'stock_movements', 'inventory_balances', 'inventory_cost_states', 'posting_batches', 'posting_lines'] as $table) {
                $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
            }

            return $rows;
        };
        $before = $effects();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->api('returns/confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($before, $effects());
        $this->lookup($event, 'returns')->assertOk()->assertJsonPath('state', 'known_absent');
        $this->api('returns/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
    }

    public function test_stale_review_and_cumulative_overreturn_cannot_create_another_draft(): void
    {
        $first = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $second = $this->event($this->prepareReturn('5')->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $first)->assertOk();
        $this->api('returns/confirm', $second)->assertConflict();
        $this->prepareReturn('5')->assertUnprocessable();
        $this->prepareReturn('4')->assertOk()->assertJsonPath('terms.returned', '2.000000')
            ->assertJsonPath('terms.outstanding_after', '0.00')->assertJsonPath('terms.remaining', '0.000000');
        $this->assertDatabaseCount('sales_returns', 1);
    }

    public function test_another_sale_changes_stock_and_requires_fresh_review(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->invoice('24', '1', 'ILS', ['warehouse_id' => $this->warehouse->id,
            'issue_date' => now($this->company->timezone)->toDateString(),
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper', 'quantity' => '1', 'unit_price' => '24']]]);
        $this->api('returns/confirm', $event)->assertConflict();
        $this->assertDatabaseCount('sales_returns', 0);
        $this->prepareReturn()->assertOk()->assertJsonPath('terms.outstanding_before', '144.00');
    }

    public function test_native_approval_rechecks_stock_gate_before_posting(): void
    {
        config(['mobile.enabled' => true, 'mobile.v2_enabled' => true, 'mobile.merchant_api_enabled' => true]);
        $device = (string) Str::uuid();
        MobileDevice::create(['user_id' => $this->owner->id, 'device_id' => $device,
            'device_name' => 'Synthetic counter', 'platform' => 'android', 'app_version' => '2.0.0']);
        $token = 'st_m_test_'.bin2hex(random_bytes(32));
        MobileAccessToken::create(['token_hash' => hash('sha256', $token), 'device_id' => $device,
            'user_id' => $this->owner->id, 'company_id' => $this->company->id, 'password_epoch' => $this->owner->fresh()->mobilePasswordEpoch(),
            'expires_at' => now()->addHour()]);
        auth()->forgetGuards();
        app(CompanyContext::class)->clear(true);
        $url = 'https://localhost/api/mobile/assistant/v1/companies/'.$this->company->public_id.'/returns/';
        $review = $this->withToken($token)->postJson($url.'prepare', ['protocol_version' => 1, 'return_version' => 1,
            'request_key' => (string) Str::uuid(), 'action' => 'sale.return', 'form' => $this->form()])->assertOk()->json();
        $event = $this->event($review, 'returns');
        config(['assistant_platform.inventory_enabled' => false]);
        $this->withToken($token)->postJson($url.'confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('sales_returns', 0);
        config(['assistant_platform.inventory_enabled' => true]);
        $this->withToken($token)->postJson($url.'confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('sales_returns', 1);
    }

    public function test_wrong_invoice_sku_or_revoked_grant_cannot_approve(): void
    {
        $this->review('returns', 'sale.return', ['sku' => 'ST-302'] + $this->form())->assertUnprocessable();
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.return.post');
        $this->api('returns/confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('sales_returns', 0);
    }

    public function test_mismatched_journal_cannot_supply_a_receipt(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        DB::table('posting_batches')->where('source_type', 'sales_return')->update(['source_id' => 99999]);
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_recovery_requires_matching_creator_and_current_stock_view(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        $this->context();
        $other = User::factory()->create();
        $row = DB::table('sales_returns')->where('company_id', $this->company->id);
        self::assertSame(1, $row->update(['created_by' => $other->id]));
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
        self::assertSame(1, $row->update(['created_by' => $this->owner->id]));
        $this->context();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.stock.view');
        $this->lookup($event, 'returns')->assertForbidden()->assertJsonMissingPath('record');
        $this->api('returns/confirm', $event)->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_closed_form_rejects_padding_bidi_or_unrepresentable_quantities(): void
    {
        foreach ([['quantity' => 1], ['quantity' => '00.5'], ['quantity' => '0'], ['quantity' => '1.0000001'],
            ['sku' => ' ST-301'], ['invoice_number' => "INV\u{202e}"], ['reason' => "a\nb"], ['refund' => true]] as $change) {
            try {
                SaleReturnForm::normalize($change + $this->form());
                self::fail('Invalid return accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
