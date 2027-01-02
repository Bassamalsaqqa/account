<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Use the same human approval sequence through the session and device transports. */
trait AssistantInvoiceApproval
{
    private const VERSION = [
        'records' => 'record_version', 'drafts' => 'draft_version', 'posting' => 'posting_version',
        'purchases' => 'purchase_version', 'amendments' => 'amendment_version', 'receiving' => 'receiving_version',
        'stock_openings' => 'stock_opening_version', 'returns' => 'return_version',
    ];

    /** @param array<string,mixed> $form */
    private function review(string $profile, string $action, array $form): TestResponse
    {
        return $this->api($profile.'/prepare', [self::VERSION[$profile] => 1, 'request_key' => (string) Str::uuid(),
            'action' => $action, 'form' => $form]);
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function event(array $review, string $profile = 'posting'): array
    {
        self::assertSame(Json::computeDigest(Arr::only($review, ['action', 'terms'])), $review['review_digest']);
        $input = ['protocol_version' => 1, self::VERSION[$profile] => 1, 'request_key' => (string) Str::uuid(),
            'client_event_id' => (string) Str::uuid()] + Arr::only($review, ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']);

        return $input + ['payload_digest' => Json::computeDigest($input)];
    }

    /** @return array<string,mixed> */
    private function draft(string $quantity = '2', ?string $price = null, ?string $tax = null, ?string $due = null): array
    {
        $form = ['customer' => 'Al Nada Books', 'document_locale' => 'en', 'warehouse' => null, 'due_date' => $due,
            'lines' => [['product' => 'ST-301', 'unit_code' => 'test-ream', 'quantity' => $quantity, 'unit_price' => $price, 'tax_code' => $tax]]];
        $review = $this->review('records', 'sale.draft', $form)->assertOk()->json();

        return $this->api('records/confirm', $this->event($review, 'records'))->assertOk()->json();
    }

    /** @param array<string,mixed> $draft */
    private function posting(array $draft): TestResponse
    {
        return $this->review('posting', 'sale.post_credit', ['source' => $draft['operation_ref']]);
    }

    /** @param array<string,mixed> $event */
    private function lookup(array $event, string $profile = 'posting'): TestResponse
    {
        return $this->api($profile.'/status', [self::VERSION[$profile] => 1, 'lookup_id' => (string) Str::uuid()]
            + Arr::only($event, ['operation_ref', 'request_key', 'client_event_id', 'payload_digest']));
    }
}
