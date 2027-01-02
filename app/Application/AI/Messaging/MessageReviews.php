<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantOperations;
use App\Application\AI\Operations\SaleReceipt;
use App\Application\AI\Sales\SalePricing;
use App\Application\AI\Sales\SaleQuote;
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
        if (config('assistant_platform.workflows_enabled') !== true || $job->operation !== $card['operation_ref']
            || $job->revision !== $card['revision'] || ! in_array($card['kind'], ['review', 'choice', 'work_review'], true)
            || $card['state'] !== ($card['kind'] === 'choice' ? 'needs_choice' : 'awaiting_confirmation')) {
            throw AssistantFault::stale();
        }
        DB::transaction(function () use ($company, $actor, $job, $card) {
            $cash = $card['kind'] === 'work_review';
            [$who, $permissions] = AssistantIdentity::lockedDelivery($company, $actor, $job->binding, $cash);
            if ($cash) {
                $row = app(CashWorkflows::class)->load($who, $job->operation);
                if ($row->request_key !== null || app(CashMessages::class)->currentReview($who, $row, $permissions) !== $card) {
                    throw AssistantFault::stale();
                }

                return;
            }

            $who->requireSale($permissions);
            $row = $this->operations->load($who, $job->operation);
            $this->operations->checkParent($row, $card);
            $saved = $this->operations->unpack($row);
            if ($row->binding !== $who->binding || $row->request_key !== null
                || $row->authority !== $who->authority($permissions) || $saved['card'] !== $card) {
                throw AssistantFault::stale();
            }
            if ($card['kind'] === 'choice') {
                $this->checkChoice($who, $saved['quote'], $card);
            } else {
                app(SaleQuote::class)->recheck($who->company, $who->actor, $saved['quote']);
            }
        }, 3);
    }

    /** A rebuild mints new button tokens. Compare the records and labels behind each original button.
     * @param array<string,mixed> $quote
     * @param array<string,mixed> $card */
    private function checkChoice(AssistantIdentity $who, array $quote, array $card): void
    {
        $fresh = app(SalePricing::class)->build($who->company, $who->actor, $quote['private']['input']);
        $labels = $who->labels();
        if (! isset($fresh['choice']) || $card['company'] !== $labels['company'] || $card['actor'] !== $labels['actor']
            || $card['field'] !== $fresh['choice']['field'] || $card['options'] !== $quote['choice']['options']
            || $this->choices($quote) !== $this->choices($fresh)) {
            throw AssistantFault::stale();
        }
    }

    /** @param array<string,mixed> $quote
     * @return list<array{string,string}> */
    private function choices(array $quote): array
    {
        $input = $quote['private']['input'];
        $choices = [];
        foreach ($quote['choice']['options'] as $option) {
            $choices[] = [$input['choices'][$option['choice_ref']] ?? throw AssistantFault::stale(), $option['label']];
        }

        return $choices;
    }
}
