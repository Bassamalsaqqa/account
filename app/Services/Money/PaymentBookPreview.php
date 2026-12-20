<?php

declare(strict_types=1);

namespace App\Services\Money;

use App\Models\CustomerPaymentAllocation;
use App\Models\OpeningTradeItem;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\VendorPaymentAllocation;
use App\Services\Purchasing\PurchasePayablePosition;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Request-local carrying values for Auto allocate. Never part of the Livewire snapshot. */
final class PaymentBookPreview
{
    /** @var array<int, string> */
    private array $documentBases = [];

    /** @var array<int, string> */
    private array $openingBases = [];

    /** @var array<int, BigDecimal> */
    private array $applied = [];

    public function __construct(
        private readonly int $companyId,
        private readonly PaymentAllocationPreview $side,
    ) {}

    public function purchase(PurchasePayablePosition $position): void
    {
        $id = (int) $position->purchase->id;
        $base = (string) $position->purchase->grand_total_base;
        $this->documentBases[$id] = $base;
        $this->applied[$id] = BigDecimal::of($base)->minus($position->basePosition);
    }

    public function invoice(SalesInvoice $invoice): void
    {
        $this->documentBases[(int) $invoice->id] = (string) $invoice->grand_total_base;
    }

    public function opening(OpeningTradeItem $item): void
    {
        $this->openingBases[(int) $item->id] = (string) $item->carrying_value_base;
    }

    /**
     * A positive cash segment can still leave no historical AR/AP value to relieve.
     * Use actual active relief for earlier payments and returns, then the stored
     * carrying value for the final residual, just as the posting services do.
     *
     * @param  array<int, array<string, mixed>>  $rows  Fresh authorized rows with proposed amounts.
     */
    public function canApply(array $rows): bool
    {
        $supplier = $this->side === PaymentAllocationPreview::VendorPayment;
        $document = $supplier ? 'purchase_id' : 'sales_invoice_id';
        $invoices = $openings = $parts = [];
        foreach ($rows as $row) {
            $raw = trim((string) ($row['allocated_amount'] ?? ''));
            $amount = BigDecimal::of($raw === '' ? '0' : $raw);
            if (! $amount->isPositive()) {
                continue;
            }
            $opening = ! empty($row['is_opening']);
            $id = (int) $row[$opening ? 'opening_trade_item_id' : $document];
            $base = $opening ? $this->openingBases[$id] : $this->documentBases[$id];
            $prior = BigDecimal::of($row['grand_total'])->minus($row['outstanding']);
            $rate = BigDecimal::of($row[$this->side->value]);
            if ($supplier && $amount->multipliedBy($rate)->toScale(6, RoundingMode::HALF_UP)->isZero()) {
                return false;
            }
            $target = $amount->isEqualTo($row['outstanding'])
                ? BigDecimal::of($base)
                : $prior->plus($amount)->multipliedBy($rate)->toScale(6, RoundingMode::HALF_UP);
            if ($prior->isPositive()) {
                if ($opening) {
                    $openings[] = $id;
                } elseif (! $supplier) {
                    $invoices[] = $id;
                }
            }
            $parts[] = [$id, $opening, $target];
        }

        $openingApplied = $openings === [] ? [] : $this->allocated($openings, 'opening_trade_item_id');
        $applied = $this->applied;
        if ($invoices !== []) {
            $applied = $this->allocated($invoices, 'sales_invoice_id');
            $returned = SalesReturn::where('company_id', $this->companyId)
                ->whereIn('sales_invoice_id', $invoices)->where('status', SalesReturn::STATUS_POSTED)
                ->selectRaw('sales_invoice_id, SUM(grand_total_base) as total')->groupBy('sales_invoice_id')
                ->pluck('total', 'sales_invoice_id');
            foreach ($returned as $id => $total) {
                $applied[$id] = ($applied[$id] ?? BigDecimal::zero())->plus((string) $total);
            }
        }
        foreach ($parts as [$id, $opening, $target]) {
            $used = ($opening ? $openingApplied : $applied)[$id] ?? BigDecimal::zero();
            if (! $target->isGreaterThan($used)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, BigDecimal>
     */
    private function allocated(array $ids, string $key): array
    {
        $supplier = $this->side === PaymentAllocationPreview::VendorPayment;
        $rows = $supplier ? VendorPaymentAllocation::query() : CustomerPaymentAllocation::query();
        $column = $supplier ? 'base_amount_applied_to_payable' : 'base_amount_applied_to_receivable';

        return $rows->where('company_id', $this->companyId)->whereIn($key, $ids)->active()
            ->selectRaw("$key, SUM($column) as total")->groupBy($key)->pluck('total', $key)
            ->map(static fn ($value) => BigDecimal::of((string) $value))->all();
    }
}
