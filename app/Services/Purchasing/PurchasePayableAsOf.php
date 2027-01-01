<?php

declare(strict_types=1);

namespace App\Services\Purchasing;

use App\Domain\Purchasing\DocumentDiscountAllocator;
use App\Domain\Purchasing\DocumentDiscountIntent;
use App\Domain\Purchasing\DocumentDiscountLineCandidate;
use App\Domain\Purchasing\PurchaseCalculator;
use App\Domain\Sales\Calculators\SalesDocumentTotalsCalculator;
use App\Models\Company;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Models\VendorPaymentAllocation;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Read-only business-date positions. This does not authorize new allocations. */
final class PurchasePayableAsOf
{
    /**
     * @param  iterable<Purchase>  $purchases
     * @return array<int, BigDecimal> Positive outstanding at company-local end of day.
     */
    public function forPurchases(iterable $purchases, Carbon $asOf): array
    {
        return array_map(fn (array $row): BigDecimal => $row['outstanding'], $this->components($purchases, $asOf, true));
    }

    /**
     * Bounded interactive read using canonical source/batch metadata. Deep
     * economic replay remains authoritative in forPurchases(), reconciliation
     * and posting retries; it is not repeated for every reporting row.
     *
     * @param  iterable<Purchase>  $purchases
     * @return array<int, BigDecimal>
     */
    public function forHistory(iterable $purchases, Carbon $asOf): array
    {
        return array_map(fn (array $row): BigDecimal => $row['outstanding'], $this->components($purchases, $asOf));
    }

