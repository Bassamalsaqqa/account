<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\VoidSalesInvoiceAction;
use App\Actions\Sales\VoidSalesReturnAction;
use App\Application\AI\Records\RecordWorkflows;
use App\Models\CompanyMobileSetting;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantInvoicePostingTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
    }

    private function context(): void
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
    }

    /** @return array<string,mixed> */
    private function effects(): array
    {
        $effects = [];
        foreach (['sales_invoices', 'sales_invoice_lines', 'document_sequences', 'command_receipts', 'stock_movements',
            'inventory_balances', 'inventory_cost_states', 'posting_batches', 'posting_lines', 'customer_payments', 'customer_payment_allocations'] as $table) {
            $effects[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $effects;
    }

    public function test_only_the_reviewed_invoice_is_numbered_and_later_collection_does_not_change_the_receipt(): void
    {
        $this->customer->update(['credit_limit' => '10']);
        $draft = $this->draft();
        $before = $this->effects();
        $review = $this->posting($draft)->assertOk()->assertJsonPath('terms.source.id', $draft['record']['id'])
            ->assertJsonPath('terms.source.operation_ref', $draft['operation_ref'])->assertJsonPath('terms.source.number', null)
            ->assertJsonPath('terms.settlement', 'deferred')->assertJsonPath('terms.paid', '0.00')->assertJsonPath('terms.amount_due', '50.00')
            ->assertJsonPath('terms.invoice.customer.id', $this->customer->public_id)
            ->assertJsonPath('terms.invoice.warehouse.id', $this->warehouse->public_id)
            ->assertJsonPath('terms.invoice.lines.0.quantity', '2')
            ->assertJsonPath('terms.warnings', ['credit_limit_exceeded', 'no_due_date'])
            ->assertJsonMissingPath('private')->assertDontSee('confirmation_token')->assertDontSee('cogs')->json();
        $event = $this->event($review);
        $competing = $this->event($this->posting($draft)->assertOk()->json());
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        self::assertSame($before, $this->effects());
        $saved = $this->api('posting/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonMissingPath('terms')->assertJsonMissingPath('line_evidence')->assertJsonPath('record.id', $draft['record']['id'])->json();
        $this->context();
        $invoice = SalesInvoice::where('public_id', $saved['record']['id'])->sole();
        self::assertNotEmpty($invoice->invoice_number);
        self::assertSame($invoice->invoice_number, $saved['record']['number']);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseHas('command_receipts', ['idempotency_key' => RecordWorkflows::key($event['request_key']),
            'action' => 'sales_invoice.execute', 'target_invoice_id' => $invoice->id, 'sales_invoice_id' => $invoice->id]);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'sales_invoice', 'source_id' => $invoice->id, 'quantity_delta_base' => '-2.000000']);
        $this->assertDatabaseHas('posting_lines', ['posting_batch_id' => $invoice->posting_batch_id, 'line_number' => 1, 'debit_base' => '50.000000']);
        $after = $this->effects();
        $this->api('posting/confirm', $competing)->assertConflict();
        $this->api('posting/confirm', $event)->assertOk()->assertExactJson($saved);
        self::assertSame($after, $this->effects());

        $this->context();
        app(PostCustomerPaymentAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'money_account_id' => $this->cash->id, 'payment_date' => now($this->company->timezone)->toDateString(),
            'payment_method' => 'cash', 'amount' => '50.00', 'exchange_rate' => '1', 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['sales_invoice_id' => $invoice->id, 'allocated_amount' => '50.00']],
        ]);
        self::assertTrue($invoice->calculateOutstanding()->isZero());
        $this->customer->update(['name_en' => 'Renamed customer']);
        config(['assistant_platform.posting_enabled' => false]);
        $this->lookup($event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'posted');
    }

    public function test_sale_recovery_distinguishes_partial_return_from_later_invoice_void(): void
    {
        config(['assistant_platform.inventory_enabled' => true, 'assistant_platform.returns_enabled' => true]);
        $event = $this->event($this->posting($this->draft())->assertOk()->json());
        $saved = $this->api('posting/confirm', $event)->assertOk()->json();
        $review = $this->review('returns', 'sale.return', ['invoice_number' => $saved['record']['number'],
            'sku' => 'ST-301', 'quantity' => '1', 'reason' => 'Unopened ream'])->assertOk()->json();
        $this->api('returns/confirm', $this->event($review, 'returns'))->assertOk();
        $this->lookup($event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->context();
        $invoice = SalesInvoice::where('public_id', $saved['record']['id'])->sole();
        app(VoidSalesReturnAction::class)->execute($invoice->returns()->sole(), $this->owner, 'Wrong invoice');
        $this->lookup($event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'posted');
        $this->context();
        app(VoidSalesInvoiceAction::class)->execute($invoice, $this->owner, 'Duplicate order');
        $before = $this->effects();
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        self::assertSame($before, $this->effects());
        self::assertSame(1, DB::table('stock_movements')->where('source_type', 'sales_return')->update(['quantity_delta_base' => '1.000001']));
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_void_after_lost_confirmation_preserves_the_sale_and_requires_inverse_stock(): void
    {
        $event = $this->event($this->posting($this->draft())->assertOk()->json());
        $saved = $this->api('posting/confirm', $event)->assertOk()->json();
        $this->context();
        $invoice = SalesInvoice::where('public_id', $saved['record']['id'])->sole();
        $this->travel(1)->minute();
        app(VoidSalesInvoiceAction::class)->execute($invoice, $this->owner, 'Duplicate order');
        $before = $this->effects();
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->withHeader('X-Assistant-Receipt-Lifecycle', '1');
        $this->lookup($event)->assertOk()->assertHeader('X-Assistant-Receipt-Lifecycle', '1')->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        $this->api('posting/confirm', $event)->assertOk()->assertExactJson($saved)->assertHeader('X-Assistant-Record-Status', 'void');
        self::assertSame($before, $this->effects());
        self::assertSame(1, DB::table('stock_movements')->where(['source_type' => 'sales_invoice_void', 'source_id' => $invoice->id])
            ->update(['quantity_delta_base' => '1.999999']));
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_command_history_is_limited_to_this_key_and_invoice(): void
    {
        $receipts = [];
        foreach (['1', '2'] as $quantity) {
            $draft = $this->draft($quantity);
            $event = $this->event($this->posting($draft)->assertOk()->json());
            $saved = $this->api('posting/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
                ->assertJsonPath('record.id', $draft['record']['id'])->json();
            $receipts[] = [$event, $saved];
        }
        self::assertNotSame($receipts[0][1]['record']['number'], $receipts[1][1]['record']['number']);
        foreach ($receipts as [$event, $saved]) {
            $this->lookup($event)->assertOk()->assertExactJson($saved);
            $this->api('posting/confirm', $event)->assertOk()->assertExactJson($saved);
        }
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_latest_edit_preserves_fractional_price_tax_and_due_date(): void
    {
        TaxRate::create(['company_id' => $this->company->id, 'code' => 'VAT', 'name_ar' => 'VAT',
            'active' => true, 'calculation' => 'exclusive', 'rate' => '16']);
        $draft = $this->draft(price: '10.01', tax: 'VAT', due: now($this->company->timezone)->addDay()->toDateString());
        $review = $this->posting($draft)->assertOk()->json();
        $form = $review['terms']['invoice']['form'];
        $form['lines'][0]['quantity'] = '3';
        $edit = $this->review('drafts', 'sale.edit', ['source' => $draft['operation_ref'], 'proposed' => $form])->assertOk()->json();
        $edited = $this->api('drafts/confirm', $this->event($edit, 'drafts'))->assertOk()->json();
        $this->api('posting/confirm', $this->event($review))->assertConflict();
        $this->posting($draft)->assertConflict();
        $current = $this->posting($edited)->assertOk()->assertJsonPath('terms.amount_due', '34.83')
            ->assertJsonPath('terms.warnings', [])->assertJsonPath('terms.invoice.tax_amount', '4.80')->json();
        $this->api('posting/confirm', $this->event($current))->assertOk()->assertJsonPath('record.id', $draft['record']['id']);
    }

    public function test_blockers_and_stale_credit_stock_and_price_authority_never_number_the_draft(): void
    {
        $this->posting($this->draft('45'))->assertUnprocessable();
        $draft = $this->draft(price: '24.99');
        $event = $this->event($this->posting($draft)->assertOk()->json());
        $this->context();
        $this->customer->update(['credit_limit' => '1']);
        $this->api('posting/confirm', $event)->assertConflict();
        $next = $this->event($this->posting($draft)->assertOk()->json());
        $this->context();
        $this->invoice('25', '1', 'ILS', ['warehouse_id' => $this->warehouse->id, 'issue_date' => now($this->company->timezone)->toDateString(),
            'lines' => [['product_id' => $this->products[0]->id, 'item_description' => 'A4 paper', 'quantity' => '1', 'unit_price' => '25']]]);
        $this->api('posting/confirm', $next)->assertConflict();
        $latest = $this->event($this->posting($draft)->assertOk()->json());
        $this->context();
        CompanyMobileSetting::updateOrCreate(['company_id' => $this->company->id], ['walk_in_customer_id' => $this->customer->id]);
        $this->api('posting/confirm', $latest)->assertConflict();
        $this->posting($draft)->assertUnprocessable();
        $this->context();
        CompanyMobileSetting::where('company_id', $this->company->id)->update(['walk_in_customer_id' => null]);
        $this->assistantOwnerRole()->revokePermissionTo('sales.invoice.change_price');
        $this->posting($draft)->assertForbidden();
        $this->assertDatabaseHas('sales_invoices', ['public_id' => $draft['record']['id'], 'status' => 'draft', 'invoice_number' => null]);
    }

    public function test_company_command_key_collision_prevents_both_posting_and_a_false_absence(): void
    {
        $draft = $this->draft();
        $event = $this->event($this->posting($draft)->assertOk()->json());
        DB::table('command_receipts')->insert(['company_id' => $this->company->id, 'user_id' => User::factory()->create()->id,
            'action' => 'sales_invoice.update', 'idempotency_key' => RecordWorkflows::key($event['request_key']),
            'request_hash' => str_repeat('a', 64), 'target_invoice_id' => $this->priorInvoice->id, 'sales_invoice_id' => $this->priorInvoice->id]);
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'unknown');
        $this->api('posting/confirm', $event)->assertConflict();
        $this->assertDatabaseHas('sales_invoices', ['public_id' => $draft['record']['id'], 'status' => 'draft', 'invoice_number' => null]);
    }

    public function test_changed_conversion_and_changed_tax_are_not_silently_accepted(): void
    {
        $tax = TaxRate::create(['company_id' => $this->company->id, 'code' => 'VAT', 'name_ar' => 'VAT',
            'active' => true, 'calculation' => 'exclusive', 'rate' => '16']);
        $draft = $this->draft(tax: 'VAT');
        $event = $this->event($this->posting($draft)->assertOk()->json());
        DB::table('tax_rates')->where('id', $tax->id)->update(['rate' => '17']);
        $this->api('posting/confirm', $event)->assertConflict();
        DB::table('tax_rates')->where('id', $tax->id)->update(['rate' => '16']);
        DB::table('product_units')->where('product_id', $this->products[0]->id)->update(['conversion_to_base' => '2']);
        $this->api('posting/confirm', $event)->assertConflict();
        $this->assertDatabaseHas('sales_invoices', ['public_id' => $draft['record']['id'], 'status' => 'draft', 'invoice_number' => null]);
    }

    #[TestWith(['command'])]
    #[TestWith(['stock'])]
    #[TestWith(['journal'])]
    #[TestWith(['source'])]
    #[TestWith(['invoice'])]
    public function test_conflicting_history_withholds_replay_and_status(string $leg): void
    {
        $draft = $this->draft();
        $event = $this->event($this->posting($draft)->assertOk()->json());
        $this->api('posting/confirm', $event)->assertOk();
        $invoice = DB::table('sales_invoices')->where('public_id', $draft['record']['id'])->sole();
        $changed = match ($leg) {
            'command' => DB::table('command_receipts')->where('idempotency_key', RecordWorkflows::key($event['request_key']))
                ->update(['request_hash' => str_repeat('a', 64)]),
            'stock' => DB::table('stock_movements')->where(['source_type' => 'sales_invoice', 'source_id' => $invoice->id])
                ->update(['quantity_delta_base' => '-2.000001']),
            'journal' => DB::table('posting_lines')->where('posting_batch_id', $invoice->posting_batch_id)->where('line_number', 1)
                ->update(['transaction_amount' => '50.000001']),
            'source' => DB::table('assistant_operations')->where('operation_ref', $draft['operation_ref'])->update(['sealed_receipt' => 'broken']),
            'invoice' => DB::table('sales_invoices')->where('id', $invoice->id)->update(['notes' => 'Changed']),
            default => self::fail('Unexpected fixture variant.'),
        };
        self::assertSame(1, $changed);
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->api('posting/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_failure_after_posting_rolls_back_all_legs_and_allows_exact_retry(): void
    {
        $event = $this->event($this->posting($this->draft())->assertOk()->json());
        $before = $this->effects();
        $intercept = true;
        DB::listen(static function ($query) use (&$intercept): void {
            if ($intercept && str_starts_with(strtolower($query->sql), 'insert into `assistant_delivery_intents`')) {
                $intercept = false;
                throw new \RuntimeException;
            }
        });
        $this->api('posting/confirm', $event)->assertStatus(500);
        self::assertFalse($intercept);
        self::assertSame($before, $this->effects());
        $this->lookup($event)->assertOk()->assertJsonPath('state', 'known_absent');
        $this->api('posting/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted');
    }
}
