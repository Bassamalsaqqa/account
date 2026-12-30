<?php

declare(strict_types=1);

namespace App\Domain\Sales\Queries;

use App\Domain\Money\Queries\CrossCurrencySettlementQuery;
use App\Domain\Money\Queries\StatementEntryOrder;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\OpeningTradeItem;
use App\Models\PostingBatch;
use App\Models\PublicShare;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Services\Money\ReceivablePositionAsOf;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionMethod;

class CustomerStatementQuery
{
    /**
     * Generate chronological statement grouped by currency with aging breakdown.
     *
     * @return array{
     *     customer: Customer,
     *     from_date: ?string,
     *     to_date: ?string,
     *     currencies: array<string, array{
     *         currency: string,
     *         opening_balance: string,
     *         closing_balance: string,
     *         total_debits: string,
     *         total_credits: string,
     *         entries: list<array{
     *             date: string,
     *             type: string,
     *             number: string,
     *             reference: ?string,
     *             description: string,
     *             debit: string,
     *             credit: string,
     *             balance: string,
     *         }>,
     *         aging: array{
     *             unspecified: string,
     *             current: string,
     *             days_1_30: string,
     *             days_31_60: string,
     *             days_61_90: string,
     *             days_90_plus: string,
     *             total: string,
     *         }
     *     }>
     * }
     */
    public function execute(Customer $customer, ?string $fromDate = null, ?string $toDate = null): array
    {
        $context = app(CompanyContext::class);
        if (! $context->hasCompany() || (int) $context->companyId() !== (int) $customer->company_id) {
            throw new NoActiveCompanyException('Customer statements require matching company context.');
        }

        return $this->read($customer, $fromDate, $toDate);
    }

    /** @return array<string, mixed> */
    public function executeForShare(PublicShare $share, Customer $customer): array
    {
        if ($share->subject_type !== PublicShare::SUBJECT_CUSTOMER_STATEMENT || (int) $share->company_id !== (int) $customer->company_id
            || (int) $share->subject_id !== (int) $customer->id || ! $share->is_active || $share->isExpired()) {
            throw new InvalidArgumentException('Statement share does not authorize this customer.');
        }

        return $this->read($customer);
    }

    /** @return array<string, mixed> */
    private function read(Customer $customer, ?string $fromDate = null, ?string $toDate = null): array
    {
        $companyId = $customer->company_id;

        // Historical lifecycle follows financial business dates, not today's status.
        $invoices = $this->documentsAtCutoff(SalesInvoice::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customer->id), $toDate);

        $returns = $this->documentsAtCutoff(SalesReturn::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->with(['salesInvoice' => fn ($q) => $q->where('company_id', $companyId)->select(['id', 'company_id', 'invoice_number'])]), $toDate);

        $payments = CustomerPayment::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->with(['postingBatch:id,company_id,posted_at', 'reversalPostingBatch'])
            ->get();

