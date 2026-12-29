<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

/** Untrusted document hints only. No instruction text, amounts, record IDs or actions. */
final readonly class InvoiceDocument
{
    public string $confidence;

    public int $page;

    public function __construct(public string $supplier, public string $number)
    {
        $this->confidence = 'unverified';
        $this->page = 1;
    }

    public function fingerprint(string $scope): string
    {
        $identity = mb_strtolower(trim($this->supplier)."\0".trim($this->number));

        return hash_hmac('sha256', $identity, $scope);
    }
}
