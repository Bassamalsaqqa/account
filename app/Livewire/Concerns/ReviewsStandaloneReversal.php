<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Models\Company;
use App\Services\Reviews\StandaloneReversalReview;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

trait ReviewsStandaloneReversal
{
    /** @var array<string, mixed> */
    #[Locked]
    public array $reversalReview = [];

    abstract protected function applyReviewedReversal(string $kind, int $id): void;

    public function closeReversalReview(): void
    {
        $this->reversalReview = [];
        // Livewire fills only the inputs declared by the current detail page.
        $this->fill(['reason' => '', 'reversalReason' => '', 'reversalDate' => '']);
    }

    public function openReversalReview(string $kind = '', int $id = 0): void
    {
        $this->resetErrorBag();
        $review = DB::transaction(fn () => $this->buildReversalReview($kind, $id));
        $identity = ['actor', 'kind', 'id'];
        if ($this->reversalReview !== [] && Arr::only($this->reversalReview, $identity) !== Arr::only($review, $identity)) {
            $this->closeReversalReview();
        }
        if ($this->hasProperty('reversalDate') && $this->getPropertyValue('reversalDate') === '') {
            $this->fill(['reversalDate' => now(app(CompanyContext::class)->company()->timezone)->toDateString()]);
        }
        $this->reversalReview = $review;
    }

    /** @return array<string, mixed> */
    private function buildReversalReview(string $kind, int $id, bool $lock = true): array
    {
        $companyId = (int) app(CompanyContext::class)->companyId();
        abort_unless($companyId === $this->pageCompanyId, 403);
        if ($lock) {
            Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
        }

        return app(StandaloneReversalReview::class)->build($this, $kind, $id, $companyId, $lock);
    }

    public function renderingReviewsStandaloneReversal(): void
    {
        if ($this->reversalReview === []) {
            return;
        }
        try {
            $fresh = $this->buildReversalReview($this->reversalReview['kind'], $this->reversalReview['id'], false);
            if ($this->reversalReview['actor'] !== $fresh['actor']) {
                $this->closeReversalReview();

                return;
            }
            // Refresh the visible impact but retain the reviewed digest for confirmation.
            $this->reversalReview['blocked'] = $fresh['blocked'];
            $this->reversalReview['reversed'] = $fresh['reversed'];
            $this->reversalReview['rows'] = $fresh['rows'];
            $this->reversalReview['recovery'] = $fresh['recovery'];
        } catch (AuthorizationException) {
            $this->closeReversalReview();
        }
    }

    public function confirmReversalReview(): void
    {
        abort_if($this->reversalReview === [], 403);
        $this->resetErrorBag();
        DB::transaction(function (): void {
            $plan = $this->reversalReview;
            $fresh = $this->buildReversalReview($plan['kind'], $plan['id']);
            abort_unless($plan['actor'] === $fresh['actor'], 403);
            if ($fresh['reversed']) {
                $this->reversalReview = $fresh;
                $this->addError('review', __('standalone.already_reversed'));

                return;
            }
            if (Arr::only($fresh, ['actor', 'kind', 'id', 'digest', 'blocked']) !== Arr::only($plan, ['actor', 'kind', 'id', 'digest', 'blocked'])) {
                $this->reversalReview = $fresh;
                $this->addError('review', __('standalone.stale'));

                return;
            }
            if ($plan['blocked']) {
                $this->addError('review', __('standalone.blocked'));

                return;
            }
            $this->applyReviewedReversal($plan['kind'], $plan['id']);
            if ($this->getErrorBag()->isEmpty()) {
                $this->closeReversalReview();
            }
        });
    }
}
