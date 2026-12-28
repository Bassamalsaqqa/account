<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Application\Commands\SalesInvoiceCommands;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Services\Purchasing\PurchaseDraftBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

trait ReviewsTradeDrafts
{
    /** @var array<string, string> */
    #[Locked]
    public array $reviewedDrafts = [];

    /**
     * Load line data only for drafts the operator can confirm on this page.
     * The rendered rows and their revisions must come from the same read snapshot.
     *
     * @template T of Purchase|SalesInvoice
     *
     * @param  Builder<T>  $query
     * @return array{LengthAwarePaginator<int, T>, int}
     */
    private function reviewedTradeRegister(Builder $query, bool $canPost): array
    {
        $this->reviewedDrafts = [];

        return DB::transaction(function () use ($query, $canPost): array {
            [$page, $requested] = $this->paginateTradeRegister($query);
            $rows = $page->getCollection()->where('status', 'draft')->keyBy('id');
            if ($canPost && $rows->isNotEmpty()) {
                $drafts = $query->getModel()->newQuery()
                    ->where('company_id', $rows->first()->company_id)
                    ->whereIn('id', $rows->keys())->where('status', 'draft')
                    ->with($query->getModel() instanceof Purchase ? ['lines.lots', 'landedCostAllocations'] : ['lines'])
                    ->get();
                $revision = $this->revisionReader($query->getModel());
                foreach ($drafts as $draft) {
                    // Even at READ COMMITTED, never attach a newer revision to an older displayed row.
                    if (array_diff_assoc($rows[$draft->id]->getAttributes(), $draft->getAttributes()) !== []) {
                        continue;
                    }
                    $this->reviewedDrafts[$draft->public_id] = $revision($draft);
                }
            }

            return [$page, $requested];
        });
    }

    private function revisionReader(Purchase|SalesInvoice $model): \Closure
    {
        return $model instanceof Purchase
            ? app(PurchaseDraftBuilder::class)->postingRevision(...)
            : app(SalesInvoiceCommands::class)->draftRevision(...);
    }

    private function reviewedDraftMatches(string $publicId, ?string $revision): bool
    {
        return $revision !== null && ($this->reviewedDrafts[$publicId] ?? null) === $revision;
    }
}
