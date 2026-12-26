<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Application\Platform\TenantWriteAccess;
use App\Models\CommandReceipt;
use App\Models\PurchaseReturn;
use App\Models\SalesReturn;
use App\Services\Sales\SalesActorGuard;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait SavesReturnOnce
{
    #[Locked]
    public string $returnRequestId = '';

    #[Locked]
    public int $returnActorId = 0;

    #[Locked]
    public ?string $returnDraftRevision = null;

    private function beginReturnRequest(SalesReturn|PurchaseReturn|null $draft = null): void
    {
        $this->returnRequestId = (string) Str::ulid();
        $this->returnActorId = (int) auth()->id();
        $this->returnDraftRevision = $draft === null ? null : $this->returnRevision($draft);
    }

    private function returnRevision(SalesReturn|PurchaseReturn $draft): string
    {
        // Both canonical draft editors replace lines, including within the same timestamp.
        return hash('sha256', json_encode([
            $draft->id, $draft->reason, $draft->notes,
            $draft instanceof SalesReturn ? $draft->issue_date->toDateString() : $draft->return_date->toDateString(),
            $draft->lines->modelKeys(),
            ...($draft instanceof PurchaseReturn && $draft->getAttribute('origin_goods_receipt_note_id') !== null
                ? [$draft->getAttribute('origin_goods_receipt_note_id'), $draft->getAttribute('origin_warehouse_id')] : []),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Sales restore the original sold lots at posting. Only purchase returns carry lot choices.
     *
     * @param  array{sales_invoice_line_id: int, return_quantity: string}|array{
     *     purchase_line_id: int, return_quantity: string, track_expiry: bool,
     *     allocations: list<array{
     *         original_stock_movement_id: int, purchase_line_lot_id: ?int, inventory_lot_id: ?int, quantity: string
     *     }>
     * }  $line
     * @return array{array<string, int|string|bool>, list<array<string, int|string|null>>}
     */
    private function returnLineIntent(array $line): array
    {
        return [
            Arr::only($line, ['sales_invoice_line_id', 'purchase_line_id', 'return_quantity', 'track_expiry']),
            array_map(fn (array $lot) => Arr::only($lot, [
                'original_stock_movement_id', 'purchase_line_lot_id', 'inventory_lot_id', 'quantity',
            ]), $line['allocations'] ?? []),
        ];
    }

    /**
     * @template T of SalesReturn|PurchaseReturn
     *
     * @param  class-string<T>  $model
     * @param  array<mixed>  $header
     * @param  Closure(): ?T  $save
     * @return T|null
     */
    private function saveReturnOnce(string $model, ?string $draftId, bool $confirm, array $header, Closure $save, bool $deferPosting = false): SalesReturn|PurchaseReturn|null
    {
        abort_unless(Str::isUlid($this->returnRequestId), 409);
        abort_unless($this->returnActorId === (int) auth()->id(), 403);

        // Include entered quantities and lot choices, never mutable caps or calculated totals.
        $lines = [];
        foreach ($this->lines as $line) {
            $lines[] = $this->returnLineIntent($line);
        }
        $intent = [$draftId, $confirm, $header, $lines];
        $sale = $model === SalesReturn::class;
        $key = [
            'company_id' => $this->pageCompanyId,
            'user_id' => $this->returnActorId,
            'action' => $sale ? 'sales.return.save' : 'purchase.return.save',
            'idempotency_key' => $this->returnRequestId,
        ];

        return app(TenantWriteAccess::class)->transaction($this->pageCompanyId, function () use ($sale, $key, $model, $draftId, $confirm, $intent, $save, $deferPosting) {
            // Take the same company lock as the canonical writers before checking for a receipt.
            $permissions = $sale ? ['sales.return.create'] : ['purchasing.purchase.view', 'purchasing.return.manage', 'purchasing.cost.view'];
            if ($sale && $confirm) {
                $permissions[] = 'sales.return.post';
            }
            if ($sale && $draftId !== null) {
                array_push($permissions, 'sales.return.view', 'sales.return.manage', 'sales.invoice.view');
            }
            foreach ($permissions as $permission) {
                app(SalesActorGuard::class)->lockAndAuthorize($this->pageCompanyId, auth()->user(), $permission);
            }

            $receipt = CommandReceipt::where($key)->lockForUpdate()->first();
            $conflict = fn (string $message) => ValidationException::withMessages([
                $sale ? 'lines' : 'save' => __($message),
            ]);
            if ($receipt !== null || $draftId !== null) {
                // For creation the form ULID is also the resulting document's public ID.
                $current = $model::where('company_id', $this->pageCompanyId)
                    ->where('public_id', $draftId ?? $this->returnRequestId)->lockForUpdate()->first();
                if ($current === null || $current->isVoid()) {
                    throw $conflict('return_workflow.save_failed');
                }
                if ($receipt !== null) {
                    if (! hash_equals($receipt->request_hash, $this->returnDigest($intent, $current, $deferPosting))) {
                        throw $conflict($current->isPosted() ? 'platform.retry_changed' : 'workflow.saved_draft_changed');
                    }
                    if ($confirm && ! $deferPosting && ! $current->isPosted()) {
                        throw $conflict('return_workflow.confirm_failed');
                    }

                    return $current;
                }
                if (! $current->isDraft() || $this->returnDraftRevision !== $this->returnRevision($current)) {
                    throw $conflict('workflow.saved_draft_changed');
                }
            }

            $return = $save();
            if ($return !== null) {
                CommandReceipt::create($key + ['request_hash' => $this->returnDigest($intent, $return, $deferPosting)]);
                if ($confirm && ! $deferPosting && $return->isDraft()) {
                    // Posting failed. Only the corrected edit may submit a new intention.
                    $this->beginReturnRequest($return);
                }
            }

            return $return;
        });
    }

    /** @param array<mixed> $intent */
    private function returnDigest(array $intent, SalesReturn|PurchaseReturn $return, bool $deferPosting): string
    {
        if ($deferPosting) {
            // The receipt precedes posting. Only the exact saved revision can resume or replay it.
            return hash('sha256', json_encode([$intent, $this->returnRevision($return)], JSON_THROW_ON_ERROR));
        }

        return hash('sha256', json_encode([
            $intent, $return->status, $return->isDraft() ? $this->returnRevision($return) : null,
        ], JSON_THROW_ON_ERROR));
    }
}
