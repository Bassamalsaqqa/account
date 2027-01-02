<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use App\Actions\Inventory\PostOpeningStockAction;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssistantWebFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

/**
 * Outside both PHPUnit suites. With the standard PHASE8_TEST_DB_* settings:
 * APP_ENV=testing PHASE8_ALLOW_DISPOSABLE_DB=1 SALE_PRICING_SAMPLES=20 \
 * php tests/Support/run-phase8-disposable.php -- --no-progress tests/Benchmarks/SalePricingBenchmarkTest.php
 * Add SALE_PRICING_DISTINCT_SKU_ONLY=1 to run only distinct products sharing one unit.
 * SALE_PRICING_LONG_ONLY=1 compares 100 repeated and distinct SKUs with history and one shared unit.
 * Compare identical runs on fresh schemas. Each JSON line excludes one warm-up.
 */
final class SalePricingBenchmarkTest extends TestCase
{
    use AssistantWebFixture;
    use EnforcesDisposableDatabaseOwnership;

    private SalePricingProbe $probe;

    /** @var list<Product> */
    private array $items = [];

    /** @var list<Unit> */
    private array $units = [];

    /** @var list<ProductUnit> */
    private array $selections = [];

    public function test_sale_pricing_matrix(): void
    {
        $samples = getenv('SALE_PRICING_SAMPLES');
        if ($samples === false) {
            self::markTestSkipped('Opt in with SALE_PRICING_SAMPLES=20.');
        }
        self::assertMatchesRegularExpression('/^(?:[1-9]|[1-4][0-9]|50)$/D', $samples);
        try {
            $this->enterIsolatedDisposableSchema();
            self::assertStringContainsString('MariaDB', DB::scalar('SELECT VERSION()'));
            $this->freezeTime();
            $this->startWebAssistant();
            $this->actingAs($this->owner);
            $skuOnly = getenv('SALE_PRICING_DISTINCT_SKU_ONLY') === '1';
            $long = getenv('SALE_PRICING_LONG_ONLY') === '1';
            $shapes = $skuOnly && ! $long ? ['distinct-sku'] : ['repeated', 'distinct'];
            $this->catalogue($skuOnly || $long);
            $this->probe = new SalePricingProbe(DB::connection());
            $cell = 0;
            foreach (($long ? [true] : [true, false]) as $history) {
                if (! $history) {
                    $this->assistantOwnerRole()->revokePermissionTo('reports.sales.view');
                }
                foreach (($long ? [100] : [1, 10, 100]) as $lines) {
                    foreach ($shapes as $shape) {
                        $cell++;
                        $indices = $shape === 'repeated' ? array_fill(0, $lines, 0) : range(0, $lines - 1);
                        $series = [];
                        for ($i = 0; $i <= (int) $samples; $i++) {
                            // Three HTTP requests every four simulated seconds respect both rate limits.
                            $this->travel(4)->seconds();
                            $trial = $this->trial($indices, $history, "Buyer $cell-$i");
                            if ($i > 0) {
                                foreach ($trial as $path => $metrics) {
                                    foreach ($metrics as $name => $value) {
                                        $series[$path][$name][] = $value;
                                    }
                                }
                            }
                        }
                        foreach ($series as $path => $metrics) {
                            $row = compact('lines', 'shape', 'history', 'path') + ['samples' => (int) $samples];
                            fwrite(STDOUT, json_encode($row + array_map(SalePricingProbe::percentiles(...), $metrics), JSON_THROW_ON_ERROR).PHP_EOL);
                        }
                    }
                }
            }
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }
    }

    private function catalogue(bool $skuOnly): void
    {
        for ($i = 0; $i < 100; $i++) {
            if (! $skuOnly || $i === 0) {
                $code = sprintf('pack%03d', $i);
                $unit = Unit::create(['company_id' => $this->company->id, 'code' => $code,
                    'name_en' => $code, 'name_ar' => $code, 'allows_fraction' => false, 'decimal_places' => 0, 'active' => true]);
            } else {
                $unit = $this->units[0];
            }
            $base = $skuOnly || $i === 0;
            if ($base) {
                $item = Product::create(['company_id' => $this->company->id, 'sku' => 'BENCH'.($i + 1),
                    'name_en' => 'Sample', 'name_ar' => 'عينة', 'product_type' => 'stock', 'track_stock' => true,
                    'base_unit_id' => $unit->id, 'default_sale_price_base' => '25', 'active' => true, 'created_by' => $this->owner->id]);
            } else {
                $item = $this->items[0];
            }
            $this->units[] = $unit;
            $this->items[] = $item;
            $this->selections[] = ProductUnit::create(['company_id' => $this->company->id, 'product_id' => $item->id,
                'unit_id' => $unit->id, 'is_base' => $base, 'is_default_sale' => $base, 'is_default_purchase' => $base,
                'conversion_to_base' => '1']);
        }
        $date = now($this->company->timezone)->subDay()->toDateString();
        foreach ($skuOnly ? $this->items : [$this->items[0]] as $product) {
            app(PostOpeningStockAction::class)->execute($this->company, $product, $this->warehouse, Quantity::of(200000),
                '4', $this->owner, (string) Str::ulid(), $product->base_unit_id, movementDate: $date);
        }
    }

