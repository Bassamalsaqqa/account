<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Domain\Sales\Documents\DocumentData;
use App\Domain\Sales\Queries\CustomerStatementQuery;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PublicShare;
use App\Services\Sales\DocumentDataBuilder;
use App\Services\Sales\DocumentRenderer;
use App\Services\Sales\DocumentRenderLimits;
use App\Services\Sales\FinancialSharePolicy;
use App\Services\Sales\FinancialShareReview;
use App\Services\Sales\IssuedFinancialShares;
use App\Services\Sales\PdfRendererService;
use App\Services\Sales\PublicShareService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class FinancialShareManager extends Component
{
    #[Locked]
    public int $companyId;

    #[Locked]
    public string $subjectType;

    #[Locked]
    public int $subjectId;

    #[Locked]
    public ?string $subjectPublicId = null;

    #[Locked]
    public string $requestKey;

    /** @var int|string|null */
    public $expiryDays = 7;

    public string $locale = 'ar';

    public ?string $password = null;

    public ?string $from = null;

    public ?string $to = null;

    #[Locked]
    public ?string $url = null;

    #[Locked]
    public ?string $qr = null;

    #[Locked]
    public ?string $selectedShareId = null;

    #[Locked]
    public bool $reviewing = false;

    #[Locked]
    public ?string $reviewProof = null;

    #[Locked]
    public bool $reviewRequired = false;

    #[Locked]
    public bool $incompleteParentRange = false;

    public bool $historyLoaded = false;

    public bool $historyOpen = false;

    public function mount(string $subjectType, int $subjectId, ?string $initialFrom = null, ?string $initialTo = null): void
    {
        $companyContext = app(CompanyContext::class);
        abort_unless(auth()->check() && $companyContext->hasCompany(), 403);
        $this->companyId = $companyContext->companyId();
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
        $this->requestKey = (string) Str::uuid();

        $company = $companyContext->company();
        $currentLocale = app()->getLocale();
        $this->locale = $company->isLanguageEnabled($currentLocale)
            ? $currentLocale
            : ((string) ($company->default_locale ?: 'ar'));

        $securitySettings = $company->securitySettings;
        $configuredExpiry = $securitySettings?->public_share_default_expiry_days;
        $defaultExpiry = ($configuredExpiry !== null && (int) $configuredExpiry > 0) ? (int) $configuredExpiry : 30;
        $this->expiryDays = $subjectType === PublicShare::SUBJECT_CUSTOMER_STATEMENT ? min($defaultExpiry, 30) : $defaultExpiry;

        $this->authorizeShare();

        if ($subjectType === PublicShare::SUBJECT_CUSTOMER_STATEMENT) {
            $customer = Customer::where('company_id', $this->companyId)
                ->whereKey($this->subjectId)
                ->firstOrFail();
            $this->subjectPublicId = $customer->public_id;
            $this->from = $this->normalizeDateInput($initialFrom);
            $this->to = $this->normalizeDateInput($initialTo);
        }
    }

    /** @return array<string, string> */
    protected function getListeners(): array
    {
        if ($this->subjectType !== PublicShare::SUBJECT_CUSTOMER_STATEMENT) {
            return [];
        }

        return [
            "customer-statement-dates-updated.{$this->subjectType}.{$this->subjectId}" => 'syncStatementDates',
        ];
    }

    public function syncStatementDates(
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $publicId = null,
    ): void {
        $this->authorizeShare();

        if ($this->subjectType !== PublicShare::SUBJECT_CUSTOMER_STATEMENT
            || $subjectType !== PublicShare::SUBJECT_CUSTOMER_STATEMENT
            || $subjectId !== $this->subjectId
            || ! is_string($publicId)
            || ! is_string($this->subjectPublicId)
            || ! hash_equals($this->subjectPublicId, $publicId)) {
            return;
        }

        $nextFrom = $this->normalizeDateInput($fromDate);
        $nextTo = $this->normalizeDateInput($toDate);
        $datesChanged = $nextFrom !== $this->normalizeDateInput($this->from)
            || $nextTo !== $this->normalizeDateInput($this->to);

        $this->from = $nextFrom;
        $this->to = $nextTo;
        $this->resetValidation(['from', 'to', 'share']);

        // The statement page requires both dates. Only the standalone sharing form
        // may deliberately request an open-ended period.
        $this->incompleteParentRange = $nextFrom === null || $nextTo === null;
        if ($datesChanged || $this->incompleteParentRange) {
            $this->clearDisplayedShare(scopeChanged: true);
        }
    }

    public function updating(string $property, mixed $value): void
    {
        if ($property === 'from') {
            $next = is_string($value) ? $this->normalizeDateInput($value) : null;
            if ($next !== $this->normalizeDateInput($this->from)) {
                $this->clearDisplayedShare(scopeChanged: true);
            }
        } elseif ($property === 'to') {
            $next = is_string($value) ? $this->normalizeDateInput($value) : null;
            if ($next !== $this->normalizeDateInput($this->to)) {
                $this->clearDisplayedShare(scopeChanged: true);
            }
        } elseif ($property === 'locale') {
            $next = is_string($value) ? $value : $this->locale;
            if ($next !== $this->locale) {
                $this->clearDisplayedShare(scopeChanged: true);
            }
        } elseif ($property === 'expiryDays') {
            $next = $this->normalizeExpiryDaysInput($value);
            if ($next !== $this->normalizeExpiryDaysInput($this->expiryDays)) {
                $this->clearDisplayedShare();
            }
        } elseif ($property === 'password') {
            $current = $this->password === '' ? null : $this->password;
            $next = ($value === '' || ! is_string($value)) ? null : $value;
            if ($next !== $current) {
                $this->clearDisplayedShare();
            }
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'from') {
            $this->from = $this->normalizeDateInput($this->from);
        } elseif ($property === 'to') {
            $this->to = $this->normalizeDateInput($this->to);
        } elseif ($property === 'expiryDays') {
            $this->expiryDays = $this->normalizeExpiryDaysInput($this->expiryDays);
        } elseif ($property === 'password') {
            $this->password = $this->password === '' ? null : $this->password;
        }
    }

    public function toggleReview(): void
    {
        $this->authorizeShare();
        $this->reviewing = ! $this->reviewing;
        if ($this->reviewing) {
            $this->reviewProof = null;
            $this->resetValidation('share');
        }
    }

    public function loadHistory(bool $open = true): void
    {
        $this->authorizeShare();
        $this->historyLoaded = true;
        $this->historyOpen = $open;
    }

    private function authorizeShare(): void
    {
        $context = app(CompanyContext::class);
        abort_unless(auth()->check() && $context->hasCompany() && $context->companyId() === $this->companyId, 403);
        DB::transaction(fn () => app(FinancialSharePolicy::class)->authorize($this->companyId, auth()->user(), $this->subjectType));
    }

    private function issuanceLocale(Company $company): string
    {
        if ($company->isLanguageEnabled($this->locale)) {
            return $this->locale;
        }

        $currentLocale = app()->getLocale();

        return $company->isLanguageEnabled($currentLocale) ? $currentLocale : (string) ($company->default_locale ?: 'ar');
    }

    /** @return array{locale:string,from:?string,to:?string} */
    private function scope(): array
    {
        return ['locale' => $this->locale, 'from' => $this->from, 'to' => $this->to];
    }

    public function create(): void
    {
        $this->authorizeShare();
        if ($this->incompleteParentRange) {
            $this->addError('share', __('sharing.invalid_dates'));

            return;
        }

        $this->from = $this->normalizeDateInput($this->from);
        $this->to = $this->normalizeDateInput($this->to);
        $this->password = $this->password === '' ? null : $this->password;

        $company = app(CompanyContext::class)->company();
        $this->locale = $this->issuanceLocale($company);

        $this->expiryDays = $this->normalizeExpiryDaysInput($this->expiryDays);

        $securitySettings = $company->securitySettings;
        $configuredExpiry = $securitySettings?->public_share_default_expiry_days;
        $defaultExpiry = ($configuredExpiry !== null && (int) $configuredExpiry > 0) ? (int) $configuredExpiry : 30;
        if (is_int($this->expiryDays) && $this->expiryDays <= 0) {
            $this->expiryDays = $this->subjectType === PublicShare::SUBJECT_CUSTOMER_STATEMENT ? min($defaultExpiry, 30) : $defaultExpiry;
        }

        $this->validate([
            'expiryDays' => ['required', 'integer', 'min:1', 'max:'.($this->subjectType === PublicShare::SUBJECT_CUSTOMER_STATEMENT ? 30 : 365)],
            'locale' => ['required', 'in:ar,en'],
            'password' => [$this->subjectType === PublicShare::SUBJECT_CUSTOMER_STATEMENT ? 'required' : 'nullable', 'string', 'min:8', 'max:128'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => array_filter(['nullable', 'date_format:Y-m-d', $this->from !== null ? 'after_or_equal:from' : null]),
        ]);

        try {
            $result = app(PublicShareService::class)->createShare(
                $company,
                auth()->user(),
                $this->subjectType,
                $this->subjectId,
                null,
                $this->password,
                $this->requestKey,
                $this->scope(),
                (int) $this->expiryDays,
                review: new FinancialShareReview($this->reviewProof),
            );
        } catch (ValidationException $exception) {
            if (! isset($exception->errors()['reviewProof'])) {
                throw $exception;
            }
            $this->requireReview();

            return;
        } catch (\InvalidArgumentException) {
            $this->addError('share', __('sharing.issuance_unavailable'));

            return;
        }

        $this->url = $result['url'];
        $this->selectedShareId = $result['share']->public_id;
        $this->password = null;
        $this->qr = null;
        $this->historyLoaded = true;
        $this->requestKey = (string) Str::uuid();
        $this->reviewProof = null;
        $this->reviewRequired = false;
    }

    public function recover(string $publicId): void
    {
        $this->authorizeShare();
        $this->clearDisplayedShare();
        $this->historyLoaded = true;

        try {
            $share = $this->managed($publicId);
            app(IssuedFinancialShares::class)->valid($share);
            $this->url = app(PublicShareService::class)->urlFor($share, auth()->user());
            $this->selectedShareId = $publicId;
            $this->reviewProof = null;
            $this->reviewRequired = false;
            $this->resetValidation('share');
        } catch (\InvalidArgumentException|DecryptException) {
            $this->addError('share', __('sharing.issuance_unavailable'));
        }
    }

    public function showQr(): void
    {
        $this->authorizeShare();
        if ($this->url !== null) {
            try {
                $this->qr = app(PdfRendererService::class)->generateQrDataUri($this->url);
            } catch (\InvalidArgumentException) {
                $this->qr = null;
                $this->addError('share', __('sharing.issuance_unavailable'));
            }
        }
    }

    public function revoke(string $publicId): void
    {
        $this->authorizeShare();
        app(PublicShareService::class)->revokeShare($this->managed($publicId), auth()->user());
        if ($this->selectedShareId === null || $this->selectedShareId === $publicId) {
            $this->clearDisplayedShare();
        }
    }

    private function requireReview(): void
    {
        $this->clearDisplayedShare();
        $this->reviewProof = null;
        $this->reviewRequired = true;
        $this->addError('share', __('financial_documents.review_changed'));
    }

    private function clearDisplayedShare(bool $scopeChanged = false): void
    {
        if ($scopeChanged) {
            $this->reviewProof = null;
        }
        $this->reviewing = false;
        $this->url = null;
        $this->qr = null;
        $this->selectedShareId = null;
    }

    private function managed(string $publicId): PublicShare
    {
        return PublicShare::where('company_id', $this->companyId)->where('subject_type', $this->subjectType)->where('subject_id', $this->subjectId)->where('public_id', $publicId)->firstOrFail();
    }

    private function currentPreview(string $companyTimezone): ?DocumentData
    {
        if ($this->incompleteParentRange) {
            return null;
        }

        $source = app(FinancialSharePolicy::class)->source($this->companyId, $this->subjectType, $this->subjectId);
        $locale = in_array($this->locale, ['ar', 'en'], true) ? $this->locale : 'ar';
        $builder = app(DocumentDataBuilder::class);
        if (! $source instanceof Customer) {
            // The public document embeds approved images and omits the private applications appendix.
            return $builder->build($source, forPdf: true, locale: $locale);
        }

        $dates = Validator::make(['from' => $this->from, 'to' => $this->to], [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => array_filter(['nullable', 'date_format:Y-m-d', $this->from !== null ? 'after_or_equal:from' : null]),
        ]);
        if ($dates->fails()) {
            return null;
        }

        app(DocumentRenderLimits::class)->assertStatementSource($this->companyId, $source->id);
        $to = $this->to ?? now($companyTimezone)->format('Y-m-d');

        return $builder->statement(app(CustomerStatementQuery::class)->execute($source, $this->from, $to), $locale);
    }

    public function render(): View
    {
        $this->authorizeShare();
        $this->from = $this->normalizeDateInput($this->from);
        $this->to = $this->normalizeDateInput($this->to);
        $company = app(CompanyContext::class)->company();
        $companyTimezone = $company->timezone;
        $preview = null;
        $previewError = null;
        $selected = null;
        $reviewHtml = null;
        $unavailableId = null;
        $issued = app(IssuedFinancialShares::class);

        if ($this->url !== null && $this->selectedShareId !== null) {
            try {
                $selected = $this->managed($this->selectedShareId);
                if ($selected->access_profile === null) {
                    // A legacy link has no frozen document to review.
                    $issued->valid($selected);
                } else {
                    $preview = $issued->content($selected);
                }
            } catch (\Throwable) {
                $unavailableId = $this->selectedShareId;
                $selected = null;
                $this->clearDisplayedShare();
                $previewError = __('financial_documents.link_unavailable');
            }
        } else {
            try {
                $this->locale = $this->issuanceLocale($company);
                $preview = $this->currentPreview($companyTimezone);
                if ($preview === null) {
                    $previewError = __('sharing.invalid_dates');
                }
            } catch (\InvalidArgumentException) {
                // A bounded refusal must leave the private detail screen and revocation available.
                $previewError = __('sharing.issuance_unavailable');
            }
        }

        if ($this->reviewing && $preview !== null) {
            try {
                $reviewHtml = app(DocumentRenderer::class)->html($preview, reviewOnly: true);
                $this->reviewRequired = false;
            } catch (\InvalidArgumentException) {
                if ($selected !== null) {
                    $unavailableId = $selected->public_id;
                    $selected = null;
                    $this->clearDisplayedShare();
                }
                $preview = null;
                $previewError = __('sharing.issuance_unavailable');
            }
        }
        if ($preview === null) {
            // Losing the reviewed copy cannot make an incidental render a first review.
            $this->reviewRequired = $this->reviewRequired || $this->reviewing || $this->reviewProof !== null;
            $this->reviewing = false;
            $this->reviewProof = null;
        }

        $shares = collect();
        $available = [];

        if ($this->historyLoaded) {
            $shares = PublicShare::where('company_id', $this->companyId)
                ->where('subject_type', $this->subjectType)
                ->where('subject_id', $this->subjectId)
                ->latest('id')
                ->limit(10)
                ->get();

            foreach ($shares as $share) {
                if ($share->public_id === $unavailableId || ! $share->isValid()) {
                    $available[$share->public_id] = false;

                    continue;
                }
                try {
                    if ($share->public_id !== $this->selectedShareId) {
                        $issued->valid($share);
                    }
                    $available[$share->public_id] = true;
                } catch (\Throwable) {
                    $available[$share->public_id] = false;
                }
            }
        }

        if ($selected !== null || $reviewHtml !== null) {
            $this->authorizeShare();
        }
        if ($selected !== null) {
            try {
                $issued->valid($selected);
            } catch (\Throwable) {
                $available[$selected->public_id] = false;
                $selected = null;
                $preview = null;
                $reviewHtml = null;
                $this->requireReview();
                $previewError = __('financial_documents.link_unavailable');
            }
        }

        if ($preview !== null && ! $this->reviewRequired) {
            $proof = FinancialShareReview::fingerprint(
                $company, auth()->user(), $this->subjectType, $this->subjectId, $this->requestKey, $this->scope(), $preview
            );
            // Password edits, history and other incidental renders cannot approve changed live content.
            if ($selected === null && $this->reviewProof !== null && ! hash_equals($this->reviewProof, $proof)) {
                $this->requireReview();
                $reviewHtml = null;
            } else {
                $this->reviewProof = $proof;
            }
        }

        $message = __('sharing.message', [], $preview->locale ?? app()->getLocale());
        $shareMessage = $this->url === null ? null : $message."\n".$this->url;

        return view('livewire.financial-share-manager', [
            'preview' => $preview,
            'previewError' => $previewError,
            'reviewHtml' => $reviewHtml,
            'selected' => $selected,
            'shares' => $shares,
            'available' => $available,
            'shareMessage' => $shareMessage,
            'shareText' => $message,
            'companyTimezone' => $companyTimezone,
        ]);
    }

    private function normalizeDateInput(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeExpiryDaysInput(mixed $value): int|string|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^-?\d+$/', $trimmed) === 1) {
            return (int) $trimmed;
        }

        return $trimmed;
    }
}
