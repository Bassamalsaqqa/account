<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AssistantWebFixture;
use Tests\Support\EnforcesDisposableDatabaseOwnership;
use Tests\TestCase;

/**
 * Rotate all six request orders, with one warm-up before measuring.
 * Run via run-phase8-disposable.php with ASSISTANT_ORDINARY_SAMPLES=30.
 */
final class MatchedIdleTest extends TestCase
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

            foreach (array_keys(config('assistant_platform')) as $flag) {
                if (str_ends_with($flag, '_enabled') && $flag !== 'workflows_enabled') {
                    config(['assistant_platform.'.$flag => false]);
                }
            }
            $rows = [];
            $orders = ['012', '210', '120', '021', '201', '102'];
            foreach (['dashboard', 'invoices.index'] as $route) {
                $url = 'https://localhost'.route($route, [], false);
                $cells = [];
                for ($i = -1; $i < (int) $samples; $i++) {
                    foreach (str_split($i < 0 ? '012' : $orders[$i % 6]) as $id) {
                        $state = ['disabled', 'idle', 'idle_base_records'][$id];
                        config(['assistant_platform.enabled' => $id !== '0',
                            'assistant_platform.records_enabled' => $id === '2']);
                        $values = $this->measureGet($url, $id !== '0');
                        if ($i >= 0) {
                            foreach ($values as $metric => $value) {
                                $cells[$state][$metric][] = $value;
                            }
                        }
                    }
                }
                foreach ($cells as $state => $metrics) {
                    foreach ($metrics as $metric => $values) {
                        $delta = array_map(fn ($v, $b) => $v - $b, $values, $cells['disabled'][$metric]);
                        $rows[] = compact('route', 'state', 'metric', 'values') + [
                            'absolute' => self::percentiles($values),
                            'paired_difference_from_disabled' => self::percentiles($delta),
                        ];
                    }
                }
                $this->assertDatabaseCount('assistant_operations', 0);
            }
        } finally {
            $this->exitAndVerifyIsolatedDisposableSchema();
        }

        foreach ($rows as $row) {
            fwrite(STDOUT, json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL);
        }
    }

    private static function cpu(): int
    {
        $r = getrusage();

        return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000000 + $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
    }

    /** @return array{sql:int,elapsed_us:int,cpu_us:int,bytes:int} */
    private function measureGet(string $url, bool $enabled): array
    {
        app(CompanyContext::class)->clearSessionless();
        auth()->forgetGuards();
        $this->queries = 0;
        $cpu = self::cpu();
        $start = hrtime(true);
        $response = $this->get($url);
        $elapsed = hrtime(true) - $start;
        $cpu = self::cpu() - $cpu;
        $count = $this->queries;

        $response->assertOk()->assertSessionHas('active_company_id', $this->company->id);
        $this->assertAuthenticatedAs($this->owner);
        self::assertSame($this->sessionId, session()->getId());
        self::assertSame($enabled, str_contains($response->getContent(), 'class="aw-trigger"'));
        self::assertGreaterThan(0, $count);

        self::assertSame(config('assistant_platform.records_enabled'), str_contains($response->getContent(), 'class="aw-record-form"'));

        return ['sql' => $count, 'elapsed_us' => intdiv($elapsed, 1000), 'cpu_us' => $cpu, 'bytes' => strlen($response->getContent())];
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
