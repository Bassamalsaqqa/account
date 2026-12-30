<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;

/** Saving any reviewed draft requires evidence for a later comparison with the same document. */
interface DocumentRecord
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
     * @return array{id:string,number:?string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array;

    /**
     * @param  array<string,mixed>  $quote
     * @return array<mixed>
     */
    public static function receiptEvidence(array $quote): array;

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string;
}
