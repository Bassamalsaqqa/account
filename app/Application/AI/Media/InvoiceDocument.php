<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use App\Application\AI\SalesProposalSchema;
use Illuminate\Support\Str;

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
        $identity = mb_strtolower(Str::squish($this->supplier)."\0".Str::squish($this->number));

        return hash_hmac('sha256', (new SalesProposalSchema)->normalizeDigits($identity), $scope);
    }
}