    /** @param iterable<Purchase> $purchases
     * @return array<int, array{paid: BigDecimal, returned: BigDecimal, outstanding: BigDecimal}> */
    public function components(iterable $purchases, Carbon $asOf, bool $deep = false): array
    {
        $purchases = collect($purchases);
        if ($purchases->isEmpty()) {
            return [];
        }

        if (! $deep && $purchases->count() > 500) {
            throw new InvalidArgumentException('Historical payables must be read in batches of at most 500 purchases.');
        }
        $companyId = (int) $purchases->first()->company_id;
        $context = app(CompanyContext::class);
        if (! $context->hasCompany() || (int) $context->companyId() !== $companyId) {
            throw new InvalidArgumentException('Historical payable positions require matching company context.');
        }
        $date = $asOf->toDateString();
        // Reversal batches persist the Company-local business date at execution.
        // Do not reinterpret historical reversal instants in today's timezone.
        $result = [];
        $paidAmounts = [];
        $returnedAmounts = [];
        foreach ($purchases as $purchase) {
            $isVoidAfterCutoff = $purchase->isVoid()
                && $purchase->void_business_date !== null
                && $purchase->void_business_date->format('Y-m-d') > $date;

            if ((int) $purchase->company_id !== $companyId || (! $purchase->isPosted() && ! $isVoidAfterCutoff)
                || $purchase->purchase_date->format('Y-m-d') > $date) {
                throw new InvalidArgumentException('Purchase is outside the historical company/date boundary.');
            }
            $result[(int) $purchase->id] = BigDecimal::of($purchase->grand_total_currency);
        }
        $ids = array_keys($result);
        if ($deep) {
            // Batch only validation inputs. Keep a single cutoff read for all allocations.
            foreach ($purchases->chunk(20) as $chunk) {
                $this->validatePostedPurchases($chunk->all());
            }
        } else {
            $this->assertReadProvenance($companyId, $ids, $date);
        }
        if ($deep) {
            $returns = PurchaseReturn::where('company_id', $companyId)->whereIn('purchase_id', $ids)
                ->where(fn ($q) => $q->where('status', PurchaseReturn::STATUS_POSTED)->orWhere(fn ($q) => $q->where('status', PurchaseReturn::STATUS_VOID)->where('void_business_date', '>', $date)))
                ->where('return_date', '<=', $date)->get();
            foreach ($returns as $return) {
                app(PurchaseReturnPostingCommandBuilder::class)->validatePosted($return);
                $id = (int) $return->purchase_id;
                $result[$id] = $result[$id]->minus($return->grand_total_currency);
                $returnedAmounts[$id] = ($returnedAmounts[$id] ?? BigDecimal::zero())->plus($return->grand_total_currency);
            }
        } else {
            $returns = DB::table('purchase_returns as r')
                ->leftJoin('posting_batches as vb', 'vb.id', '=', 'r.void_posting_batch_id')
                ->where('r.company_id', $companyId)->whereIn('r.purchase_id', $ids)
                ->where(fn ($q) => $q->where('r.status', PurchaseReturn::STATUS_POSTED)->orWhere(fn ($q) => $q->where('r.status', PurchaseReturn::STATUS_VOID)->where('r.void_business_date', '>', $date)))
                ->where('r.return_date', '<=', $date)
                ->selectRaw('r.purchase_id, SUM(r.grand_total_currency) AS relief')->groupBy('r.purchase_id')->get();
            foreach ($returns as $return) {
                $id = (int) $return->purchase_id;
                $result[$id] = $result[$id]->minus((string) $return->relief);
                $returnedAmounts[$id] = BigDecimal::of((string) $return->relief);
            }
        }
        $allocations = VendorPaymentAllocation::query()
            ->join('vendor_payments as payment', 'payment.id', '=', 'vendor_payment_allocations.vendor_payment_id')
            ->leftJoin('posting_batches as payment_reversal', function ($join) use ($companyId): void {
                $join->on('payment_reversal.id', '=', 'payment.reversal_posting_batch_id')->where('payment_reversal.company_id', $companyId);
            })
            ->leftJoin('vendor_payment_application_events as event', 'event.id', '=', 'vendor_payment_allocations.application_event_id')
            ->where('vendor_payment_allocations.company_id', $companyId)
            ->where('payment.company_id', $companyId)
            ->whereIn('vendor_payment_allocations.purchase_id', $ids)
            ->whereNotNull('payment.posted_at')->whereNotNull('payment.posting_batch_id')
            ->where('payment.payment_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('payment.reversed_at')->orWhere('payment_reversal.posting_date', '>', $date))
            ->where(function ($q) use ($companyId, $date): void {
                $q->whereNull('vendor_payment_allocations.application_event_id')
                    ->orWhere(function ($event) use ($companyId, $date): void {
                        $event->where('event.company_id', $companyId)
                            ->whereColumn('event.vendor_payment_id', 'payment.id')
                            ->whereNotNull('event.applied_at')->where('event.application_date', '<=', $date)
                            ->where(fn ($rev) => $rev->whereNull('event.reversed_at')->orWhere('payment_reversal.posting_date', '>', $date));
                    });
            })
            ->selectRaw('vendor_payment_allocations.purchase_id, SUM(vendor_payment_allocations.allocated_amount) as relief')
            ->groupBy('vendor_payment_allocations.purchase_id')->get();
        foreach ($allocations as $row) {
            $id = (int) $row->purchase_id;
            $result[$id] = $result[$id]->minus((string) $row->getAttribute('relief'));
            $paidAmounts[$id] = BigDecimal::of((string) $row->getAttribute('relief'));
        }
        $components = [];
        foreach ($result as $id => $position) {
            $components[$id] = ['outstanding' => ($position->isPositive() ? $position : BigDecimal::zero())->toScale(6), 'paid' => $paidAmounts[$id] ?? BigDecimal::zero(), 'returned' => $returnedAmounts[$id] ?? BigDecimal::zero()];
        }

        return $components;
    }

    /** @param array<array-key, Purchase> $purchases */
    private function validatePostedPurchases(array $purchases): void
    {
        // Keep the caller's relations untouched. The validator must see foreign children to reject them.
        $batch = new ModelCollection(array_map(fn (Purchase $purchase) => $purchase->withoutRelations(), $purchases));
        $batch->load([
            'lines' => fn ($lines) => $lines->withoutGlobalScopes()->with([
                'product',
                'lots' => fn ($lots) => $lots->withoutGlobalScopes(),
            ]),
            'postingBatch',
        ]);
        foreach ($batch as $purchase) {
            app(PurchasePostingCommandBuilder::class)->validatePosted($purchase);
        }
    }

    /** @param list<int> $ids */
    private function assertReadProvenance(int $companyId, array $ids, string $date): void
    {
        $zeroCostPurchases = Purchase::with(['lines.product', 'lines.lots', 'poster'])
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->whereNull('posting_batch_id')
            ->get();

        if ($zeroCostPurchases->isNotEmpty()) {
            $company = Company::findOrFail($companyId);
            $builder = app(PurchasePostingCommandBuilder::class);
            foreach ($zeroCostPurchases as $zPurchase) {
                if (! in_array($zPurchase->status, ['posted', 'void'], true)) {
                    throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                }
                if ($zPurchase->status === 'void' && $zPurchase->void_business_date <= $date) {
                    throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                }
                if (empty($zPurchase->purchase_number) || $zPurchase->posted_at === null || $zPurchase->posted_by === null) {
                    throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                }
                $grandBase = BigDecimal::of((string) $zPurchase->grand_total_base);
                $grandCurr = BigDecimal::of((string) $zPurchase->grand_total_currency);
                $taxBase = BigDecimal::of((string) $zPurchase->tax_total_base);
                if (! $grandBase->isZero() || ! $grandCurr->isZero() || ! $taxBase->isZero()) {
                    throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                }

                // Canonical line and header arithmetic integrity check beyond stored totals/provenance
                $minorUnits = $zPurchase->resolvedCurrencyMinorUnits();
                $isDocScope = ($zPurchase->discount_scope ?? 'document') === 'document';
                $allocationResult = null;
                if ($isDocScope) {
                    $candidates = [];
                    foreach ($zPurchase->lines as $line) {
                        $candidates[] = new DocumentDiscountLineCandidate(
                            lineNumber: (int) $line->line_number,
                            unitCost: BigDecimal::of((string) $line->unit_cost),
                            quantity: BigDecimal::of((string) $line->quantity),
                            subtotal: BigDecimal::of((string) $line->line_subtotal),
                            taxInclusive: (bool) $line->tax_inclusive,
                            taxRate: $line->tax_rate_snapshot !== null ? BigDecimal::of((string) $line->tax_rate_snapshot) : null,
                        );
                    }
                    try {
                        $intent = new DocumentDiscountIntent(
                            discountType: in_array($zPurchase->discount_type, [null, '', 'none'], true)
                                ? DocumentDiscountIntent::TYPE_NONE
                                : (string) $zPurchase->discount_type,
                            discountValue: (string) ($zPurchase->discount_value ?? '0'),
                            discountScope: 'document',
                            discountBasis: (string) ($zPurchase->discount_basis ?? 'subtotal'),
                            version: (int) ($zPurchase->discount_calculation_version ?? DocumentDiscountIntent::VERSION_CANONICAL),
                        );
                        $allocationResult = app(DocumentDiscountAllocator::class)->allocate($intent, $candidates, $zPurchase->currency_code, $minorUnits);
                    } catch (\Throwable) {
                        throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                    }
                } else {
                    if ($zPurchase->discount_type !== null && $zPurchase->discount_type !== 'none' && $zPurchase->discount_type !== '') {
                        throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                    }
                    if (! BigDecimal::of((string) ($zPurchase->discount_value ?? '0'))->isZero()) {
                        throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                    }
                }

                $calcResults = [];
                foreach ($zPurchase->lines as $line) {
                    if ($isDocScope) {
                        $expectedDiscount = $allocationResult->forLine((int) $line->line_number);
                        if (! BigDecimal::of((string) ($line->allocated_document_discount ?? '0'))->isEqualTo($expectedDiscount)
                            || ! BigDecimal::of((string) ($line->manual_discount_amount ?? '0'))->isZero()
                            || ($line->discount_type !== null && $line->discount_type !== 'none' && $line->discount_type !== '')
                            || ! BigDecimal::of((string) ($line->discount_value ?? '0'))->isZero()
                            || ! BigDecimal::of((string) $line->line_discount)->isEqualTo($expectedDiscount)) {
                            throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                        }
                        $calcType = 'fixed';
                        $calcValue = (string) $expectedDiscount;
                    } else {
                        if (! BigDecimal::of((string) ($line->allocated_document_discount ?? '0'))->isZero()) {
                            throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                        }
                        $calcType = $line->discount_type;
                        $calcValue = $line->discount_value;
                    }

                    $calcResult = app(PurchaseCalculator::class)->line(
                        $line->quantity,
                        $line->unit_cost,
                        $calcType,
                        $calcValue,
                        $line->tax_rate_snapshot,
                        (bool) $line->tax_inclusive,
                        $zPurchase->currency_code,
                        $zPurchase->exchange_rate,
                        $minorUnits
                    );
                    foreach (['subtotal', 'discount', 'tax', 'total'] as $field) {
                        foreach (['' => $field, '_base' => $field.'Base'] as $suffix => $property) {
                            if (! $calcResult->{$property}->isEqualTo($line->getAttribute('line_'.$field.$suffix))) {
                                throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                            }
                        }
                    }
                    $calcResults[] = $calcResult;
                }
                $totals = app(SalesDocumentTotalsCalculator::class)->calculate($calcResults);
                foreach ($totals->toArray() as $field => $expected) {
                    if (! BigDecimal::of((string) $expected)->isEqualTo($zPurchase->{$field})) {
                        throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                    }
                }

                app(LandedCostIntegrity::class)->validate($zPurchase, true);
                $actor = $zPurchase->poster ?? ($zPurchase->posted_by ? User::find($zPurchase->posted_by) : null) ?? new User(['id' => $zPurchase->posted_by]);
                $cmd = $builder->build($company, $zPurchase, (string) $zPurchase->purchase_number, $actor, requirePosted: true);
                if ($cmd !== null) {
                    throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
                }
            }
        }

        $zeroCostIds = $zeroCostPurchases->pluck('id')->all();
        $standardIds = array_values(array_diff($ids, $zeroCostIds));

        $standardCount = 0;
        if (! empty($standardIds)) {
            $standardCount = DB::table('purchases as p')
                ->join('posting_batches as b', 'b.id', '=', 'p.posting_batch_id')
                ->whereIn('p.id', $standardIds)->where('p.company_id', $companyId)
                ->where(fn ($q) => $q->where('p.status', 'posted')->orWhere(fn ($q) => $q->where('p.status', 'void')->where('p.void_business_date', '>', $date)))
                ->whereNotNull('p.purchase_number')->where('p.purchase_number', '!=', '')
                ->whereNotNull('p.posted_at')->whereNotNull('p.posted_by')
                ->where('b.company_id', $companyId)
                ->where('b.source_type', 'purchase')
                ->whereColumn('b.source_id', 'p.id')
                ->whereIn('b.status', ['posted', 'reversed'])
                ->whereNull('b.reversal_of_id')
                ->whereColumn('b.posting_date', 'p.purchase_date')
                ->count();
        }

        if (($standardCount + count($zeroCostIds)) !== count($ids)) {
            throw new InvalidArgumentException('Incoherent historical Purchase posting provenance.');
        }
        $invalidReturn = DB::table('purchase_returns as r')
            ->leftJoin('posting_batches as b', 'b.id', '=', 'r.posting_batch_id')
            ->leftJoin('posting_batches as vb', 'vb.id', '=', 'r.void_posting_batch_id')
            ->where('r.company_id', $companyId)->whereIn('r.purchase_id', $ids)
            ->where(fn ($q) => $q->where('r.status', PurchaseReturn::STATUS_POSTED)->orWhere(fn ($q) => $q->where('r.status', PurchaseReturn::STATUS_VOID)->where('r.void_business_date', '>', $date)))
            ->where('r.return_date', '<=', $date)
            ->where(function ($q) use ($companyId): void {
                $q->whereNull('r.return_number')->orWhere('r.return_number', '')->orWhereNull('r.posted_at')->orWhereNull('r.posted_by')
                    ->orWhere(function ($q) use ($companyId): void {
                        $q->whereNotNull('r.posting_batch_id')->where(function ($q) use ($companyId): void {
                            $q->whereNull('b.id')->orWhere('b.company_id', '!=', $companyId)
                                ->orWhere('b.source_type', '!=', 'purchase_return')->orWhereColumn('b.source_id', '!=', 'r.id')
                                ->orWhereNotIn('b.status', ['posted', 'reversed'])->orWhereNotNull('b.reversal_of_id')
                                ->orWhereColumn('b.posting_date', '!=', 'r.return_date');
                        });
                    })->orWhere(function ($q): void {
                        $q->whereNull('r.posting_batch_id')->where(function ($q): void {
                            $q->where('r.grand_total_base', '!=', '0')->orWhereExists(function ($q): void {
                                $q->selectRaw('1')->from('purchase_return_lines as line')->whereColumn('line.purchase_return_id', 'r.id')
                                    ->where('line.inventory_value_removed_base', '!=', '0');
                            });
                        });
                    });
            })->exists();
        if ($invalidReturn) {
            throw new InvalidArgumentException('Incoherent historical Purchase Return posting provenance.');
        }
    }
}
