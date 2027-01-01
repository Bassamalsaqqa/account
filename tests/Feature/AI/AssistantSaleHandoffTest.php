<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Application\AI\Sales\PartialSaleText;
use App\Application\AI\Sales\SaleCandidates;
use App\Models\Customer;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_long_choice_names_preserve_the_entire_customer_reference(): void
    {
        $names = ['name_en' => str_repeat('W', 200), 'name_ar' => str_repeat('س', 200)];
        $this->customer->update($names);
        $other = Customer::create($names + ['company_id' => $this->company->id, 'preferred_locale' => 'en', 'created_by' => $this->owner->id]);
        foreach (['en', 'ar'] as $locale) {
            $name = $names['name_'.$locale];
            $choice = (new SaleCandidates)->resolve($this->company, ['customer' => [$name], 'locale' => $locale]);
            $prefix = mb_substr($name, 0, 170).'… · ';
            self::assertEqualsCanonicalizing([$prefix.$this->customer->public_id, $prefix.$other->public_id],
                array_column($choice['choice']['options'], 'label'));
        }
    }

    public function test_explicit_choices_survive_duplicate_names_when_switching_to_unpaid(): void
    {
        $draft = $this->duplicateNameHandoff('Sell 2 A4 paper and 1 ST-302 to Al Nada Books, ILS 1 cash received');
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

    /** @return array<string, mixed> */
    private function duplicateNameHandoff(string $text): array
    {
        Customer::create(['company_id' => $this->company->id, 'name_en' => 'Al Nada Books', 'name_ar' => 'الندى',
            'preferred_locale' => 'en', 'created_by' => $this->owner->id]);
        $this->products[1]->update(['name_en' => 'A4 paper']);
        $card = $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => [
            'kind' => 'text', 'text' => $text,
        ]])->assertOk()->json();
        foreach (['customer' => $this->customer->public_id, 'product' => $this->products[0]->public_id.' · ST-301'] as $field => $suffix) {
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

        return $draft;
    }

    /** @return iterable<string, array{bool, string}> */
    public static function priceCases(): iterable
    {
        foreach (['catalogue', 'manual', 'mixed'] as $mode) {
            yield "fresh $mode" => [false, $mode];
            yield "saved $mode" => [true, $mode];
        }
    }

    /** @param  'catalogue'|'manual'|'mixed'  $mode */
    #[DataProvider('priceCases')]
    public function test_replacing_a_same_name_product_by_sku_preserves_both_lines_after_posting_and_replay(bool $savedFirst, string $mode): void
    {
        $draft = $this->duplicateNameHandoff('Sell 4 A4 paper and 3 ST-302 to Al Nada Books, ILS 1 cash received');
        $form = $draft['terms']['form'];
        self::assertNotSame($this->products[0]->id, $this->products[1]->id);
        self::assertSame(['A4 paper', 'A4 paper'], array_column($form['lines'], 'product'));
        self::assertSame(['test-ream', 'test-notebook'], array_column($form['lines'], 'unit_code'));
        self::assertSame(['4', '3'], array_column($form['lines'], 'quantity'));
        self::assertSame([$this->products[0]->public_id, $this->products[1]->public_id], array_column(array_column($draft['terms']['lines'], 'product'), 'id'));
        [$manual, $prices, $amounts, $total] = match ($mode) {
            'catalogue' => [[null, null], ['25.00', '25.00'], ['100.00', '75.00'], '175.00'],
            'manual' => [['24.00', '24.00'], ['24.00', '24.00'], ['96.00', '72.00'], '168.00'],
            'mixed' => [['24.00', null], ['24.00', '25.00'], ['96.00', '75.00'], '171.00'],
        };
        foreach (array_keys($form['lines']) as $i) {
            $form['lines'][$i]['product'] = 'ST-301';
            $form['lines'][$i]['unit_code'] = 'test-ream';
            $form['lines'][$i]['unit_price'] = $manual[$i];
        }
        if ($savedFirst) {
            $saved = $this->api('records/confirm', $this->event($draft, 'records'))->assertOk()->json();
            $revision = $this->review('drafts', 'sale.edit', ['source' => $saved['operation_ref'], 'proposed' => $form])
                ->assertOk()->assertJsonPath('terms.after.total', $total)->json();
            $terms = $revision['terms']['after'];
            $ready = $this->api('drafts/confirm', $this->event($revision, 'drafts'))->assertOk()->json();
        } else {
            $revision = $this->api('records/revise', Arr::except($this->handoff($draft), 'review_digest') + [
                'record_version' => 1, 'action' => 'sale.draft', 'form' => $form,
            ])->assertOk()->assertJsonPath('terms.total', $total)->json();
            $terms = $revision['terms'];
            $this->api('records/confirm', $this->event($draft, 'records'))->assertConflict();
            $ready = $this->api('records/confirm', $this->event($revision, 'records'))->assertOk()->json();
        }
        $invoice = DB::table('sales_invoices')->where('status', 'draft')->sole();
        self::assertSame($this->customer->id, $invoice->customer_id);
        $post = $this->posting($ready)->assertOk()->assertJsonPath('terms.invoice.total', $total)->json();
        foreach ([$terms, $post['terms']['invoice']] as $review) {
            self::assertSame([$this->products[0]->public_id, $this->products[0]->public_id], array_column(array_column($review['lines'], 'product'), 'id'));
            self::assertSame(['4', '3'], array_column($review['lines'], 'quantity'));
            self::assertSame($prices, array_column($review['lines'], 'unit_price'));
        }
        $mapping = DB::table('product_units')->where('product_id', $this->products[0]->id)
            ->where('unit_id', $this->products[0]->base_unit_id)->sole();
        self::assertSame('test-ream', DB::table('units')->where('id', $mapping->unit_id)->value('code'));
        $inspect = function () use ($invoice, $mapping, $prices, $amounts, $total): array {
            $header = DB::table('sales_invoices')->where('id', $invoice->id)->sole();
            self::assertSame('posted', $header->status);
            self::assertSame('ILS', $header->currency_code);
            self::assertNotNull($header->posting_batch_id);
            $rows = DB::table('sales_invoice_lines')->where('sales_invoice_id', $header->id)->orderBy('line_number')->get();
            self::assertSame([1, 2], $rows->pluck('line_number')->all());
            $sum = BigDecimal::zero();
            foreach ($rows as $i => $row) {
                self::assertSame($this->company->id, $row->company_id);
                self::assertSame($this->products[0]->id, $row->product_id);
                self::assertSame($mapping->id, $row->product_unit_id);
                $qty = ['4', '3'][$i];
                foreach (['quantity' => $qty, 'unit_price' => $prices[$i], 'line_subtotal' => $amounts[$i],
                    'line_discount' => '0', 'line_tax' => '0', 'line_total' => $amounts[$i], 'line_total_base' => $amounts[$i]] as $column => $expected) {
                    self::assertIsString($row->$column);
                    self::assertTrue(BigDecimal::of($row->$column)->isEqualTo($expected), "row $i $column");
                }
                self::assertTrue(BigDecimal::of($row->quantity)->multipliedBy($row->unit_price)->isEqualTo($row->line_total));
                $sum = $sum->plus($row->line_total);
            }
            self::assertTrue($sum->isEqualTo($total));
            self::assertTrue($sum->isEqualTo($header->grand_total_currency));
            self::assertTrue($sum->isEqualTo($header->grand_total_base));

            return [$header->posting_batch_id, $rows->map(fn ($row) => (array) $row)->all()];
        };
        $event = $this->event($post);
        $receipt = $this->api('posting/confirm', $event)->assertOk()->json();
        $beforeReplay = $inspect();
        $this->api('posting/confirm', $event)->assertOk()->assertExactJson($receipt);
        self::assertSame($beforeReplay, $inspect());
        self::assertSame([$this->products[0]->id, $this->products[0]->id], DB::table('sales_invoice_lines')
            ->where('sales_invoice_id', $invoice->id)->orderBy('line_number')->pluck('product_id')->all());
        $this->assertDatabaseHas('sales_invoices', ['id' => $invoice->id, 'status' => 'posted', 'customer_id' => $this->customer->id]);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        $this->assertDatabaseCount('customer_payments', 0);
    }

    private const RESELECT = ['X-Assistant-Sale-Reselect' => '1'];

    /** @return iterable<string, array{bool, ?string}> */
    public static function selectorCases(): iterable
    {
        $cases = json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/assistant/sale_reselect/v1/cases.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases['scenarios'] as $scenario) {
            $name = $scenario['competitor'] ?? 'unique';
            yield "fresh $name" => [false, $scenario['competitor']];
            yield "saved $name" => [true, $scenario['competitor']];
        }
    }

    #[DataProvider('selectorCases')]
    public function test_recreated_selector_is_resolved_without_the_original_pin(bool $saved, ?string $competitor): void
    {
        $sku = $competitor ? 'ST-502' : 'ST-302';
        $this->products[1]->update(['name_en' => 'ST-302', 'sku' => $sku]);
        $hidden = $this->products[2];
        ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $hidden->id, 'unit_id' => $this->products[1]->base_unit_id,
            'is_base' => false, 'is_default_sale' => false, 'is_default_purchase' => false, 'conversion_to_base' => '1']);
        if ($competitor === 'sku') {
            $hidden->update(['sku' => 'ST-302']);
        } elseif ($competitor === 'barcode') {
            ProductBarcode::create(['company_id' => $this->company->id, 'product_id' => $hidden->id, 'barcode' => 'ST-302', 'type' => 'code128']);
        }
        $sale = $this->api('turn', ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text',
            'text' => "Sell 4 ST-301 and 3 $sku to Al Nada Books, ILS 1 cash received"]])->assertOk()->json();
        $draft = $this->api('sale-handoff', $this->handoff($sale), self::OPT_IN)->assertOk()
            ->assertJsonPath('terms.form.lines.1.product', 'ST-302')->assertJsonPath('terms.lines.1.product.id', $this->products[1]->public_id)->json();
        $form = $draft['terms']['form'];
        $form['lines'][1]['quantity'] = '4';
        if ($saved) {
            $source = $this->api('records/confirm', $this->event($draft, 'records'))->assertOk()->json('operation_ref');
            $path = 'drafts/prepare';
            $request = ['draft_version' => 1, 'action' => 'sale.edit', 'request_key' => (string) Str::uuid(), 'form' => ['source' => $source, 'proposed' => $form]];
        } else {
            $path = 'records/revise';
            $request = Arr::except($this->handoff($draft), 'review_digest') + ['record_version' => 1, 'action' => 'sale.draft', 'form' => $form];
        }
        $masked = $request + ['reselect_lines' => [1]];
        $this->api($path, $masked)->assertStatus(400);
        $this->api($path, $request, self::RESELECT)->assertStatus(400);
        $this->api($path, $masked, ['X-Assistant-Sale-Reselect' => '2'])->assertStatus(400);
        $prefix = $saved ? 'terms.after' : 'terms';
        if ($competitor) {
            $this->api($path, $masked, self::RESELECT)->assertStatus(422);
            $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $request['request_key']]);
            // An intentional quantity edit retains the merchant's sealed choice.
            $retained = $this->api($path, $request)->assertOk()->assertHeaderMissing('X-Assistant-Sale-Reselect')
                ->assertJsonPath($prefix.'.lines.1.product.id', $this->products[1]->public_id)->json();

            $revise = $saved ? 'drafts/revise' : 'records/revise';
            $changed = array_replace($request, Arr::except($this->handoff($retained), 'review_digest'));
            data_set($changed, $saved ? 'form.proposed.lines.1.product' : 'form.lines.1.product', $sku);
            $edited = $this->api($revise, $changed + ['reselect_lines' => [1]], self::RESELECT)
                ->assertOk()->assertHeader('X-Assistant-Sale-Reselect', '1')->assertJsonPath($prefix.'.lines.1.product.id', $this->products[1]->public_id)->json();
            // Reverting the text cannot revive a source pin discarded by an earlier edit.
            $back = array_replace($request, Arr::except($this->handoff($edited), 'review_digest'));
            $this->api($revise, $back)->assertStatus(422);
            $this->api($revise, $back + ['reselect_lines' => [1]], self::RESELECT)->assertStatus(422);

            return;
        }
        $review = $this->api($path, $masked, self::RESELECT)->assertOk()->assertHeader('X-Assistant-Sale-Reselect', '1')
            ->assertJsonPath($prefix.'.lines.1.product.id', $this->products[1]->public_id)->json();
        $this->api($path, $masked, self::RESELECT)->assertExactJson($review);
        $this->api($path, $request)->assertConflict();
        $this->api($path, $request + ['reselect_lines' => [0]], self::RESELECT)->assertConflict();
        $next = array_replace($request, Arr::except($this->handoff($review), 'review_digest'));
        if ($saved) {
            $next['form']['proposed']['lines'][1]['quantity'] = '5';
        } else {
            $next['form']['lines'][1]['quantity'] = '5';
        }
        $profile = $saved ? 'drafts' : 'records';
        $nextReview = $this->api($profile.'/revise', $next)->assertOk()->json();
        $approval = $this->event($nextReview, $profile);
        $hidden->update(['name_en' => 'ST-302']);
        $this->api($profile.'/confirm', $approval)->assertConflict()->assertJsonPath('code', 'STALE_REVIEW');
        $hidden->update(['name_en' => 'Pen ink']);
        $receipt = $this->api($profile.'/confirm', $approval)->assertOk()->json();
        $this->api($profile.'/confirm', $approval)->assertExactJson($receipt);
        $this->posting($receipt)->assertOk()->assertJsonPath('terms.invoice.lines.1.product.id', $this->products[1]->public_id);
    }

    public function test_reselection_discovery_and_malformed_masks(): void
    {
        $draft = $this->duplicateNameHandoff('Sell 2 A4 paper and 1 ST-302 to Al Nada Books, ILS 1 cash received');
        foreach (['records' => 'record_version', 'drafts' => 'draft_version'] as $profile => $version) {
            $this->api($profile.'/capabilities', [$version => 1], self::RESELECT)->assertOk()->assertHeader('X-Assistant-Sale-Reselect', '1');
            $this->api($profile.'/capabilities', [$version => 1])->assertOk()->assertHeaderMissing('X-Assistant-Sale-Reselect');
        }
        $request = Arr::except($this->handoff($draft), 'review_digest') + ['record_version' => 1, 'action' => 'sale.draft', 'form' => $draft['terms']['form']];
        $cases = json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/assistant/sale_reselect/v1/cases.json'), flags: JSON_THROW_ON_ERROR);
        foreach ($cases->invalidForTwoLines as $mask) {
            $this->api('records/revise', $request + ['reselect_lines' => $mask], self::RESELECT)->assertStatus(400);
        }
        $this->assertDatabaseMissing('assistant_operation_requests', ['request_key' => $request['request_key']]);
    }
}
