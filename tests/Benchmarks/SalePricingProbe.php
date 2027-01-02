<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;

/** One connection, real outer commits. Never retain SQL or bindings. */
final class SalePricingProbe
{
    private bool $active = false;

    private bool $rolledBack = false;

    private int $queries = 0;

    private ?int $firstLock = null;

    private ?int $commit = null;

    public function __construct(private Connection $db)
    {
        $db->beforeExecuting(function (string $sql): void {
            if (! $this->active) {
                return;
            }
            $this->queries++;
            if ($this->firstLock === null && $this->db->transactionLevel() > 0
                && preg_match('/\b(?:for\s+update|lock\s+in\s+share\s+mode|for\s+share)\b/i', $sql)) {
                $this->firstLock = hrtime(true);
            }
        });
        $events = $db->getEventDispatcher();
        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($this->active && $event->connection === $this->db && $this->firstLock !== null && ! $this->db->transactionLevel()) {
                $this->commit ??= hrtime(true);
            }
        });
        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($this->active && $event->connection === $this->db && ! $this->db->transactionLevel()) {
                $this->rolledBack = true;
            }
        });
    }

    /** @return array{mixed,array{sql:int,elapsed_us:int,first_lock_to_commit_us:int}} */
    public function measure(callable $request): array
    {
        if ($this->db->transactionLevel()) {
            throw new LogicException('Benchmark requires top-level requests.');
        }
        $this->queries = 0;
        $this->rolledBack = false;
        $this->firstLock = $this->commit = null;
        $this->active = true;
        try {
            $start = hrtime(true);
            $response = $request();
            $end = hrtime(true);
        } finally {
            $this->active = false;
        }

        return [$response, $this->metrics($end - $start)];
    }

    /** @return array{sql:int,elapsed_us:int,first_lock_to_commit_us:int} */
    private function metrics(int $elapsed): array
    {
        if ($this->rolledBack || $this->db->transactionLevel() || $this->firstLock === null || $this->commit === null) {
            throw new LogicException('Missing locking read or outer commit.');
        }

        return ['sql' => $this->queries, 'elapsed_us' => intdiv($elapsed, 1000),
            'first_lock_to_commit_us' => intdiv($this->commit - $this->firstLock, 1000)];
    }

    /** @param non-empty-list<int> $values
     * @return array{p50:int,p95:int} */
    public static function percentiles(array $values): array
    {
        sort($values, SORT_NUMERIC);
        $n = count($values);

        return ['p50' => $values[intdiv(50 * $n + 99, 100) - 1], 'p95' => $values[intdiv(95 * $n + 99, 100) - 1]];
    }
}
