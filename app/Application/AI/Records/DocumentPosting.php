<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Platform\TenantWriteAccess;
use App\Models\CommandReceipt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/** One instance per approval. Only its verified evidence survives the transaction. */
abstract class DocumentPosting implements PostedRecord
{
    private ?string $executionHash = null;

    private ?string $proof = null;

    final protected function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): void
    {
        if (! in_array($action, $this->available($who, $who->lock(! $viewOnly), $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(TenantWriteAccess::class)->assertWritable($who->company->id);
        }
    }

    final public static function hasEvidence(int $company, string $key): bool
    {
        return CommandReceipt::where('company_id', $company)->where('idempotency_key', $key)->lockForUpdate()->first() !== null;
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:string}
     */
    final public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $profile = RecordProfile::forAction($quote['action']);
        $this->authorize($who, $quote['action']);
        $approval->consumePost($who, $quote, $key, $profile);
        $this->proof = $this->executionHash = null;
        [$record, $this->executionHash] = $this->issue($who, $quote, $key);

        return $record;
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{array{id:string,number:string}, string}
     */
    abstract protected function issue(AssistantIdentity $who, array $quote, string $key): array;

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    abstract protected function verify(AssistantIdentity $who, string $source, array $terms, array $record, string $key, ?string $executionHash): PostingProof;

    /** @return list<string> */
    final public function receiptEvidence(): array
    {
        return [$this->proof ?? throw AssistantFault::unavailable()];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    final public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key, array $evidence = []): string
    {
        $hash = $this->executionHash;
        $this->executionHash = $this->proof = null;
        $this->authorize($who, $action, true);
        try {
            $source = $terms['source']['operation_ref'] ?? null;
            if (! is_string($source)) {
                throw AssistantFault::unavailable();
            }
            $proof = $this->verify($who, $source, $terms, $record, $key, $hash);
            if ($hash !== null) {
                $this->proof = $proof->digest;
            } elseif ($evidence !== [$proof->digest] && $evidence !== [$proof->legacy]) {
                throw AssistantFault::unavailable();
            }

            return $proof->status;
        } catch (InvalidArgumentException|AuthorizationException|ModelNotFoundException) {
            throw AssistantFault::unavailable();
        }
    }
}
