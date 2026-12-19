<?php

declare(strict_types=1);

namespace App\Actions\Purchasing;

use App\Application\Platform\TenantWriteAccess;
use App\Models\CommandReceipt;
use App\Models\Company;
use App\Models\Purchase;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Purchasing\PurchaseDraftBuilder;
use App\Services\Purchasing\PurchaseDraftWriter;
use App\Services\Purchasing\PurchaseFormConfirmation;
use App\Services\Sales\SalesActorGuard;
use Illuminate\Validation\ValidationException;

final class CreatePurchaseDraftAction
{
    public const string MANUAL_CREATE = 'purchase.draft.create';

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    public function execute(Company $company, User $actor, array $data, array $options = []): Purchase
    {
        return $this->create($company, $actor, $data, $options);
    }

    /** @param array<string,mixed> $data */
    public function fromForm(Company $company, User $actor, array $data, string $identity, bool $preview): Purchase
    {
        $id = app(PurchaseFormConfirmation::class)->draftId((int) $company->id, $actor, $identity);

        return $this->create($company, $actor, $data, [], $id, $preview);
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $options
     */
    private function create(Company $company, User $actor, array $data, array $options, ?string $id = null, bool $preview = false): Purchase
    {
        return app(TenantWriteAccess::class)->transaction((int) $company->id, function () use ($company, $actor, $data, $options, $id, $preview): Purchase {
            $guard = app(SalesActorGuard::class);
            $company = $guard->lockAndAuthorize((int) $company->id, $actor, 'purchasing.purchase.create');
            $guard->lockAndAuthorize((int) $company->id, $actor, 'purchasing.cost.view');
            if ($id !== null) {
                // The authenticated ULID is both the command key and the resulting draft's id.
                // The receipt survives owner deletion, so replay cannot recreate a discarded draft.
                $key = ['company_id' => $company->id, 'user_id' => $actor->id, 'action' => self::MANUAL_CREATE, 'idempotency_key' => $id];
                $digest = hash('sha256', json_encode([$data, $preview], JSON_THROW_ON_ERROR));
                $receipt = CommandReceipt::where($key)->lockForUpdate()->first();
                if ($receipt !== null) {
                    $guard->lockAndAuthorize((int) $company->id, $actor, 'purchasing.purchase.view');
                    $saved = Purchase::where('company_id', $company->id)->where('created_by', $actor->id)
                        ->where('public_id', $id)->lockForUpdate()->first();
                    // Successful confirmations have their own receipt. Never issue a fresh
                    // confirmation from a stale pre-save snapshot of an edited draft.
                    if ($preview || ! hash_equals($receipt->request_hash, $digest) || ! $saved?->isDraft()) {
                        throw ValidationException::withMessages(['draft' => __('workflow.saved_draft_changed')]);
                    }

                    // Replays only recover the destination. The current lines may
                    // already belong to a later edit of this draft.
                    return $saved;
                }
                CommandReceipt::create($key + ['request_hash' => $digest]);
            }
            $draft = app(PurchaseDraftBuilder::class)->prepare($company, $data, null, $options);
            $purchase = Purchase::create(['public_id' => $id] + $draft->header + ['company_id' => $company->id, 'created_by' => $actor->id]);
            app(PurchaseDraftWriter::class)->replaceLines($purchase, $draft);
            app(AuditService::class)->log($company->id, 'purchase.draft.created', 'Purchase draft created', $actor->id, $purchase, null, $purchase->only(['vendor_id', 'warehouse_id', 'currency_code']));

            return $purchase->load('lines.lots', 'landedCostAllocations');
        });
    }
}
