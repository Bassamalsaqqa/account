<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Inventory\PostOpeningStockAction;
use App\Application\AI\Records\RecordWorkflows;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantCreditStockTest extends TestCase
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

    /** @return array<string,mixed> */
    private function trackedDraft(): array
    {
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $unit = $this->products[2]->base_unit_id;
        $product = Product::create(['company_id' => $this->company->id, 'sku' => 'INK-4', 'name_ar' => 'حبر ملون',
            'name_en' => 'Colour ink', 'product_type' => 'stock', 'base_unit_id' => $unit, 'track_stock' => true,
            'track_expiry' => true, 'default_sale_price_base' => '10', 'active' => true, 'created_by' => $this->owner->id]);
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $product->id, 'unit_id' => $unit,
            'is_base' => true, 'is_default_sale' => true, 'is_default_purchase' => true, 'conversion_to_base' => '1']);

        // Insert later expiry first so primary-key order cannot pass for FEFO.
        $today = now($this->company->timezone);
        foreach ([['LATE', 4, 60], ['EARLY', 3, 30]] as [$lot, $quantity, $days]) {
            app(PostOpeningStockAction::class)->execute($this->company, $product, $this->warehouse, Quantity::of($quantity),
                '3.25', $this->owner, 'opening-'.$lot, $unit, $lot, $today->copy()->addDays($days)->toDateString(),
                $today->copy()->subDay()->toDateString());
        }

        $ink = ['product' => 'INK-4', 'unit_code' => 'test-box', 'unit_price' => null, 'tax_code' => null];
        $review = $this->review('records', 'sale.draft', ['customer' => 'Al Nada Books', 'document_locale' => 'en',
            'warehouse' => null, 'due_date' => null, 'lines' => [
                ['quantity' => '1'] + $ink,
                ['product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => '2', 'unit_price' => null, 'tax_code' => null],
                ['quantity' => '4'] + $ink,
            ]])->assertOk()->assertJsonPath('terms.issue_date', $today->toDateString())->json();

        return $this->api('records/confirm', $this->event($review, 'records'))->assertOk()->json();
    }

    public function test_credit_receipt_proves_each_repeated_line_and_split_fefo_movement(): void
    {
        $draft = $this->trackedDraft();
        $review = $this->posting($draft)->assertOk()->assertJsonPath('terms.amount_due', '100.00')
            ->assertJsonCount(3, 'terms.invoice.lines')->assertDontSee('cogs')->json();
        $event = $this->event($review);
        $saved = $this->api('posting/confirm', $event)->assertOk()->assertHeader('X-Assistant-Record-Status', 'posted')
            ->assertJsonPath('record.id', $draft['record']['id'])->assertDontSee('cogs')->json();
        $this->lookup($event)->assertOk()->assertExactJson($saved);
        $this->api('posting/confirm', $event)->assertOk()->assertExactJson($saved);

        $invoice = DB::table('sales_invoices')->where('public_id', $draft['record']['id'])->sole();
        self::assertSame('posted', $invoice->status);
        self::assertNotEmpty($invoice->invoice_number);
        self::assertSame($invoice->invoice_number, $saved['record']['number']);
        self::assertSame('24.250000', $invoice->cogs_total_base);
        $this->assertDatabaseHas('command_receipts', ['idempotency_key' => RecordWorkflows::key($event['request_key']),
            'action' => 'sales_invoice.execute', 'target_invoice_id' => $invoice->id, 'sales_invoice_id' => $invoice->id]);
        $this->assertDatabaseCount('customer_payments', 0);
        $lines = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice->id)->orderBy('line_number')->get();
        self::assertSame(['3.250000', '8.000000', '13.000000'], $lines->pluck('cogs_total_base')->all());
        self::assertSame($lines[0]->product_id, $lines[2]->product_id);
        $lots = DB::table('inventory_lots')->where('product_id', $lines[0]->product_id)->pluck('id', 'lot_number');
        $key = "sales_invoice_{$invoice->id}_stock";
        $operation = DB::table('inventory_operations')->where('idempotency_key', $key)->sole();
        self::assertSame(4, $operation->line_count);
        $moves = DB::table('stock_movements')->where(['source_type' => 'sales_invoice', 'source_id' => $invoice->id])->orderBy('id')->get();
        self::assertCount(4, $moves);
        self::assertSame($moves->take(3)->pluck('id')->all(), $lines->pluck('stock_movement_id')->all());
        self::assertSame(4, DB::table('sales_invoice_lot_allocations')->where('sales_invoice_id', $invoice->id)->count());
        $expected = [
            [0, 'EARLY', '1', '3.25'], [1, null, '2', '8'],
            [2, 'EARLY', '2', '6.50'], [2, 'LATE', '2', '6.50'],
        ];
        foreach ($expected as $i => [$index, $lot, $qty, $cost]) {
            $line = $lines[$index];
            $lotId = $lot === null ? null : $lots[$lot];
            $this->assertDatabaseHas('stock_movements', ['id' => $moves[$i]->id, 'inventory_operation_id' => $operation->id,
                'idempotency_key' => $key.':'.$i, 'movement_type' => 'sale', 'product_id' => $line->product_id,
                'warehouse_id' => $this->warehouse->id, 'lot_id' => $lotId, 'quantity_delta_base' => '-'.$qty, 'value_delta_base' => '-'.$cost]);
            $this->assertDatabaseHas('sales_invoice_lot_allocations', ['sales_invoice_id' => $invoice->id,
                'sales_invoice_line_id' => $line->id, 'stock_movement_id' => $moves[$i]->id, 'inventory_lot_id' => $lotId,
                'lot_number' => $lot, 'quantity_allocated_base' => $qty, 'total_cost_base' => $cost]);
        }
        foreach (['EARLY' => '0', 'LATE' => '2'] as $lot => $remaining) {
            $this->assertDatabaseHas('inventory_lot_balances', ['warehouse_id' => $this->warehouse->id,
                'lot_id' => $lots[$lot], 'quantity_base' => $remaining]);
        }
        $journal = DB::table('posting_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'posting_lines.ledger_account_id')
            ->where('posting_batch_id', $invoice->posting_batch_id)->orderBy('line_number')->get(['system_key', 'debit_base', 'credit_base']);
        self::assertSame(['accounts_receivable', 'sales_revenue', 'cogs', 'inventory'], $journal->pluck('system_key')->all());
        self::assertSame(['100.000000', '0.000000', '24.250000', '0.000000'], $journal->pluck('debit_base')->all());
        self::assertSame(['0.000000', '100.000000', '0.000000', '24.250000'], $journal->pluck('credit_base')->all());

        // Only the snapshot on the second leg changes. Quantities and journal still balance.
        self::assertSame(1, DB::table('sales_invoice_lot_allocations')->where('stock_movement_id', $moves[3]->id)
            ->update(['lot_number' => 'OTHER']));
        $this->lookup($event)->assertStatus(503)->assertJsonMissingPath('record');
        $this->api('posting/confirm', $event)->assertStatus(503)->assertJsonMissingPath('record');
    }

    public function test_changed_fefo_order_requires_fresh_review_even_with_enough_stock(): void
    {
        $draft = $this->trackedDraft();
        $event = $this->event($this->posting($draft)->assertOk()->json());
        self::assertSame(1, DB::table('inventory_lots')->where('company_id', $this->company->id)->where('lot_number', 'LATE')
            ->update(['expiry_date' => now($this->company->timezone)->addDay()->toDateString()]));
        $this->api('posting/confirm', $event)->assertConflict();
        $this->assertUnposted($draft['record']['id']);
        $this->posting($draft)->assertOk();
    }

    #[TestWith(['stock'])]
    #[TestWith(['posting'])]
    public function test_existing_suffixed_source_key_blocks_review(string $suffix): void
    {
        $draft = $this->draft();
        $id = DB::table('sales_invoices')->where('public_id', $draft['record']['id'])->sole()->id;
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $key = "sales_invoice_{$id}_{$suffix}";
        app(PostOpeningStockAction::class)->execute($this->company, $this->products[1], $this->warehouse,
            Quantity::of(1), '4', $this->owner, $key, $this->products[1]->base_unit_id);
        $this->assertDatabaseHas('stock_movements', ['idempotency_key' => $key.':inv', 'source_type' => 'opening_stock']);
        $this->posting($draft)->assertStatus(503)->assertJsonMissingPath('terms');
        $this->assertUnposted($draft['record']['id']);
    }

    private function assertUnposted(string $publicId): void
    {
        $invoice = DB::table('sales_invoices')->where('public_id', $publicId)->sole();
        self::assertSame('draft', $invoice->status);
        self::assertNull($invoice->invoice_number);
        self::assertNull($invoice->posting_batch_id);
        $this->assertDatabaseMissing('sales_invoice_lot_allocations', ['sales_invoice_id' => $invoice->id]);
        $this->assertDatabaseMissing('command_receipts', ['sales_invoice_id' => $invoice->id, 'action' => 'sales_invoice.execute']);
        foreach (['stock_movements', 'posting_batches'] as $table) {
            $this->assertDatabaseMissing($table, ['source_type' => 'sales_invoice', 'source_id' => $invoice->id]);
        }
    }
}
