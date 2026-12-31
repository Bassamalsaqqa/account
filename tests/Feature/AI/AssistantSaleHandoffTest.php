<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Sales\PartialSaleText;
use App\Models\Customer;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\AssistantInvoiceApproval;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantSaleHandoffTest extends TestCase
{
    use AssistantInvoiceApproval;
    use AssistantWebFixture;
    use RefreshDatabase;

    private const OPT_IN = ['X-Assistant-Sale-Handoff' => '1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->startWebAssistant();
        config(['assistant_platform.records_enabled' => true, 'assistant_platform.drafts_enabled' => true,
            'assistant_platform.posting_enabled' => true]);
    }

    /** @return array<string,mixed> */
    private function sale(): array
    {
        return $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => self::SALE_AR]])
            ->assertOk()->assertJsonPath('terms.total', '172.00')->json();
    }

    /** @param array<string,mixed> $sale
     * @return array<string,mixed> */
    private function handoff(array $sale): array
    {
        return ['request_key' => (string) Str::uuid()] + Arr::only($sale, ['operation_ref', 'review_ref', 'revision', 'review_digest']);
    }

    /** @param array<string,mixed> $sale
     * @return array<string,mixed> */
    private function approval(array $sale): array
    {
        $event = $this->handoff($sale) + ['protocol_version' => 1, 'client_event_id' => (string) Str::uuid(), 'action_ref' => $sale['action_ref']];

        return $event + ['payload_digest' => Json::computeDigest($event)];
    }

    public function test_explicit_choices_survive_duplicate_names_when_switching_to_unpaid(): void
    {
        Customer::create(['company_id' => $this->company->id, 'name_en' => 'Al Nada Books', 'name_ar' => 'الندى',
            'preferred_locale' => 'en', 'created_by' => $this->owner->id]);
        $this->products[1]->update(['name_en' => 'A4 paper']);
        $card = $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => [
            'kind' => 'text', 'text' => 'Sell 2 A4 paper and 1 ST-302 to Al Nada Books, ILS 1 cash received',
        ]])->assertOk()->json();
        foreach (['customer' => substr($this->customer->public_id, -6), 'product' => 'ST-301'] as $field => $suffix) {
            self::assertSame($field, $card['field']);
            self::assertCount(2, $card['options']);
            $options = array_filter($card['options'], static fn ($item) => str_ends_with($item['label'], ' · '.$suffix));
            self::assertCount(1, $options);
            $option = reset($options);
            $card = $this->api('revise', Arr::except($this->handoff($card), 'review_digest') + [
                'change' => ['kind' => 'choose', 'choice_ref' => $option['choice_ref']],
            ])->assertOk()->json();
        }
        $request = $this->handoff($card);
        $draft = $this->api('sale-handoff', $request, self::OPT_IN)->assertOk()
            ->assertJsonPath('terms.customer.id', $this->customer->public_id)
            ->assertJsonPath('terms.lines.0.product.id', $this->products[0]->public_id)->json();
        $this->api('sale-handoff', $request, self::OPT_IN)->assertExactJson($draft);
        $this->api('confirm', $this->approval($card))->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
        $form = $draft['terms']['form'];
        $removed = $form;
        array_pop($removed['lines']);
        $this->api('records/revise', Arr::except($this->handoff($draft), 'review_digest') + [
            'record_version' => 1, 'action' => 'sale.draft', 'form' => $removed,
        ])->assertConflict();
        $form['lines'][0]['quantity'] = '3';
        $revised = $this->api('records/revise', Arr::except($this->handoff($draft), 'review_digest') + [
            'record_version' => 1, 'action' => 'sale.draft', 'form' => $form,
        ])->assertOk()->assertJsonPath('terms.total', '87.00')->json();
        $this->api('records/confirm', $this->event($draft, 'records'))->assertStatus(409);
        $saved = $this->api('records/confirm', $this->event($revised, 'records'))->assertOk()->json();
        $invoice = DB::table('sales_invoices')->where('status', 'draft')->sole();
        self::assertSame($this->customer->id, $invoice->customer_id);
        self::assertSame([$this->products[0]->id, $this->products[1]->id], DB::table('sales_invoice_lines')
            ->where('sales_invoice_id', $invoice->id)->orderBy('line_number')->pluck('product_id')->all());
        $this->posting($saved)->assertOk();
        $form['lines'][1]['product'] = 'ST-302';
        $form['lines'][1]['quantity'] = '2';
        $edit = $this->review('drafts', 'sale.edit', ['source' => $saved['operation_ref'], 'proposed' => $form])
            ->assertOk()->assertJsonPath('terms.after.total', '99.00')->json();
        $edited = $this->api('drafts/confirm', $this->event($edit, 'drafts'))->assertOk()->json();
        $post = $this->posting($edited)->assertOk()->json();
        $event = $this->event($post);
        $receipt = $this->api('posting/confirm', $event)->assertOk()->json();
        $this->api('posting/confirm', $event)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseHas('sales_invoices', ['id' => $invoice->id, 'status' => 'posted']);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_successive_arabic_corrections_retire_every_previous_approval_before_unpaid_handoff(): void
    {
        $sale = $this->sale();
        foreach ([
            ['قصدي خمسة رزم مش أربعة', '197.00', '97.00'],
            ['خلي الرزمة بآخر سعر بعناه للندى', '192.00', '92.00'],
            ['قبضت ٨٠٫٥٠', '192.00', '111.50'],
        ] as [$text, $total, $due]) {
            $lines = array_map(static fn ($line) => [
                'line_ref' => $line['line_ref'], 'unit' => $line['unit']['label'],
                'quantity' => $line['quantity'], 'choice_ref' => $line['offer']['choice_ref'] ?? null,
            ], $sale['terms']['lines']);
            $change = PartialSaleText::correction($text, $lines, $sale['terms']['customer']['label']);
            self::assertNotNull($change);
            $edit = Arr::except($this->handoff($sale), 'review_digest') + ['change' => $change];
            $next = $this->api('revise', $edit)->assertOk()->assertJsonPath('terms.total', $total)
                ->assertJsonPath('terms.due', $due)->assertJsonPath('terms.lines.0.quantity', '5')->json();
            $this->api('revise', $edit)->assertOk()->assertExactJson($next);
            $this->api('confirm', $this->approval($sale))->assertStatus(409);
            $sale = $next;
        }

        $handoff = $this->handoff($sale);
        $draft = $this->api('sale-handoff', $handoff, self::OPT_IN)->assertOk()
            ->assertJsonPath('terms.lines.0.unit_price', '24.00')->assertJsonPath('terms.total', '192.00')
            ->assertJsonMissingPath('terms.cash_received')->json();
        $this->api('sale-handoff', $handoff, self::OPT_IN)->assertOk()->assertExactJson($draft);
        $this->api('confirm', $this->approval($sale))->assertStatus(409);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    public function test_only_explicit_handoff_retires_cash_and_requires_two_more_approvals(): void
    {
        $this->api('capabilities', ['card_versions' => [1]])->assertOk()->assertHeaderMissing('X-Assistant-Sale-Handoff');
        $this->api('capabilities', ['card_versions' => [1]], self::OPT_IN)->assertOk()->assertHeader('X-Assistant-Sale-Handoff', '1');
        $sale = $this->sale();
        $input = $this->handoff($sale);
        $effects = fn () => [DB::table('sales_invoices')->count(), DB::table('posting_batches')->count(), DB::table('stock_movements')->count()];
        $before = $effects();
        $this->api('sale-handoff', $input)->assertStatus(400);
        $this->api('sale-handoff', $input + ['form' => []], self::OPT_IN)->assertStatus(400);
        $review = $this->api('sale-handoff', $input, self::OPT_IN)->assertOk()->assertJsonPath('action', 'sale.draft')
            ->assertJsonPath('terms.total', '172.00')->assertJsonPath('terms.tax_amount', '0.00')->json();
        self::assertNotSame($sale['operation_ref'], $review['operation_ref']);
        self::assertSame(array_column($sale['terms']['lines'], 'unit_price'), array_column($review['terms']['lines'], 'unit_price'));
        $this->api('sale-handoff', $input, self::OPT_IN)->assertOk()->assertExactJson($review);
        $this->api('sale-handoff', $this->handoff($sale), self::OPT_IN)->assertStatus(409);
        $this->api('confirm', $this->approval($sale))->assertStatus(409);
        self::assertSame($before, $effects());
        $draft = $this->api('records/confirm', $this->event($review, 'records'))->assertOk()->json();
        $post = $this->posting($draft)->assertOk()->json();
        self::assertSame([$before[0] + 1, $before[1], $before[2]], $effects());
        $this->api('posting/confirm', $this->event($post))->assertOk();
        $this->assertDatabaseHas('sales_invoices', ['public_id' => $draft['record']['id'], 'status' => 'posted']);
        $this->assertDatabaseCount('customer_payments', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
    }

    public function test_original_approval_wins_and_handoff_recovers_receipt(): void
    {
        $sale = $this->sale();
        $receipt = $this->api('confirm', $this->approval($sale))->assertOk()->json();
        $this->api('sale-handoff', $this->handoff($sale), self::OPT_IN)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseMissing('assistant_operations', ['action_family' => 'sale.draft']);
    }

    public function test_revision_wins_and_selected_prior_price_survives_as_explicit_price(): void
    {
        $sale = $this->sale();
        $old = $this->handoff($sale);
        $revision = $this->api('revise', Arr::except($old, 'review_digest') + ['change' => [
            'kind' => 'choose', 'choice_ref' => $sale['terms']['lines'][0]['offer']['choice_ref'],
        ]])->assertOk()->json();
        $this->api('sale-handoff', $this->handoff($sale), self::OPT_IN)->assertStatus(409);
        $this->api('sale-handoff', $this->handoff($revision), self::OPT_IN)->assertOk()
            ->assertJsonPath('terms.lines.0.basis', 'manual')->assertJsonPath('terms.lines.0.unit_price', '24.00')
            ->assertJsonPath('terms.total', '168.00');
    }

    public function test_cancellation_wins_and_does_not_create_a_draft_review(): void
    {
        $sale = $this->sale();
        $this->api('cancel', Arr::except($this->handoff($sale), 'review_digest'))->assertOk();
        $this->api('sale-handoff', $this->handoff($sale), self::OPT_IN)->assertStatus(409);
        $this->assertDatabaseMissing('assistant_operations', ['action_family' => 'sale.draft']);
    }

    public function test_failure_after_child_insert_rolls_back_retirement_and_allows_retry(): void
    {
        $input = $this->handoff($this->sale());
        $armed = true;
        DB::listen(static function (QueryExecuted $query) use (&$armed): void {
            if ($armed && str_starts_with($query->sql, 'insert into `assistant_operations`')) {
                $armed = false;
                throw new RuntimeException('Injected review failure');
            }
        });
        $this->api('sale-handoff', $input, self::OPT_IN)->assertStatus(500);
        self::assertFalse($armed);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $input['request_key']]);
        $this->assertDatabaseMissing('assistant_operations', ['action_family' => 'sale.draft']);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $input['operation_ref'], 'state' => 'awaiting_confirmation']);
        $this->api('sale-handoff', $input, self::OPT_IN)->assertOk();
    }

    public function test_repricing_rejects_without_retiring_review_or_consuming_request(): void
    {
        $input = $this->handoff($this->sale());
        $this->products[0]->update(['default_sale_price_base' => '26']);
        $this->api('sale-handoff', $input, self::OPT_IN)->assertStatus(409);
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $input['request_key']]);
        $this->assertDatabaseHas('assistant_operations', ['operation_ref' => $input['operation_ref'], 'state' => 'awaiting_confirmation']);
        $this->assertDatabaseMissing('assistant_operations', ['action_family' => 'sale.draft']);
    }
}
