<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AssistantWebFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

/**
 * Outside the default suites. Use the standard PHASE8_TEST_DB_* settings:
 * APP_ENV=testing PHASE8_ALLOW_DISPOSABLE_DB=1 ASSISTANT_ORDINARY_SAMPLES=20 \
 * php tests/Support/run-phase8-disposable.php -- --no-progress tests/Benchmarks/AssistantOrdinaryBenchmarkTest.php
 *
 * One warm Laravel process, one synthetic owner/company/database session. Fixed phase
 * order preserves a genuinely unused idle state before creating one pending review.
 * Disabled turns off both launcher flags while retaining the same entitlement.
 * Active means a completed turn awaiting human approval, not concurrent traffic.
 * After the GETs, time a separate series of quantity corrections, each followed
 * by a dashboard GET. No browser, network, Vite assets or provider calls.
 */
final class AssistantOrdinaryBenchmarkTest extends TestCase
{
    use AssistantWebFixture;
    use EnforcesDisposableDatabaseOwnership;

    private int $queries = 0;

    public function test_ordinary_pages_across_assistant_states(): void
    {
        $samples = getenv('ASSISTANT_ORDINARY_SAMPLES');
        if ($samples === false) {
            self::markTestSkipped('Opt in with ASSISTANT_ORDINARY_SAMPLES=20.');
        }
        self::assertMatchesRegularExpression('/^(?:[1-9]|[1-4][0-9]|50)$/D', $samples);

        try {
            $this->enterIsolatedDisposableSchema();
            self::assertStringContainsString('MariaDB', DB::scalar('SELECT VERSION()'));
            Http::preventStrayRequests();
            $this->freezeTime();
            $this->startWebAssistant();
            $this->withoutVite()->withCookie(config('session.cookie'), $this->sessionId);
            config(['ai_assistant.enabled' => false, 'session.lottery' => [0, 100]]);
            DB::listen(function (): void {
                $this->queries++;
            });

            $rows = [];
            foreach (['disabled', 'enabled_idle', 'active_pending_review'] as $state) {
                $enabled = $state !== 'disabled';
                config(['assistant_platform.enabled' => $enabled]);
                if ($state === 'active_pending_review') {
                    $this->token = session()->token();
                    $this->selection = (string) session('assistant_company_generation');
                    $card = $this->api('turn', [
                        'request_key' => (string) Str::uuid(),
                        'input' => ['kind' => 'text', 'text' => self::SALE_AR],
                    ])->assertOk()->assertJsonPath('terms.total', '172.00')->json();
                    $operation = $card['operation_ref'];
                    self::assertIsString($operation);
                    $this->assertPending($operation);
                } else {
                    $this->assertDatabaseCount('assistant_operations', 0);
                }

                foreach (['dashboard', 'invoices.index'] as $route) {
                    $url = 'https://localhost'.route($route, [], false);
                    $this->measureGet($url, $enabled); // Exclude one warm-up per cell.
                    $counts = $times = [];
                    for ($i = 0; $i < (int) $samples; $i++) {
                        [$counts[], $times[]] = $this->measureGet($url, $enabled);
                    }
                    $rows[] = [
                        'state' => $state, 'route' => $route, 'samples' => (int) $samples,
                        'sql_count' => self::percentiles($counts),
                        'elapsed_us' => self::percentiles($times),
                    ];
                }
            }
            $edits = $editTimes = $gets = $getTimes = [];
            $url = 'https://localhost'.route('dashboard', [], false);
            for ($i = 0; $i <= (int) $samples; $i++) {
                $quantity = $i % 2 === 0 ? '5' : '4';
                $input = Arr::only($card, ['operation_ref', 'review_ref', 'revision']) + [
                    'request_key' => (string) Str::uuid(),
                    'change' => ['kind' => 'set_quantity', 'line_ref' => $card['terms']['lines'][0]['line_ref'], 'quantity' => $quantity],
                ];
                $this->queries = 0;
                $start = hrtime(true);
                $response = $this->api('revise', $input);
                $time = intdiv(hrtime(true) - $start, 1000);
                $queries = $this->queries;
                $card = $response->assertOk()->assertJsonPath('terms.total', $quantity === '5' ? '197.00' : '172.00')
                    ->assertJsonPath('operation_ref', $operation)->assertJsonPath('revision', $i + 2)->json();
                [$get, $getTime] = $this->measureGet($url, true);
                if ($i > 0) {
                    $edits[] = $queries;
                    $editTimes[] = $time;
                    $gets[] = $get;
                    $getTimes[] = $getTime;
                }
            }
            foreach ([['revise', $edits, $editTimes], ['dashboard', $gets, $getTimes]] as [$route, $counts, $times]) {
                $rows[] = ['state' => 'active_correction', 'route' => $route, 'samples' => (int) $samples,
                    'sql_count' => self::percentiles($counts), 'elapsed_us' => self::percentiles($times)];
            }
            $this->assertPending($operation);
            $this->assertDatabaseCount('sales_invoices', 1);
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }

        foreach ($rows as $row) {
            fwrite(STDOUT, json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL);
        }
    }

    private function assertPending(string $operation): void
    {
        $this->assertDatabaseHas('assistant_operations', [
            'operation_ref' => $operation, 'company_id' => $this->company->id,
            'actor_id' => $this->owner->id, 'channel' => 'web', 'state' => 'awaiting_confirmation',
        ]);
    }

    /** @return array{int,int} Laravel QueryExecuted events and monotonic microseconds */
    private function measureGet(string $url, bool $enabled): array
    {
        app(CompanyContext::class)->clearSessionless();
        auth()->forgetGuards();
        $this->queries = 0;
        $start = hrtime(true);
        $response = $this->get($url);
        $elapsed = hrtime(true) - $start;
        $count = $this->queries;

        $response->assertOk()->assertSessionHas('active_company_id', $this->company->id);
        $this->assertAuthenticatedAs($this->owner);
        self::assertSame($this->sessionId, session()->getId());
        self::assertSame($enabled, str_contains($response->getContent(), 'class="aw-trigger"'));
        self::assertGreaterThan(0, $count);

        return [$count, intdiv($elapsed, 1000)];
    }

    /** @param non-empty-list<int> $values
     * @return array{p50:int,p95:int} Nearest ranks, without interpolation.
     */
    private static function percentiles(array $values): array
    {
        sort($values, SORT_NUMERIC);
        $n = count($values);

        return ['p50' => $values[intdiv($n - 1, 2)], 'p95' => $values[intdiv(95 * $n - 1, 100)]];
    }
}