        $openingItems = OpeningTradeItem::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customer->id)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->whereNotNull('posting_batch_id')
            ->with(['postingBatch', 'reversalPostingBatch'])
            ->when($toDate !== null, fn ($q) => $q->where('opening_date', '<=', $toDate))
            ->get();

        // Group by currency
        /** @var array<string, true> $currencies */
        $currencies = [];

        // Build raw ledger rows
        $rawRows = [];

        foreach ($openingItems as $item) {
            $curr = $item->currency_code;
            $currencies[$curr] = true;
            $rawRows[] = [
                'date' => (string) Carbon::parse($item->opening_date)->toDateString(),
                'due_date' => $item->due_date ? (string) Carbon::parse($item->due_date)->toDateString() : null,
                'type' => 'opening_balance',
                'number' => $item->original_reference ?: ('OPEN-'.$item->public_id),
                'reference' => $item->original_reference,
                'description' => __('accounting.opening_balance', [], $customer->preferred_locale ?: 'ar').($item->original_reference ? ' #'.$item->original_reference : ''),
                'currency' => $curr,
                'debit' => BigDecimal::of((string) $item->amount_currency),
                'credit' => BigDecimal::zero(),
                'created_at' => $item->postingBatch?->posted_at ?? $item->created_at,
                'id' => (int) $item->id,
                'batch' => $item->posting_batch_id,
                'invoice' => null,
            ];

            if ($item->hasCanonicalReversal()) {
                $revDate = $item->reversalPostingBatch?->posting_date?->toDateString()
                    ?? ($item->reversed_at ? Carbon::parse($item->reversed_at)->toDateString() : Carbon::parse($item->opening_date)->toDateString());
                if ($toDate === null || $revDate <= $toDate) {
                    $rawRows[] = [
                        'date' => $revDate,
                        'due_date' => null,
                        'type' => 'reversal',
                        'number' => 'REV-'.($item->original_reference ?: $item->public_id),
                        'reference' => $item->original_reference,
                        'description' => __('accounting.reversal', [], $customer->preferred_locale ?: 'ar').' #'.($item->original_reference ?: $item->public_id),
                        'currency' => $curr,
                        'debit' => BigDecimal::zero(),
                        'credit' => BigDecimal::of((string) $item->amount_currency),
                        'created_at' => $item->reversed_at,
                        'id' => (int) $item->id,
                        'batch' => $item->reversal_posting_batch_id,
                        'invoice' => null,
                    ];
                }
            }
        }

        foreach ($invoices as $inv) {
            $curr = $inv->currency_code;
            $currencies[$curr] = true;
            $rawRows[] = [
                'date' => (string) $inv->issue_date->format('Y-m-d'),
                'due_date' => (string) $inv->due_date?->format('Y-m-d'),
                'type' => 'invoice',
                'number' => $inv->invoice_number,
                'reference' => null,
                'description' => __('sales.sales_invoice', [], $customer->preferred_locale ?: 'ar').' #'.$inv->invoice_number,
                'currency' => $curr,
                'debit' => BigDecimal::of((string) $inv->grand_total_currency),
                'credit' => BigDecimal::zero(),
                'created_at' => $inv->posted_at ?? $inv->created_at,
                'id' => (int) $inv->id,
                'batch' => $inv->posting_batch_id ?? 0,
                'invoice' => $inv,
            ];
        }

        foreach ($returns as $ret) {
            $curr = $ret->currency_code;
            $currencies[$curr] = true;
            $rawRows[] = [
                'date' => (string) $ret->issue_date->format('Y-m-d'),
                'due_date' => null,
                'type' => 'return',
                'number' => $ret->return_number,
                'reference' => $ret->salesInvoice?->invoice_number,
                'description' => __('sales.sales_return', [], $customer->preferred_locale ?: 'ar').' #'.$ret->return_number,
                'currency' => $curr,
                'debit' => BigDecimal::zero(),
                'credit' => BigDecimal::of((string) $ret->grand_total_currency),
                'created_at' => $ret->posted_at ?? $ret->created_at,
                'id' => (int) $ret->id,
                'batch' => $ret->posting_batch_id ?? PHP_INT_MAX,
                'invoice' => null,
            ];
        }

        foreach ($payments as $pay) {
            $curr = $pay->currency_code;
            $currencies[$curr] = true;

            $rawRows[] = [
                'date' => (string) $pay->payment_date->format('Y-m-d'),
                'due_date' => null,
                'type' => 'payment',
                'number' => $pay->payment_number,
                'reference' => $pay->reference_number,
                'description' => __('sales.customer_payment', [], $customer->preferred_locale ?: 'ar').' #'.$pay->payment_number,
                'currency' => $curr,
                'debit' => BigDecimal::zero(),
                'credit' => BigDecimal::of((string) $pay->amount),
                'created_at' => $pay->postingBatch?->posted_at ?? $pay->created_at,
                'id' => (int) $pay->id,
                'batch' => $pay->posting_batch_id,
                'invoice' => null,
            ];

            // If reversed, also record the reversal debit
            if ($pay->is_reversed && $pay->reversed_at !== null) {
                $rawRows[] = [
                    'date' => $pay->reversalPostingBatch->posting_date->toDateString(),
                    'due_date' => null,
                    'type' => 'payment_reversal',
                    'number' => "REV-{$pay->payment_number}",
                    'reference' => $pay->payment_number,
                    'description' => __('sales.customer_payment', [], $customer->preferred_locale ?: 'ar').' #'.$pay->payment_number,
                    'currency' => $curr,
                    'debit' => BigDecimal::of((string) $pay->amount),
                    'credit' => BigDecimal::zero(),
                    'created_at' => $pay->reversed_at,
                    'id' => (int) $pay->id,
                    'batch' => $pay->reversal_posting_batch_id,
                    'invoice' => null,
                ];
            }
        }

        foreach (app(CrossCurrencySettlementQuery::class)->legs((int) $companyId, [(int) $customer->id], 'customer') as $leg) {
            $currencies[$leg['currency']] = true;
            $effect = BigDecimal::of($leg['amount']);
            $rawRows[] = ['id' => $leg['id'], 'date' => $leg['date'], 'due_date' => null, 'type' => 'currency_allocation', 'number' => $leg['number'],
                'reference' => $leg['number'], 'description' => __('money.currency_allocation'), 'currency' => $leg['currency'],
                'debit' => $effect->isPositive() ? $effect : BigDecimal::zero(),
                'credit' => $effect->isNegative() ? $effect->abs() : BigDecimal::zero(),
                'created_at' => $leg['created_at'], 'batch' => $leg['batch'], 'position' => $leg['position'], 'invoice' => null];
        }

        // A batchless zero-value receipt precedes a tied return, without inventing a journal.
        usort($rawRows, StatementEntryOrder::compare(...));

        $precomputedAging = $this->precomputeDefaultAging(
            $customer,
            (int) $companyId,
            array_keys($currencies),
            $invoices,
            $openingItems,
            $toDate
        );

        $resultCurrencies = [];

        foreach (array_keys($currencies) as $curr) {
            $runningBalance = BigDecimal::zero();
            $openingBalance = BigDecimal::zero();
            $totalDebits = BigDecimal::zero();
            $totalCredits = BigDecimal::zero();

            $entries = [];

            $minorUnits = in_array($curr, ['JOD', 'KWD', 'BHD', 'OMR'], true) ? 3 : 2;

            foreach ($rawRows as $row) {
                if ($row['currency'] !== $curr) {
                    continue;
                }

                $date = $row['date'];
                $isBefore = $fromDate !== null && $date < $fromDate;
                $isAfter = $toDate !== null && $date > $toDate;

                if ($isBefore) {
                    $openingBalance = $openingBalance->plus($row['debit'])->minus($row['credit']);
                    $runningBalance = $runningBalance->plus($row['debit'])->minus($row['credit']);

                    continue;
                }

                if ($isAfter) {
                    continue;
                }

                $runningBalance = $runningBalance->plus($row['debit'])->minus($row['credit']);
                $totalDebits = $totalDebits->plus($row['debit']);
                $totalCredits = $totalCredits->plus($row['credit']);

                $entries[] = [
                    'date' => $date,
                    'type' => $row['type'],
                    'number' => $row['number'],
                    'reference' => $row['reference'],
                    'description' => $row['description'],
                    'debit' => (string) $row['debit']->toScale($minorUnits),
                    'credit' => (string) $row['credit']->toScale($minorUnits),
                    'balance' => (string) $runningBalance->toScale($minorUnits),
                ];
            }

            // Calculate aging for invoices in this currency
            $aging = $precomputedAging[$curr] ?? $this->calculateAging($customer, $curr, $toDate);

            $resultCurrencies[$curr] = [
                'currency' => $curr,
                'opening_balance' => (string) $openingBalance->toScale($minorUnits),
                'closing_balance' => (string) $runningBalance->toScale($minorUnits),
                'total_debits' => (string) $totalDebits->toScale($minorUnits),
                'total_credits' => (string) $totalCredits->toScale($minorUnits),
                'entries' => $entries,
                'aging' => $aging,
            ];
        }

        return [
            'customer' => $customer,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'currencies' => $resultCurrencies,
        ];
    }

    /**
     * Aging breakdown by due date: unspecified, current, 1-30, 31-60, 61-90, 90+
     *
     * @return array{
     *     unspecified: string,
     *     current: string,
     *     days_1_30: string,
     *     days_31_60: string,
     *     days_61_90: string,
     *     days_90_plus: string,
     *     total: string,
     * }
     */
    protected function calculateAging(Customer $customer, string $currency, ?string $asOfDate = null): array
    {
        $companyTz = $this->resolveCompanyTimezone($customer, (int) $customer->company_id);
        $today = $asOfDate === null ? Carbon::now($companyTz)->startOfDay() : Carbon::parse($asOfDate, $companyTz)->startOfDay();
        $todayDate = $today->toDateString();

        $invoices = $this->documentsAtCutoff(SalesInvoice::query()
            ->where('company_id', $customer->company_id)
            ->where('customer_id', $customer->id)
            ->where('currency_code', $currency)
            ->where('issue_date', '<=', $todayDate), $asOfDate);

        $invoicePositions = $this->batchInvoicePositions($invoices, $todayDate);

        $openingItems = OpeningTradeItem::query()
            ->where('company_id', $customer->company_id)
            ->where('customer_id', $customer->id)
            ->where('side', OpeningTradeItem::SIDE_CUSTOMER)
            ->whereNotNull('posting_batch_id')
            ->with(['postingBatch', 'reversalPostingBatch'])
            ->where('currency_code', $currency)
            ->where('opening_date', '<=', $todayDate)
            ->get();

        $openingItemPositions = $this->batchOpeningItemPositions($openingItems, $todayDate);

        return $this->computeCurrencyAging($currency, $today, $companyTz, $invoices, $openingItems, $invoicePositions, $openingItemPositions);
    }

    /**
     * Precompute per-currency aging in one batched pass when calculateAging() is not overridden.
     *
     * @param  list<string>  $currencies
     * @param  Collection<int|string, SalesInvoice>  $invoices
     * @param  Collection<int, OpeningTradeItem>  $openingItems
     * @return array<string, array{
     *     unspecified: string,
     *     current: string,
     *     days_1_30: string,
     *     days_31_60: string,
     *     days_61_90: string,
     *     days_90_plus: string,
     *     total: string,
     * }>
     */
    private function precomputeDefaultAging(
        Customer $customer,
        int $companyId,
        array $currencies,
        Collection $invoices,
        Collection $openingItems,
        ?string $toDate,
    ): array {
        if ($currencies === [] || (new ReflectionMethod($this, 'calculateAging'))->getDeclaringClass()->getName() !== self::class) {
            return [];
        }

        $companyTz = $this->resolveCompanyTimezone($customer, $companyId);
        $today = $toDate === null ? Carbon::now($companyTz)->startOfDay() : Carbon::parse($toDate, $companyTz)->startOfDay();
        $todayDate = $today->toDateString();

        $agingInvoices = $invoices->filter(
            static fn (SalesInvoice $inv): bool => $inv->issue_date->format('Y-m-d') <= $todayDate
        );
        $invoicePositions = $this->batchInvoicePositions($agingInvoices, $todayDate);

        $agingOpeningItems = $openingItems->filter(
            static fn (OpeningTradeItem $item): bool => $item->opening_date->toDateString() <= $todayDate
        );
        $openingItemPositions = $this->batchOpeningItemPositions($agingOpeningItems, $todayDate);

        $agingByCurrency = [];
        foreach ($currencies as $currency) {
            $agingByCurrency[$currency] = $this->computeCurrencyAging(
                $currency,
                $today,
                $companyTz,
                $agingInvoices->where('currency_code', $currency),
                $agingOpeningItems->where('currency_code', $currency),
                $invoicePositions,
                $openingItemPositions
            );
        }

        return $agingByCurrency;
    }

    private function resolveCompanyTimezone(Customer $customer, int $companyId): string
    {
        $timezone = $customer->relationLoaded('company')
            ? $customer->company?->timezone
            : Company::query()->whereKey($companyId)->value('timezone');

        return $timezone ?: config('app.timezone', 'UTC');
    }

    /**
     * @param  Collection<int|string, SalesInvoice>  $invoices
     * @return array<int, BigDecimal>
     */
    private function batchInvoicePositions(Collection $invoices, string $asOfDate): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $companyId = (int) $invoices->first()->company_id;
        foreach ($invoices as $invoice) {
            if ((int) $invoice->company_id !== $companyId) {
                throw new InvalidArgumentException('Historical receivable batch must belong to one company.');
            }
        }

        $positions = [];
        $receivablePosition = app(ReceivablePositionAsOf::class);
        foreach ($invoices->chunk(500) as $chunk) {
            $positions += $receivablePosition->forInvoices($chunk, $asOfDate);
        }

        return $positions;
    }

    /**
     * @param  Collection<int, OpeningTradeItem>  $openingItems
     * @return array<int, BigDecimal>
     */
    private function batchOpeningItemPositions(Collection $openingItems, string $asOfDate): array
    {
        if ($openingItems->isEmpty()) {
            return [];
        }

        $companyId = (int) $openingItems->first()->company_id;
        foreach ($openingItems as $item) {
            if ((int) $item->company_id !== $companyId) {
                throw new InvalidArgumentException('Opening trade batch must belong to one company.');
            }
            if ($item->side !== OpeningTradeItem::SIDE_CUSTOMER) {
                throw new InvalidArgumentException('Customer statement opening trade batch must belong to customer side.');
            }
        }

        return OpeningTradeItem::calculateOutstandingBatch($openingItems, $asOfDate);
    }

    /**
     * @param  Collection<int|string, SalesInvoice>  $invoices
     * @param  Collection<int, OpeningTradeItem>  $openingItems
     * @param  array<int, BigDecimal>  $invoicePositions
     * @param  array<int, BigDecimal>|null  $openingItemPositions
     * @return array{
     *     unspecified: string,
     *     current: string,
     *     days_1_30: string,
     *     days_31_60: string,
     *     days_61_90: string,
     *     days_90_plus: string,
     *     total: string,
     * }
     */
    private function computeCurrencyAging(
        string $currency,
        Carbon $today,
        string $companyTz,
        Collection $invoices,
        Collection $openingItems,
        array $invoicePositions,
        ?array $openingItemPositions = null,
    ): array {
        $todayDate = $today->toDateString();
        $minorUnits = in_array($currency, ['JOD', 'KWD', 'BHD', 'OMR'], true) ? 3 : 2;
        $buckets = [
            'unspecified' => BigDecimal::zero(),
            'current' => BigDecimal::zero(),
            'days_1_30' => BigDecimal::zero(),
            'days_31_60' => BigDecimal::zero(),
            'days_61_90' => BigDecimal::zero(),
            'days_90_plus' => BigDecimal::zero(),
        ];

        foreach ($invoices as $inv) {
            $invoiceId = (int) $inv->id;
            if (! array_key_exists($invoiceId, $invoicePositions)) {
                throw new InvalidArgumentException("Missing receivable position for invoice [{$invoiceId}].");
            }
            $outstanding = $invoicePositions[$invoiceId];
            if ($outstanding->isLessThanOrEqualTo(0)) {
                continue;
            }
            $this->accumulateAgingBucket($buckets, $outstanding, $inv->due_date, $today, $companyTz);
        }

        foreach ($openingItems as $item) {
            if ($openingItemPositions !== null) {
                $openingItemId = (int) $item->id;
                if (! array_key_exists($openingItemId, $openingItemPositions)) {
                    throw new InvalidArgumentException("Missing opening trade position for item [{$openingItemId}].");
                }
                $outstanding = $openingItemPositions[$openingItemId];
            } else {
                $outstanding = $item->calculateOutstanding($todayDate);
            }
            if ($outstanding->isLessThanOrEqualTo(0)) {
                continue;
            }
            $this->accumulateAgingBucket($buckets, $outstanding, $item->due_date, $today, $companyTz);
        }

        $total = $buckets['unspecified']
            ->plus($buckets['current'])
            ->plus($buckets['days_1_30'])
            ->plus($buckets['days_31_60'])
            ->plus($buckets['days_61_90'])
            ->plus($buckets['days_90_plus']);

        return [
            'unspecified' => (string) $buckets['unspecified']->toScale($minorUnits),
            'current' => (string) $buckets['current']->toScale($minorUnits),
            'days_1_30' => (string) $buckets['days_1_30']->toScale($minorUnits),
            'days_31_60' => (string) $buckets['days_31_60']->toScale($minorUnits),
            'days_61_90' => (string) $buckets['days_61_90']->toScale($minorUnits),
            'days_90_plus' => (string) $buckets['days_90_plus']->toScale($minorUnits),
            'total' => (string) $total->toScale($minorUnits),
        ];
    }

    /**
     * @param  array{
     *     unspecified: BigDecimal,
     *     current: BigDecimal,
     *     days_1_30: BigDecimal,
     *     days_31_60: BigDecimal,
     *     days_61_90: BigDecimal,
     *     days_90_plus: BigDecimal,
     * }  $buckets
     */
    private function accumulateAgingBucket(array &$buckets, BigDecimal $outstanding, mixed $dueDateValue, Carbon $today, string $companyTz): void
    {
        if ($dueDateValue === null) {
            $buckets['unspecified'] = $buckets['unspecified']->plus($outstanding);

            return;
        }

        $dueDate = Carbon::parse($dueDateValue, $companyTz)->startOfDay();
        $diffDays = $dueDate->diffInDays($today, false); // positive if overdue

        $bucket = match (true) {
            $diffDays <= 0 => 'current',
            $diffDays <= 30 => 'days_1_30',
            $diffDays <= 60 => 'days_31_60',
            $diffDays <= 90 => 'days_61_90',
            default => 'days_90_plus',
        };

        $buckets[$bucket] = $buckets[$bucket]->plus($outstanding);
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Collection<int|string, T>
     */
    private function documentsAtCutoff(Builder $query, ?string $date): Collection
    {
        if ($date === null) {
            return $query->where('status', 'posted')->get();
        }

        $documents = $query->whereIn('status', ['posted', 'void'])->where('issue_date', '<=', $date)
            ->with(['postingBatch', 'voidPostingBatch'])->get();
        foreach ($documents as $key => $document) {
            if (! $document instanceof SalesInvoice && ! $document instanceof SalesReturn) {
                throw new InvalidArgumentException('Statement lifecycle selection requires a Sales document.');
            }
            if (! $document->isVoid()) {
                continue;
            }

            $original = $document->postingBatch;
            $inverse = $document->voidPostingBatch;
            $sourceType = $document instanceof SalesInvoice ? 'sales_invoice' : 'sales_return';
            if ($original === null || $inverse === null
                || (int) $original->company_id !== (int) $document->company_id
                || (int) $inverse->company_id !== (int) $document->company_id
                || $original->source_type !== $sourceType || (int) $original->source_id !== (int) $document->id
                || $original->status !== PostingBatch::STATUS_REVERSED
                || (int) $original->reversed_by_batch_id !== (int) $inverse->id
                || $inverse->source_type !== 'reversal' || $inverse->status !== PostingBatch::STATUS_POSTED
                || (int) $inverse->source_id !== (int) $original->id
                || (int) $inverse->reversal_of_id !== (int) $original->id
                || $inverse->getRawOriginal('posting_date') === null || $original->getRawOriginal('posting_date') === null
                || $inverse->posting_date->lt($original->posting_date)) {
                throw new InvalidArgumentException('Historical statement requires coherent canonical void provenance.');
            }

            if ($inverse->posting_date->toDateString() <= $date) {
                $documents->forget($key);
            }
        }

        return $documents;
    }
}
