<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;

/** Inventory operations must verify their immutable effects before issuing a receipt. */
interface StockRecord
{
    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array;

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array;

    /**
     * @param  array<string,mixed>  $quote
     * @return array<string,mixed>
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array;

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string;
}
