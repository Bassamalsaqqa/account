<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\DisposableMariaDbSchema;
use Tests\Support\StrictBarrier;

final class CrossChannelPaymentConcurrencyTest extends PaymentRetryTestCase
{
    private DisposableMariaDbSchema $fixture;

    public function refreshDatabase(): void
    {
        // Independent connections need committed fixtures outside the runner's shared schema.
        DisposableMariaDbSchema::assertPrimarySchema(DB::connection()->getDatabaseName());
        $this->fixture = DisposableMariaDbSchema::create();
        $this->beforeApplicationDestroyed(fn () => $this->fixture->drop());
        $this->fixture->migrate();
        $this->fixture->switchLaravelConnection();
    }

    public function test_waiting_requests_see_the_winner_after_the_company_lock_is_released(): void
    {
        foreach (self::SOURCES as $source) {
            foreach (['cash', 'check'] as $first) {
                foreach (['cash', 'check'] as $second) {
                    $key = "race-$source-$first-$second";
                    $winner = $this->paymentRequest($source, $first, $key);
                    $retry = $this->paymentRequest($source, $second, $key);
                    $this->race($key, $winner, $retry, $first === $second);
                }
            }
        }
    }

    private function race(string $key, array $winner, array $retry, bool $identical): void
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Support/Phase7/payment-retry-worker.php')],
            base_path(), $this->fixture->environment());
        $worker->setInput(json_encode([$this->company->id, $this->owner->id, $retry, $identical], JSON_THROW_ON_ERROR));
        $worker->setTimeout(45);

        try {
            [$id, $history] = DB::transaction(function () use ($winner, $worker) {
                $posted = $this->submitPayment(...$winner);
                $worker->start();
                StrictBarrier::await(
                    static fn () => str_starts_with($worker->getOutput(), 'locking:'),
                    static fn () => $worker->isRunning(),
                );
                $this->assertSame('locking:', $worker->getOutput());

                return [$posted->id, $this->paymentHistory()];
            });

            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertSame($identical ? "locking:posted-$id" : 'locking:conflict', $worker->getOutput(), $key);
            $this->assertSame($history, $this->paymentHistory(), $key);
        } finally {
            $worker->stop();
        }
    }
}
