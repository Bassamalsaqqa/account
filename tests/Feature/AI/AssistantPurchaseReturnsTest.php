<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Expenses\ReverseExpenseAction;
use App\Actions\Purchasing\AllocateLandedCostAction;
use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\PostPurchaseAction;
use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Purchasing\VoidPurchaseReturnAction;
use App\Application\AI\Records\PurchaseReturnForm;
use App\Application\AI\Records\PurchaseReturns;
use App\Models\ExpenseCategory;
use App\Models\LedgerAccount;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantPlatformFixture;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantPurchaseReturnsTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
    use RefreshDatabase;

    private Purchase $bill;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.inventory_enabled' => true,
            'assistant_platform.returns_enabled' => true, 'assistant_platform.purchases_enabled' => true,
            'assistant_platform.purchase_returns_enabled' => true]);
        $this->context();
        $this->vendor = Vendor::create(['company_id' => $this->company->id, 'name_en' => 'Paper', 'name_ar' => 'Paper',
            'status' => 'active', 'created_by' => $this->owner->id]);
        $this->bill = $this->postBill('EXT-123');
    }

    private function postBill(string $reference, ?TaxRate $tax = null): Purchase
    {
        return app(PostPurchaseAction::class)->execute($this->draftBill($reference, $tax), $this->owner);
    }

    private function draftBill(string $reference, ?TaxRate $tax = null, ?int $mapping = null): Purchase
    {
        return app(CreatePurchaseDraftAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'warehouse_id' => $this->warehouse->id, 'vendor_invoice_number' => $reference,
            'purchase_date' => now($this->company->timezone)->toDateString(), 'currency_code' => 'ILS',
            'exchange_rate' => '1', 'document_locale' => 'en',
            'lines' => [['product_id' => $this->products[0]->id, 'product_unit_id' => $mapping,
                'quantity' => '6', 'unit_cost' => '4', 'tax_rate_id' => $tax?->id]],
        ]);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,string> */
    private function form(string $quantity = '2'): array
    {
        return ['purchase_number' => (string) $this->bill->purchase_number, 'sku' => 'ST-301',
            'quantity' => $quantity, 'reason' => 'Unopened reams'];
    }

    private function prepareReturn(string $quantity = '2'): TestResponse
    {
        return $this->review('returns', 'purchase.return', $this->form($quantity));
    }

    public function test_lost_ack_replays_one_supplier_return_and_credit_and_tracks_ordinary_void(): void
    {
        $this->owner->roles()->firstOrFail()->revokePermissionTo('inventory.cost.view');
        $review = $this->prepareReturn()->assertOk()->assertJsonMissingPath('private')
            ->assertDontSee('cogs')->assertDontSee('cost')->assertDontSee('profit')
            ->assertJsonPath('terms.purchase.id', $this->bill->public_id)
            ->assertJsonPath('terms.vendor.id', $this->vendor->public_id)
            ->assertJsonPath('terms.product.id', $this->products[0]->public_id)
            ->assertJsonPath('terms.warehouse.id', $this->warehouse->public_id)
            ->assertJsonPath('terms.purchased', '6.000000')->assertJsonPath('terms.returned', '0.000000')
            ->assertJsonPath('terms.remaining', '4.000000')->assertJsonPath('terms.quantity_base', '2.000000')
            ->assertJsonPath('terms.total', '8.00')->assertJsonPath('terms.outstanding_before', '24.00')
            ->assertJsonPath('terms.outstanding_after', '16.00')->assertJsonPath('terms.disposition', 'supplier_return')->json();
        $event = $this->event($review, 'returns');
        $this->lookup($event, 'returns')->assertOk()->assertJsonPath('state', 'known_absent');
        $this->assertDatabaseCount('purchase_returns', 0);
        $this->api('returns/confirm', $event)->assertOk();
        $receipt = $this->lookup($event, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertDontSee('cost')->assertDontSee('cogs')->json();
        $this->api('returns/confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->context();
        $return = PurchaseReturn::query()->sole();
        $key = 'assistant-record:'.$event['request_key'];
        $id = Ulid::fromBinary(substr(hash('sha256', 'assistant-purchase-return-v1|'.$this->company->id.'|'.$key, true), 0, 16));
        self::assertSame((string) $id, $return->public_id);
        self::assertTrue(PurchaseReturns::hasEvidence($this->company->id, $key));
        self::assertFalse(PurchaseReturns::hasEvidence($this->company->id, $key.'-other'));
        self::assertEquals(['id' => $return->public_id, 'number' => $return->return_number], $receipt['record']);
        self::assertSame('16.000000', (string) $this->bill->fresh()->calculateOutstanding());
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'purchase_return', 'source_id' => $return->id,
            'quantity_delta_base' => '-2.000000', 'value_delta_base' => '-8.000000']);
        $this->assertDatabaseCount('vendor_payments', 0);
        app(VoidPurchaseReturnAction::class)->execute($return, $this->owner, 'Wrong bill');
        self::assertSame('24.000000', (string) $this->bill->fresh()->calculateOutstanding());
        config(['assistant_platform.purchase_returns_enabled' => false]);
        $this->lookup($event, 'returns')->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'void');
        $this->api('returns/confirm', $event)->assertOk()->assertExactJson($receipt)->assertHeader('X-Assistant-Record-Status', 'void');
        DB::table('stock_movements')->where('source_type', 'purchase_return_void')->update(['value_delta_base' => '7.00']);
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_inactive_then_deleted_vendor_requires_fresh_review_and_remains_recoverable(): void
    {
        $this->vendor->update(['status' => 'inactive']);
        $first = $this->confirmAndRecover('2', '2.000000', '8.00');
        $stale = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->vendor->delete();
        $this->api('returns/confirm', $stale)->assertConflict();
        $this->confirmAndRecover('4', '4.000000', '16.00');
        $this->lookup($first, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('purchase_returns', 2);
    }

    /** @return array<string,mixed> */
    private function confirmAndRecover(string $quantity, string $base, string $total): array
    {
        $review = $this->prepareReturn($quantity)->assertOk()->assertJsonPath('terms.vendor.id', $this->vendor->public_id)
            ->assertJsonPath('terms.quantity_base', $base)->assertJsonPath('terms.total', $total)->json();
        $event = $this->event($review, 'returns');
        $receipt = $this->api('returns/confirm', $event)->assertOk()->json();
        $this->lookup($event, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')->assertExactJson($receipt);

        return $event;
    }

    public function test_retired_carton_uses_received_ratio_for_partial_and_residual_whole_reams(): void
    {
        $carton = Unit::where('company_id', $this->company->id)->where('code', 'carton')->sole();
        $mapping = app(ProductCatalogService::class)->addOrUpdateAlternateUnit($this->products[0], $carton->id, '12', false, false);
        $this->bill = app(PostPurchaseAction::class)->execute($this->draftBill('EXT-BOX', mapping: $mapping->id), $this->owner);
        $mapping->update(['active' => false]);
        $this->prepareReturn('0.1')->assertUnprocessable();
        $first = $this->confirmAndRecover('0.5', '6.000000', '2.00');
        $this->confirmAndRecover('5.5', '66.000000', '22.00');
        $this->lookup($first, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseHas('purchase_return_lines', ['product_unit_id' => $mapping->id, 'quantity_base' => '66.000000',
            'unit_conversion_ratio' => '12.000000', 'inventory_value_removed_base' => '22.000000']);
        $this->prepareReturn('1')->assertUnprocessable();
        DB::table('stock_movements')->where('source_type', 'purchase')->where('source_id', $this->bill->id)
            ->update(['conversion_to_base' => '10']);
        $this->lookup($first, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_only_cancelled_draft_freight_allows_return_and_recovery(): void
    {
        $today = now($this->company->timezone)->toDateString();
        $category = ExpenseCategory::where('company_id', $this->company->id)->where('code', 'delivery')->sole();
        foreach ([false, true] as $cancel) {
            $this->context();
            $draft = $this->draftBill($cancel ? 'EXT-CANCEL' : 'EXT-FREIGHT');
            $expense = app(PostExpenseAction::class)->execute($this->company, $this->owner, [
                'category_id' => $category->id, 'expense_date' => $today, 'classification' => 'landed_cost',
                'description' => 'Freight', 'currency_code' => 'ILS', 'amount' => '3.00', 'exchange_rate' => '1',
                'payment_method' => 'cash', 'money_account_id' => $this->cash->id, 'idempotency_key' => (string) Str::uuid(),
            ]);
            $allocation = app(AllocateLandedCostAction::class)->execute($draft, $expense, 'value', $this->owner)->sole();
            if ($cancel) {
                app(ReverseExpenseAction::class)->execute($expense, $this->owner, 'Cancelled freight', $today);
            }
            $this->bill = app(PostPurchaseAction::class)->execute($draft, $this->owner);
            if (! $cancel) {
                $this->prepareReturn()->assertUnprocessable();

                continue;
            }
            $this->assertDatabaseHas('landed_cost_allocations', ['id' => $allocation->id, 'status' => 'cancelled']);
            $event = $this->confirmAndRecover('2', '2.000000', '8.00');
            DB::table('landed_cost_allocations')->where('id', $allocation->id)->update(['cancelled_at' => null]);
            $this->prepareReturn()->assertUnprocessable();
            $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
        }
    }

    public function test_revision_preserves_historical_tax_and_requires_the_new_approval(): void
    {
        $account = LedgerAccount::where('company_id', $this->company->id)->where('system_key', 'tax_input')->sole();
        $tax = TaxRate::create(['company_id' => $this->company->id, 'code' => 'RET16', 'name_ar' => 'ضريبة', 'name_en' => 'Tax',
            'rate' => '16.000000', 'calculation' => 'exclusive', 'purchase_tax_account_id' => $account->id, 'active' => true]);
        $this->bill = $this->postBill('EXT-124', $tax);
        $first = $this->prepareReturn()->assertOk()->assertJsonPath('terms.tax', '1.28')->json();
        $revised = $this->api('returns/revise', ['return_version' => 1, 'action' => 'purchase.return',
            'request_key' => (string) Str::uuid(), 'form' => $this->form('3')] + Arr::only($first, ['operation_ref', 'review_ref', 'revision']))
            ->assertOk()->assertJsonPath('terms.tax', '1.92')->assertJsonPath('terms.total', '13.92')->json();
        $this->api('returns/confirm', $this->event($first, 'returns'))->assertConflict();
        $this->api('returns/confirm', $this->event($revised, 'returns'))->assertOk();
        $this->assertDatabaseHas('purchase_return_lines', ['purchase_tax_account_id' => $account->id,
            'line_tax_base' => '1.920000', 'inventory_value_removed_base' => '12.000000']);
        $this->assertDatabaseCount('purchase_returns', 1);
    }

    public function test_payment_during_review_blocks_unfunded_credit(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        app(PostVendorPaymentAction::class)->execute($this->company, $this->owner, [
            'vendor_id' => $this->vendor->id, 'money_account_id' => $this->cash->id, 'payment_date' => now($this->company->timezone)->toDateString(),
            'payment_method' => 'cash', 'amount' => '20.00', 'exchange_rate' => '1', 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['purchase_id' => $this->bill->id, 'allocated_amount' => '20.00']],
        ]);
        $this->api('returns/confirm', $event)->assertConflict();
        $this->prepareReturn()->assertUnprocessable();
        $this->prepareReturn('1')->assertOk()->assertJsonPath('terms.outstanding_after', '0.00');
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_delivery_failure_rolls_back_all_effects_and_permits_exact_retry(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $effects = static function (): array {
            $rows = [];
            foreach (['purchase_returns', 'purchase_return_lines', 'purchase_return_allocations', 'document_sequences',
                'inventory_operations', 'stock_movements', 'inventory_balances', 'inventory_cost_states', 'posting_batches', 'posting_lines'] as $table) {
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
        $remaining = $this->prepareReturn('4')->assertOk()->assertJsonPath('terms.returned', '2.000000')
            ->assertJsonPath('terms.outstanding_after', '0.00')->assertJsonPath('terms.remaining', '0.000000')->json();
        $this->api('returns/confirm', $this->event($remaining, 'returns'))->assertOk();
        $this->prepareReturn('1')->assertUnprocessable();
        $this->lookup($first, 'returns')->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('purchase_returns', 2);
    }

    public function test_another_sale_changes_stock_and_requires_fresh_review(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->invoice('24', '1', 'ILS', ['warehouse_id' => $this->warehouse->id,
            'issue_date' => now($this->company->timezone)->toDateString(),
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper', 'quantity' => '1', 'unit_price' => '24']]]);
        $this->api('returns/confirm', $event)->assertConflict();
        $this->assertDatabaseCount('purchase_returns', 0);
        $this->prepareReturn()->assertOk()->assertJsonPath('terms.outstanding_before', '24.00');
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
            'request_key' => (string) Str::uuid(), 'action' => 'purchase.return', 'form' => $this->form()])->assertOk()->json();
        $event = $this->event($review, 'returns');
        config(['assistant_platform.purchases_enabled' => false]);
        $this->withToken($token)->postJson($url.'confirm', $event)->assertForbidden();
        config(['assistant_platform.purchases_enabled' => true, 'assistant_platform.inventory_enabled' => false]);
        $this->withToken($token)->postJson($url.'confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('purchase_returns', 0);
        config(['assistant_platform.inventory_enabled' => true]);
        $this->withToken($token)->postJson($url.'confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->assertDatabaseCount('purchase_returns', 1);
    }

    public function test_wrong_bill_sku_or_revoked_grant_cannot_approve(): void
    {
        $this->review('returns', 'purchase.return', ['purchase_number' => 'EXT-123'] + $this->form())->assertUnprocessable();
        $this->review('returns', 'purchase.return', ['sku' => 'ST-302'] + $this->form())->assertUnprocessable();
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.return.manage');
        $this->api('returns/confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_another_shop_cannot_review_or_recover_the_bill(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        app(CompanyContext::class)->clear(true);
        $this->salesFixtures();
        AssistantPlatformFixture::enable($this->company);
        $this->startAssistantSession();
        $this->prepareReturn()->assertUnprocessable()->assertDontSee($this->bill->public_id);
        $this->lookup($event, 'returns')->assertForbidden()->assertJsonMissingPath('record');
        $this->api('returns/confirm', $event)->assertForbidden()->assertJsonMissingPath('record');
        $this->assertDatabaseCount('purchase_returns', 1);
    }

    public function test_switch_is_strict_and_rechecked_before_new_work(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        config(['assistant_platform.purchase_returns_enabled' => 'true']);
        $this->prepareReturn()->assertForbidden();
        $this->api('returns/confirm', $event)->assertForbidden();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_staged_bill_or_fractional_ream_cannot_be_returned(): void
    {
        $this->prepareReturn('0.5')->assertUnprocessable();
        DB::table('purchases')->where('id', $this->bill->id)->update(['is_staged' => true]);
        $this->prepareReturn()->assertUnprocessable();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_remapped_sku_cannot_supply_the_source(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->context();
        $this->products[0]->update(['sku' => 'REPLACED']);
        $this->products[1]->update(['sku' => 'ST-301']);
        $this->api('returns/confirm', $event)->assertConflict();
        $this->prepareReturn()->assertUnprocessable();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_stock_shortage_rejects_even_a_commercially_valid_return(): void
    {
        $this->invoice('24', '1', 'ILS', ['warehouse_id' => $this->warehouse->id,
            'issue_date' => now($this->company->timezone)->toDateString(),
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper', 'quantity' => '49', 'unit_price' => '24']]]);
        $this->prepareReturn()->assertUnprocessable();
        $this->prepareReturn('1')->assertOk();
        $this->assertDatabaseCount('purchase_returns', 0);
    }

    public function test_missing_stock_value_or_wrong_price_prevents_recovery(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        $line = DB::table('purchase_return_lines')->sole();
        $movement = DB::table('stock_movements')->where('id', $line->stock_movement_id);
        $movement->update(['value_delta_base' => '0']);
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
        $movement->update(['value_delta_base' => '-8.000000']);
        DB::table('purchase_return_lines')->where('id', $line->id)->update(['unit_cost' => '5']);
        $this->api('returns/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->assertDatabaseCount('purchase_returns', 1);
    }

    public function test_mismatched_journal_cannot_supply_a_receipt(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        DB::table('posting_batches')->where('source_type', 'purchase_return')->update(['source_id' => 99999]);
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_recovery_requires_matching_creator_and_current_cost_view(): void
    {
        $event = $this->event($this->prepareReturn()->assertOk()->json(), 'returns');
        $this->api('returns/confirm', $event)->assertOk();
        $this->context();
        $other = User::factory()->create();
        $row = DB::table('purchase_returns')->where('company_id', $this->company->id);
        self::assertSame(1, $row->update(['created_by' => $other->id]));
        $this->lookup($event, 'returns')->assertStatus(503)->assertJsonMissingPath('record');
        self::assertSame(1, $row->update(['created_by' => $this->owner->id]));
        $this->context();
        $this->owner->roles()->firstOrFail()->revokePermissionTo('purchasing.cost.view');
        $this->lookup($event, 'returns')->assertForbidden()->assertJsonMissingPath('record');
        $this->api('returns/confirm', $event)->assertForbidden()->assertJsonMissingPath('record');
    }

    public function test_closed_form_rejects_padding_bidi_or_unrepresentable_quantities(): void
    {
        foreach ([['quantity' => 1], ['quantity' => '00.5'], ['quantity' => '0'], ['quantity' => '1.0000001'],
            ['sku' => ' ST-301'], ['purchase_number' => "INV\u{202e}"], ['reason' => "a\nb"], ['refund' => true]] as $change) {
            try {
                PurchaseReturnForm::normalize($change + $this->form());
                self::fail('Invalid return accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
