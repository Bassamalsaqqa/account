<?php

declare(strict_types=1);

namespace App\Application\Reporting\Support;

use App\Application\Reporting\DTO\ReportFilters;
use App\Application\Reporting\DTO\ReportResult;
use App\Application\Reporting\Exceptions\ReportingException;
use App\Models\Company;
use App\Models\InventoryLot;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Services\Purchasing\PurchaseStockProvenance;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PostedPurchaseLines
{
    /** @var array<string, mixed>|null */
    private ?array $validated = null;

    private function __construct(private ?\PDO $pdo) {}

    private function __clone() {}

    public static function beginCsvSnapshot(): self
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('CSV requires its own transaction.');
        }

        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $snapshot = new self(DB::connection()->getPdo());
        DB::beginTransaction();
        try {
            // A later transaction can reuse the same PDO and transaction depth.
            $expire = static function () use ($snapshot): void {
                $snapshot->pdo = null;
                $snapshot->validated = null;
            };
            DB::afterCommit($expire);
            DB::afterRollBack($expire);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $snapshot;
    }

    /** @param callable(Builder): ReportResult $report */
    public static function read(Company $company, ReportFilters $f, callable $report, ?self $snapshot = null): ReportResult
    {
        // Keep validation, totals and pages on one snapshot. CSV already owns one.
        if (DB::transactionLevel() > 0) {
            return $report(self::query($company, $f, $snapshot));
        }

        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return DB::transaction(fn () => $report(self::query($company, $f)));
    }

    private static function query(Company $company, ReportFilters $f, ?self $snapshot = null): Builder
    {
        $q = DB::table('purchase_lines as pl')->join('purchases as p', 'p.id', '=', 'pl.purchase_id')
            ->leftJoin('products as product', 'product.id', '=', 'pl.product_id')
            ->leftJoin('vendors as v', 'v.id', '=', 'p.vendor_id')
            ->leftJoin('posting_batches as b', function (JoinClause $join) use ($company): void {
                $join->on('b.id', '=', 'p.posting_batch_id')->where('b.company_id', $company->id)
                    ->where('b.source_type', 'purchase')->on('b.source_id', '=', 'p.id')
                    ->whereIn('b.status', ['posted', 'reversed'])->whereNull('b.reversal_of_id')->whereNotNull('b.posting_date');
            })
            ->where('p.company_id', $company->id)->where('p.status', 'posted')
            ->whereBetween('p.purchase_date', [$f->period->startDate, $f->period->endDate]);
        foreach (['p.vendor_id' => $f->vendorId, 'pl.product_id' => $f->productId, 'product.category_id' => $f->categoryId,
            'p.warehouse_id' => $f->warehouseId, 'p.currency_code' => $f->currencyCode] as $key => $value) {
            if ($value !== null) {
                $q->where($key, $value);
            }
        }

        // Use the same qualification for the integrity check and every aggregate/page.
        $valid = static function (Builder $rows) use ($company): void {
            $rows->where('pl.company_id', $company->id)
                ->whereNotNull('product.id')->where('product.company_id', $company->id)
                ->whereNotNull('v.id')->where('v.company_id', $company->id)
                ->whereNotNull('p.purchase_number')->where('p.purchase_number', '!=', '')
                ->whereNotNull('p.posted_at')->whereNotNull('p.posted_by')
                ->where(fn (Builder $batch) => $batch->whereNotNull('b.id')->orWhereNull('p.posting_batch_id'));
        };
        $scope = $f->toArray();
        unset($scope['page']);
        $scope['company_id'] = $company->id;
        if ($snapshot !== null && ($snapshot->pdo !== DB::connection()->getPdo() || DB::transactionLevel() !== 1)) {
            throw new ReportingException('CSV snapshot changed.');
        }
        if ($snapshot?->validated !== $scope) {
            self::validateHistory($q, $valid, $company);
            if ($snapshot !== null) {
                $snapshot->validated = $scope;
            }
        }

        return $q->where($valid);
    }

    private static function validateHistory(Builder $q, \Closure $valid, Company $company): void
    {
        if ((clone $q)->whereNot($valid)->exists()) {
            throw new ReportingException('Incoherent canonical purchase history.');
        }

        // Only matching batchless documents need full ADR 0013 validation, including
        // sibling lines outside the product filter. Never admit an unchecked null batch.
        (clone $q)->whereNull('p.posting_batch_id')->select('p.id')->distinct()
            ->chunkById(100, static function ($rows) use ($company): void {
                try {
                    self::validateBatch((int) $company->id, $rows->pluck('id')->all());
                } catch (InvalidArgumentException|MathException $e) {
                    throw new ReportingException('Incoherent canonical purchase history.', previous: $e);
                }
            }, 'p.id', 'id');
    }

    /** @param list<int> $ids */
    private static function validateBatch(int $companyId, array $ids): void
    {
        // A batchless receipt has no commercial, tax or landed leg. Active
        // allocations require expense provenance and cannot fund a free receipt.
        $receipts = Purchase::query()->where('company_id', $companyId)->whereKey($ids)
            ->where('status', Purchase::STATUS_POSTED)->whereNull('posting_batch_id')
            ->where('tax_total_currency', '0')->where('tax_total_base', '0')
            ->where('grand_total_currency', '0')->where('grand_total_base', '0')
            ->whereHas('poster')
            ->whereNotExists(fn (Builder $b) => $b->selectRaw('1')->from('posting_batches')
                ->where('company_id', $companyId)->where('source_type', 'purchase')->whereColumn('source_id', 'purchases.id'))
            ->whereDoesntHave('landedCostAllocations', fn ($a) => $a->withoutGlobalScopes()->whereIn('status', ['draft', 'locked']))
            ->with([
                'lines' => fn ($lines) => $lines->withoutGlobalScopes(),
                'lines.product',
                'lines.productUnit',
                'lines.lots' => fn ($lots) => $lots->withoutGlobalScopes(),
            ])->get();
        self::check($receipts->count() === count($ids));

        $movements = StockMovement::withoutGlobalScopes()->where('company_id', $companyId)
            ->where('source_type', 'purchase')->whereIn('source_id', $ids)->orderBy('id')->get();
        $lotIds = $movements->pluck('lot_id')->filter()->unique()->all();
        $lots = $lotIds === [] ? [] : InventoryLot::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereKey($lotIds)->get()->keyBy('id')->all();
        $taxIds = $receipts->flatMap->lines->pluck('purchase_tax_account_id')->filter()->unique()->values()->all();
        $provenance = PurchaseStockProvenance::forReadBatch($companyId, $taxIds);
        $byLine = $movements->groupBy('source_line_id');
        $matched = 0;
        foreach ($receipts as $receipt) {
            self::check((bool) $receipt->purchase_number && $receipt->lines->isNotEmpty());
            foreach ($receipt->lines as $line) {
                $unit = $line->productUnit;
                self::check((int) $line->company_id === $companyId && $line->product !== null
                    && (int) $line->product->company_id === $companyId && $unit !== null
                    && (int) $unit->company_id === $companyId && (int) $unit->product_id === (int) $line->product_id
                    && BigDecimal::of($line->quantity)->isPositive() && BigDecimal::of($line->quantity_base)->isPositive());
                foreach ([$line->line_tax, $line->line_tax_base, $line->line_total, $line->line_total_base,
                    $line->landed_cost_allocated_base ?? '0', $line->inventory_unit_cost_base] as $amount) {
                    self::check($amount !== null && BigDecimal::of($amount)->isZero());
                }
                $legs = $byLine->get($line->id);
                self::check($legs !== null && $legs->count() === max(1, $line->lots->count())
                    && (int) $legs->first()->id === (int) $line->stock_movement_id);
                foreach ($legs as $movement) {
                    self::check((int) $movement->source_id === (int) $receipt->id);
                    self::check($provenance->value($movement, true, $receipt, $line, $lots, (int) $unit->unit_id)->isZero());
                    $matched++;
                }
            }
        }
        self::check($matched === $movements->count());
    }

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw new ReportingException('Incoherent canonical purchase history.');
        }
    }
}
