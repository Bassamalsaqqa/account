<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Operations\SaleReceipt;
use App\Application\AI\Workflows\CashWorkflows;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Re-read financial evidence before rendering. A queued card cannot establish current authority. */
final readonly class MessageReviews
{
    public function __construct(private AssistantOperations $operations, private SaleReceipt $receipts) {}

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    public function resolve(AssistantIdentity $who, object $job, array $payload): array
    {
        if (isset($payload['card']['workflow_version'])) {
            return app(CashMessages::class)->forDelivery($who, $job, $payload);
        }
        $card = $payload['card'];
        $review = in_array($card['kind'], ['review', 'choice'], true);
        $permissions = $who->lock($review);
        $who->requireSale($permissions, ! $review);
        $row = $this->operations->load($who, $job->operation);
        if ($row->binding !== $who->binding || $card['operation_ref'] !== $job->operation
            || $job->revision !== ($card['revision'] ?? null)) {
            throw AssistantFault::denied();
        }
        if ($review) {
            $this->operations->checkParent($row, $card);
            if ($row->authority !== $who->authority($permissions) || $this->operations->unpack($row)['card'] !== $card) {
                throw AssistantFault::stale();
            }
        } elseif (isset($payload['lookup'])) {
            if ($payload['lookup']['operation_ref'] !== $job->operation) {
                throw AssistantFault::denied();
            }
            $current = $this->operations->status($who, $row, $payload['lookup']);
            if ($current['kind'] !== $card['kind'] || $current['state'] !== $card['state']
                || ($current['kind'] === 'receipt' && $current !== $card)) {
                throw AssistantFault::stale();
            }
            $payload['card'] = $current;
            if ($current['kind'] === 'receipt') {
                $payload['document_status'] = $this->receipts->paymentStatus($who, $current);
            }
        } elseif ($card['state'] !== 'cancelled' || $row->state !== 'cancelled') {
            throw AssistantFault::stale();
        }

        return $payload;
    }

    /** Recheck only the original document under the identity that reserved this delivery.
     * @param array<string,mixed> $card */
    public function receiptStatus(AssistantIdentity $who, array $card): string
    {
        return match ($card['kind']) {
            'receipt' => $this->receipts->paymentStatus($who, $card),
            'work_receipt' => app(CashWorkflows::class)->documentStatus($who, $card),
            default => throw AssistantFault::denied(),
        };
    }

    /** The hold can consume the last unit. Check the review again without requesting more capacity.
     * @param array<string,mixed> $card */
    public function requireCurrent(Company $company, User $actor, object $job, array $card): void
    {
        if (config('assistant_platform.workflows_enabled') !== true
            || ! DB::table('assistant_operations')->where('company_id', $company->id)->where('actor_id', $actor->id)
                ->where('channel', 'messaging')->where('workspace', $job->binding)->where('binding', $job->binding)
                ->where('operation_ref', $job->operation)->where('action_family', $card['action'] ?? 'sale.cash.partial')
                ->where('review_ref', $card['review_ref'])->where('revision', $card['revision'])
                ->where('state', $card['state'])->whereNull('request_key')->whereNotNull('sealed_review')
                ->where('expires_at', '>', now('UTC'))->exists()) {
            throw AssistantFault::stale();
        }
    }
}
