<?php

declare(strict_types=1);

namespace App\Domain\Money\Queries;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Read-only currency conversion legs. Payment principal occurs once; these reclassify its consumed credit. */
final class CrossCurrencySettlementQuery
{
    /** @param list<int> $partyIds
     * @return list<array<string, mixed>>
     */
    public function legs(int $companyId, array $partyIds, string $domain, bool $activeOnly = false): array
    {
        if (! in_array($domain, ['customer', 'vendor'], true)) {
            throw new InvalidArgumentException('Invalid settlement domain.');
        }
        $vendor = $domain === 'vendor';
        $documentTable = $vendor ? 'purchases' : 'sales_invoices';
        $documentKey = $vendor ? 'purchase_id' : 'sales_invoice_id';
        $partyKey = $domain.'_id';
        $paymentKey = $domain.'_payment_id';
        $query = DB::table($domain.'_payment_allocations as a')->join($domain.'_payments as p', 'p.id', '=', 'a.'.$paymentKey)
            ->leftJoin('opening_trade_items as o', 'o.id', '=', 'a.opening_trade_item_id')
            ->leftJoin($documentTable.' as d', 'd.id', '=', 'a.'.$documentKey)
            ->leftJoin($domain.'_payment_application_events as e', 'e.id', '=', 'a.application_event_id')
            ->leftJoin('posting_batches as pb', fn ($join) => $join->on('pb.id', '=', 'p.posting_batch_id')->on('pb.company_id', '=', 'p.company_id'))
            ->leftJoin('posting_batches as pr', 'pr.id', '=', 'p.reversal_posting_batch_id')
            ->leftJoin('posting_batches as er', 'er.id', '=', 'e.reversal_posting_batch_id')
            ->where('a.company_id', $companyId)->where('p.company_id', $companyId)
            ->whereIn('p.'.$partyKey, $partyIds)->whereNotNull('p.posting_batch_id')
            ->where(fn ($targets) => $targets
                ->where(fn ($q) => $q->whereNull('a.opening_trade_item_id')
                    ->where('d.company_id', $companyId)->whereColumn('d.'.$partyKey, 'p.'.$partyKey)
                    ->whereColumn('d.currency_code', '!=', 'p.currency_code'))
                ->orWhere(fn ($q) => $q->whereNull('a.'.$documentKey)
                    ->where('o.company_id', $companyId)->where('o.side', $domain)
                    ->whereColumn('o.'.$partyKey, 'p.'.$partyKey)->whereNotNull('o.posting_batch_id')
                    ->whereColumn('o.currency_code', '!=', 'p.currency_code')))
            ->where(fn ($q) => $q->whereNull('a.application_event_id')->orWhere(fn ($q) => $q->where('e.company_id', $companyId)->whereColumn('e.'.$paymentKey, 'p.id')->whereNotNull('e.applied_at')));
        if ($activeOnly) {
            $query->where('p.is_reversed', false)->where(fn ($q) => $q->whereNull('a.application_event_id')->orWhereNull('e.reversed_at'));
        }
        $rows = $query->orderBy('a.id')->get(['a.id', 'a.allocated_amount', 'a.payment_currency_amount', 'p.'.$partyKey.' as party_id',
            'p.currency_code as payment_currency', DB::raw('COALESCE(d.currency_code, o.currency_code) as document_currency'), 'p.payment_number', 'p.payment_date', 'p.created_at', 'p.is_reversed',
            'pb.posted_at as payment_posted_at', 'a.application_event_id',
            DB::raw('COALESCE(d.posting_batch_id, o.posting_batch_id) as document_batch'),
            'p.posting_batch_id', 'p.reversal_posting_batch_id', 'p.reversed_at', 'e.applied_at', 'e.posting_batch_id as application_batch',
            'e.reversal_posting_batch_id as application_reversal_batch', 'e.application_date', 'e.reversed_at as event_reversed_at',
            'pr.posting_date as payment_reversal_date', 'er.posting_date as event_reversal_date']);
        $legs = [];
        foreach ($rows as $row) {
            $date = $row->application_date ?? $row->payment_date;
            // An application with no FX journal follows its two sources. A future
            // reversal must never change the ordering of the original statement.
            $batch = $row->applied_at === null
                ? $row->posting_batch_id
                : ($row->application_batch ?? max($row->posting_batch_id, $row->document_batch));
            foreach ([[$row->payment_currency, BigDecimal::of($row->payment_currency_amount)], [$row->document_currency, BigDecimal::of($row->allocated_amount)->negated()]] as [$currency, $amount]) {
                $leg = ['id' => (int) $row->id, 'party_id' => (int) $row->party_id, 'date' => $date, 'currency' => $currency,
                    'number' => $row->payment_number, 'amount' => (string) $amount, 'created_at' => $row->applied_at ?? $row->payment_posted_at ?? $row->created_at, 'reversal' => false,
                    'batch' => $batch, 'position' => 1];
                $legs[] = $leg;
                if (! $activeOnly && ($row->is_reversed || $row->event_reversed_at !== null)) {
                    $reversedDate = $row->event_reversal_date ?? $row->payment_reversal_date;
                    if ($reversedDate === null) {
                        throw new InvalidArgumentException('Cross-currency settlement reversal business date is missing.');
                    }
                    // Both payment reversal actions unwind applications newest first,
                    // then the original allocations and finally the payment principal.
                    $legs[] = array_replace($leg, ['date' => $reversedDate, 'amount' => (string) $amount->negated(), 'reversal' => true,
                        'created_at' => $row->event_reversed_at ?? $row->reversed_at,
                        'batch' => $row->reversal_posting_batch_id ?? $row->application_reversal_batch ?? PHP_INT_MAX,
                        'position' => -1 - (int) $row->application_event_id]);
                }
            }
        }

        return $legs;
    }
}
