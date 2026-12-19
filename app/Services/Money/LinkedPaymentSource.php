<?php

declare(strict_types=1);

namespace App\Services\Money;

use Illuminate\Validation\ValidationException;

/** A linked advance needs a visible source row even if its allocation was left blank. */
final readonly class LinkedPaymentSource
{
    private function __construct(private int $documentId, private bool $rowPresent) {}

    /**
     * A positive allocation already has a mandatory canonical document check.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $allocations
     */
    public static function forAdvance(?int $source, string $field, array $rows, array $allocations): ?self
    {
        if ($source === null || in_array($source, array_column($allocations, $field), true)) {
            return null;
        }

        return new self($source, in_array($source, array_column($rows, $field), true));
    }

    /** Resolve only after checking for a previously committed payment. */
    public function idForCreation(): int
    {
        if (! $this->rowPresent) {
            throw ValidationException::withMessages(['allocations' => __('money.payment_source_closed')]);
        }

        return $this->documentId;
    }
}
