<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Domain\Sales\Documents\DocumentData;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;

/** Internal precondition for manager requests, separate from the persisted retry intent. */
final readonly class FinancialShareReview
{
    public function __construct(public ?string $proof) {}

    /** @param array<string,mixed> $scope */
    public static function fingerprint(Company $company, User $actor, string $type, int $id, string $requestKey, array $scope, DocumentData $preview): string
    {
        $content = $preview->toArray();
        // A selected frozen copy can approve an identical reissue. Only its issuance instant is incidental.
        unset($content['document']['issued_at']);
        $content['document']['timezone'] ??= $company->timezone;

        $payload = app(IssuedDocumentContent::class)->canonical([
            'purpose' => 'financial-share-review-v1',
            'company' => $company->id, 'actor' => $actor->id,
            'subject' => $type, 'id' => $id, 'request' => $requestKey,
            'scope' => $scope, 'content' => $content,
        ]);

        return hash_hmac('sha256', $payload, Crypt::getKey());
    }
}
