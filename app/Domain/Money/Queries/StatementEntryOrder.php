<?php

declare(strict_types=1);

namespace App\Domain\Money\Queries;

/** Order the private rows before computing running balances; never compare IDs from different tables. */
final class StatementEntryOrder
{
    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function compare(array $a, array $b): int
    {
        return strcmp($a['date'], $b['date'])
            ?: strcmp((string) $a['created_at'], (string) $b['created_at'])
            ?: ($a['batch'] <=> $b['batch'])
            ?: (($a['position'] ?? 0) <=> ($b['position'] ?? 0))
            ?: ($a['id'] <=> $b['id']);
    }
}