    /**
     * @param  list<int>  $indices
     * @return array<string,array<string,int>>
     */
    private function trial(array $indices, bool $history, string $buyer): array
    {
        // Each confirmation becomes history. A fresh buyer keeps exactly one eligible source per product and unit.
        $customer = Customer::create(['company_id' => $this->company->id, 'name_en' => $buyer, 'name_ar' => $buyer,
            'preferred_locale' => 'en', 'created_by' => $this->owner->id]);
        $prior = [];
        foreach (array_unique($indices) as $i) {
            $prior[] = ['product_id' => $this->items[$i]->id, 'product_unit_id' => $this->selections[$i]->id,
                'item_description' => 'Sample', 'quantity' => '1', 'unit_price' => sprintf('24.%02d', $i)];
        }
        $invoice = $this->invoice(currency: 'ILS', rate: '1', extra: ['customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id, 'issue_date' => now($this->company->timezone)->toDateString(), 'lines' => $prior]);
        $items = implode(', ', array_map(fn ($i) => '1 '.$this->units[$i]->code.' '.$this->items[$i]->sku, $indices));
        $turn = ['request_key' => (string) Str::uuid(), 'input' => ['kind' => 'text', 'text' => "Sell $items to $buyer, ILS 1 cash received"]];
        [$response, $preview] = $this->probe->measure(fn () => $this->api('turn', $turn));
        $card = $response->assertOk()->json();
        $this->checkCard($card, $indices, $history, $invoice->public_id, false);

        $edit = Arr::only($card, ['operation_ref', 'review_ref', 'revision']) + ['request_key' => (string) Str::uuid(),
            'change' => ['kind' => 'set_quantity', 'line_ref' => $card['terms']['lines'][0]['line_ref'], 'quantity' => '2']];
        [$response, $correction] = $this->probe->measure(fn () => $this->api('revise', $edit));
        $updated = $response->assertOk()->json();
        self::assertSame(['quantity', 'total', 'due'], $updated['changes']);
        $this->checkCard($updated, $indices, $history, $invoice->public_id, true);

        $confirm = Arr::only($updated, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref'])
            + ['protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'client_event_id' => (string) Str::uuid()];
        $confirm['payload_digest'] = Json::computeDigest($confirm);
        [$response, $confirmation] = $this->probe->measure(fn () => $this->api('confirm', $confirm));
        $receipt = $response->assertOk()->assertJsonPath('state', 'committed')->json();
        foreach (['total', 'cash_received', 'due'] as $key) {
            self::assertSame($updated['terms'][$key], $receipt[$key]);
        }
        $this->actingAs($this->owner);
        app(CompanyContext::class)->setCompany($this->company, $this->owner);
        $posted = DB::table('sales_invoices')->where('company_id', $this->company->id)->where('customer_id', $customer->id)
            ->where('public_id', $receipt['invoice_id'])->where('status', 'posted')->sole();
        self::assertTrue(BigDecimal::of($posted->grand_total_currency)->isEqualTo($receipt['total']));
        $lines = DB::table('sales_invoice_lines')->where('sales_invoice_id', $posted->id)->orderBy('line_number')
            ->get(['product_id', 'product_unit_id', 'quantity', 'unit_price']);
        self::assertCount(count($indices), $lines);
        foreach ($lines as $position => $line) {
            self::assertSame($this->items[$indices[$position]]->id, $line->product_id);
            self::assertSame($this->selections[$indices[$position]]->id, $line->product_unit_id);
            self::assertTrue(BigDecimal::of($line->quantity)->isEqualTo($position === 0 ? '2' : '1'));
            self::assertTrue(BigDecimal::of($line->unit_price)->isEqualTo('25.00'));
        }
        $this->assertDatabaseHas('customer_payments', ['company_id' => $this->company->id, 'customer_id' => $customer->id,
            'public_id' => $receipt['payment_id'], 'amount' => '1.00']);

        return compact('preview', 'correction', 'confirmation');
    }

    /**
     * @param  array<string,mixed>  $card
     * @param  list<int>  $indices
     */
    private function checkCard(array $card, array $indices, bool $history, string $source, bool $edited): void
    {
        $terms = $card['terms'];
        $total = BigDecimal::of('25.00')->multipliedBy(count($indices) + (int) $edited);
        self::assertSame((string) $total, $terms['total']);
        self::assertSame('1.00', $terms['cash_received']);
        self::assertSame((string) $total->minus('1.00'), $terms['due']);
        self::assertCount(count($indices), $terms['lines']);
        foreach ($indices as $position => $i) {
            $line = $terms['lines'][$position];
            self::assertSame($this->items[$i]->public_id, $line['product']['id']);
            self::assertSame($this->units[$i]->public_id, $line['unit']['id']);
            self::assertSame($edited && $position === 0 ? '2' : '1', $line['quantity']);
            self::assertSame('25.00', $line['unit_price']);
            self::assertSame(['kind' => 'catalogue'], $line['basis']);
            if ($history) {
                $offer = $line['offer']['source'];
                self::assertSame($source, $offer['source_invoice_id']);
                self::assertSame($line['unit']['id'], $offer['unit_id']);
                self::assertSame(sprintf('24.%02d', $i), $offer['unit_price']);
            } else {
                self::assertArrayNotHasKey('offer', $line);
            }
        }
    }
}
