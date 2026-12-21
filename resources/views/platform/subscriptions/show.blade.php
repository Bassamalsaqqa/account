@extends('layouts.platform')

@php
    use App\Domain\Sales\Formatters\SalesMoneyFormatter;

    $exactMoney = static function (string $value): string {
        $decimal = \Brick\Math\BigDecimal::of($value)->strippedOfTrailingZeros();
        return SalesMoneyFormatter::format($decimal, scale: max(2, $decimal->getScale()));
    };
    $submittedOperation = old('form_company_public_id') === $company->public_id ? old('form_operation') : null;
    $oldFor = static function (string $operation, string $key, mixed $fallback = null) use ($submittedOperation): mixed {
        $value = $submittedOperation === $operation ? old($key, $fallback) : $fallback;
        return is_scalar($value) || $value === null ? $value : $fallback;
    };
    $stalePayment = $submittedOperation === 'payment'
        && (string) $oldFor('payment', 'expected_revision') !== (string) ($subscription->revision ?? 0);
    $selectedCharge = $outstandingCharges[0] ?? null;
    if ($submittedOperation === 'payment') {
        // Never substitute a different period if the original charge left this page.
        $restoredId = (string) $oldFor('payment', 'charge_id');
        $selectedCharge = collect($outstandingCharges)->first(static fn ($charge) => (string) $charge->id === $restoredId);
    }
    $selectedChargeId = (string) ($selectedCharge->id ?? '');
    $canBrowse = in_array('company.read', request()->attributes->get('platform_permissions', []), true);
    $companyName = app()->getLocale() === 'en' ? ($company->name_en ?: $company->name_ar) : $company->name_ar;
@endphp

@section('breadcrumb')
    @if($canBrowse)
        <span class="text-border-strong shrink-0 hidden sm:inline">/</span>
        <a href="{{ route('platform.index') }}" class="hover:text-primary font-semibold hidden sm:inline">{{ __('platform.companies') }}</a>
        <span class="text-border-strong shrink-0">/</span>
        <a href="{{ route('platform.companies.show', $company->public_id) }}" class="hover:text-primary font-semibold truncate max-w-xs"><bdi>{{ $companyName }}</bdi></a>
    @endif
    <span class="text-border-strong shrink-0">/</span>
    <span class="text-text-primary font-semibold truncate">{{ __('subscriptions.subscription_details') }}</span>
@endsection

@section('content')
<div class="space-y-4">
    @if($canBrowse)
        <a href="{{ route('platform.companies.show', $company->public_id) }}"
           class="inline-flex min-h-11 lg:min-h-9.5 items-center gap-1.5 text-sm font-semibold text-text-secondary hover:text-primary">
            <x-icon name="chevron" class="size-4 rtl:rotate-180" />
            {{ __('subscriptions.back_to_company') }}
        </a>
    @endif

    <section class="space-y-4 rounded-card border border-border bg-surface p-4 sm:p-5" aria-labelledby="subscription-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <h1 id="subscription-title" class="wrap-anywhere text-xl sm:text-2xl font-bold">
                    {{ __('subscriptions.title') }} — <bdi>{{ $companyName }}</bdi>
                </h1>
                <bdi dir="ltr" class="break-all font-mono text-xs text-text-secondary">{{ $company->public_id }}</bdi>
            </div>
            @if($subscription === null)
                <x-badge>{{ __('subscriptions.status_unmanaged') }}</x-badge>
            @else
                @php
                    $state = $timeline['state'];
                    $restricted = $effectiveEnforcement && $state === 'read_only';
                    $stateLabel = match($state) {
                        'active' => __('subscriptions.status_active'),
                        'approaching_renewal' => trans_choice('subscriptions.status_approaching_renewal', $timeline['days_until_renewal'], ['days' => $timeline['days_until_renewal']]),
                        'expired_in_grace' => __('subscriptions.status_expired_in_grace', ['date' => "\u{2066}".$timeline['read_only_from']."\u{2069}"]),
                        'read_only' => __('subscriptions.status_read_only'),
                    };
                @endphp
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <x-badge :variant="$state === 'active' ? 'success' : 'warning'">{{ $stateLabel }}</x-badge>
                    @if($restricted)
                        <strong class="text-danger">{{ __('subscriptions.restricted_now') }}</strong>
                    @elseif($effectiveEnforcement)
                        <span>{{ __('subscriptions.enforcement_active') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $timeline['read_only_from'] }}</bdi></span>
                    @else
                        <span class="text-text-secondary">{{ __('subscriptions.enforcement_preview') }}</span>
                    @endif
                </div>
            @endif
        </div>

        @if($timeline['reminder_due'] ?? false)
            <p role="status" class="text-sm font-semibold text-warning">{{ __('subscriptions.reminder_due_alert') }}</p>
        @endif

        @if($subscription !== null)
            <dl class="grid grid-cols-2 gap-4 border-t border-border pt-4 text-sm text-text-secondary wrap-anywhere xl:grid-cols-4">
                <div class="min-w-0">
                    <dt>{{ __('subscriptions.plan') }}</dt>
                    <dd class="wrap-anywhere text-lg font-bold text-text-primary"><bdi>{{ $subscription->plan }}</bdi></dd>
                </div>
                <div class="min-w-0">
                    <dt>{{ __('subscriptions.fee') }}</dt>
                    <dd class="wrap-anywhere text-lg font-bold text-text-primary"><bdi class="font-mono tabular-nums" dir="ltr">{{ $exactMoney($subscription->fee) }} {{ $subscription->currency }}</bdi></dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.renews_on') }}</dt>
                    <dd class="font-bold text-text-primary"><bdi class="font-mono tabular-nums" dir="ltr">{{ $subscription->renews_on }}</bdi></dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.starts_on') }}</dt>
                    <dd><bdi class="font-mono tabular-nums" dir="ltr">{{ $subscription->starts_on }}</bdi></dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.grace_days') }}</dt>
                    <dd><bdi class="font-mono tabular-nums" dir="ltr">{{ $subscription->grace_days }}</bdi></dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.reminder_days') }}</dt>
                    <dd><bdi class="font-mono tabular-nums" dir="ltr">{{ implode(', ', $reminderDays) }}</bdi></dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.enforcement_enabled') }}</dt>
                    <dd>{{ $companyEnforcement ? __('platform.on') : __('platform.off') }}</dd>
                </div>
                <div>
                    <dt>{{ __('subscriptions.revision') }}</dt>
                    <dd><bdi class="font-mono tabular-nums" dir="ltr">#{{ $subscription->revision }}</bdi></dd>
                </div>
            </dl>
            @if($subscription->notes)
                <p class="wrap-anywhere text-sm text-text-secondary"><strong>{{ __('subscriptions.notes') }}</strong> <bdi class="whitespace-pre-wrap">{{ $subscription->notes }}</bdi></p>
            @endif
        @endif
    </section>

    @if($errors->any() && $submittedOperation !== null)
        <div role="alert" tabindex="-1" autofocus class="scroll-mt-20 rounded-card border border-danger/30 bg-danger-bg p-4 text-sm text-danger">
            <p class="font-bold">{{ __('platform.check_fields') }}</p>
            <ul class="list-disc list-inside">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="divide-y divide-border rounded-card border border-border bg-surface">
        <!-- Form 1: Configure / Save Terms -->
        <details name="subscription-task" @if($subscription === null || $submittedOperation === 'configure') open @endif
             x-data="{ review: false, saving: false, summary: {} }"
             x-init="$watch('review', shown => $nextTick(() => (shown ? $refs.reviewPanel : $refs.plan).focus()))"
             @submit="if (!review || saving) { $event.preventDefault(); } else { saving = true; }">
            <summary class="cursor-pointer px-4 py-3 font-bold hover:bg-surface-soft">
                {{ $subscription === null ? __('subscriptions.configure_title') : __('subscriptions.edit_terms') }}
                <span class="block text-sm font-normal text-text-secondary">{{ $subscription === null ? __('subscriptions.first_charge') : __('subscriptions.terms_help') }}</span>
            </summary>

            <form method="POST" action="{{ route('platform.companies.subscription.update', [$company->public_id, 'configure']) }}" class="space-y-4 p-4">
                @csrf
                <input type="hidden" name="request_key" value="{{ $oldFor('configure', 'request_key', $requestKey) }}">
                <input type="hidden" name="expected_revision" value="{{ $oldFor('configure', 'expected_revision', $subscription->revision ?? 0) }}">

                <div :hidden="review" class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="min-w-0 sm:col-span-2">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_plan">
                                {{ __('subscriptions.plan') }}
                            </label>
                            @if($errors->has('plan') && $submittedOperation === 'configure')
                                <p id="term_plan-error" class="mb-1 text-sm text-danger">{{ $errors->first('plan') }}</p>
                            @endif
                            <input dir="auto" x-ref="plan"
                                   id="term_plan"
                                   @if($errors->has('plan') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_plan-error" @endif
                                   name="plan"
                                   type="text"
                                   value="{{ $oldFor('configure', 'plan', $subscription->plan ?? '') }}"
                                   class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20"
                                   maxlength="100"
                                   required>
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_fee">
                                {{ __('subscriptions.fee') }}
                            </label>
                            @if($errors->has('fee') && $submittedOperation === 'configure')
                                <p id="term_fee-error" class="mb-1 text-sm text-danger">{{ $errors->first('fee') }}</p>
                            @endif
                            <input x-ref="fee"
                                   id="term_fee"
                                   inputmode="decimal"
                                   @if($errors->has('fee') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_fee-error" @endif
                                   name="fee"
                                   type="text"
                                   dir="ltr"
                                   value="{{ $oldFor('configure', 'fee', SalesMoneyFormatter::formatMoneyInput($subscription->fee ?? null)) }}"
                                   pattern="^\d{1,14}(\.\d{1,6})?$"
                                   class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                   required>
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_currency">
                                {{ __('subscriptions.currency') }}
                            </label>
                            @if($errors->has('currency') && $submittedOperation === 'configure')
                                <p id="term_currency-error" class="mb-1 text-sm text-danger">{{ $errors->first('currency') }}</p>
                            @endif
                            <select dir="ltr" x-ref="currency"
                                    id="term_currency"
                                   @if($errors->has('currency') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_currency-error" @endif
                                    name="currency"
                                    class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20"
                                    required>
                                @foreach(['ILS', 'USD', 'JOD'] as $cur)
                                    <option value="{{ $cur }}" @selected($oldFor('configure', 'currency', $subscription->currency ?? $company->base_currency_code) === $cur)>
                                        {{ $cur }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_starts_on">
                                {{ __('subscriptions.starts_on') }}
                            </label>
                            @if($errors->has('starts_on') && $submittedOperation === 'configure')
                                <p id="term_starts_on-error" class="mb-1 text-sm text-danger">{{ $errors->first('starts_on') }}</p>
                            @endif
                            @if($subscription !== null)
                                <input type="hidden" name="starts_on" value="{{ $subscription->starts_on }}">
                                <div class="min-h-11 w-full rounded-control border border-border bg-surface-soft px-3.5 flex items-center font-mono text-sm text-text-muted" dir="ltr">
                                    {{ $subscription->starts_on }}
                                </div>
                            @else
                                <input x-ref="starts_on"
                                       id="term_starts_on"
                                   @if($errors->has('starts_on') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_starts_on-error" @endif
                                       name="starts_on"
                                       type="date"
                                       dir="ltr"
                                       value="{{ $oldFor('configure', 'starts_on', now()->setTimezone($company->timezone)->toDateString()) }}"
                                       class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                       required>
                            @endif
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_renews_on">
                                {{ __('subscriptions.renews_on') }}
                            </label>
                            @if($errors->has('renews_on') && $submittedOperation === 'configure')
                                <p id="term_renews_on-error" class="mb-1 text-sm text-danger">{{ $errors->first('renews_on') }}</p>
                            @endif
                            @if($subscription !== null)
                                <input type="hidden" name="renews_on" value="{{ $subscription->renews_on }}">
                                <div class="min-h-11 w-full rounded-control border border-border bg-surface-soft px-3.5 flex items-center font-mono text-sm text-text-muted" dir="ltr">
                                    {{ $subscription->renews_on }}
                                </div>
                            @else
                                <input x-ref="renews_on"
                                       id="term_renews_on"
                                   @if($errors->has('renews_on') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_renews_on-error" @endif
                                       name="renews_on"
                                       type="date"
                                       dir="ltr"
                                       value="{{ $oldFor('configure', 'renews_on', now()->setTimezone($company->timezone)->addMonth()->toDateString()) }}"
                                       class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                       required>
                            @endif
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_grace_days">
                                {{ __('subscriptions.grace_days') }}
                            </label>
                            @if($errors->has('grace_days') && $submittedOperation === 'configure')
                                <p id="term_grace_days-error" class="mb-1 text-sm text-danger">{{ $errors->first('grace_days') }}</p>
                            @endif
                            <input dir="ltr" x-ref="grace_days"
                                   id="term_grace_days"
                                   @if($errors->has('grace_days') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_grace_days-error" @endif
                                   name="grace_days"
                                   type="number"
                                   min="0"
                                   max="365"
                                   value="{{ $oldFor('configure', 'grace_days', $subscription->grace_days ?? config('subscriptions.grace_days', 7)) }}"
                                   class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20"
                                   required>
                        </div>

                        <div class="min-w-0">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_reminder_days">
                                {{ __('subscriptions.reminder_days') }}
                            </label>
                            @if($errors->hasAny(['reminder_days', 'reminder_days.*']) && $submittedOperation === 'configure')
                                <p id="term_reminder_days-error" class="mb-1 text-sm text-danger">{{ ($errors->first('reminder_days') ?: $errors->first('reminder_days.*')) }}</p>
                            @endif
                            <input x-ref="reminder_days"
                                   id="term_reminder_days"
                                   @if($errors->hasAny(['reminder_days', 'reminder_days.*']) && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_reminder_days-error" @endif
                                   name="reminder_days"
                                   type="text"
                                   dir="ltr"
                                   value="{{ $oldFor('configure', 'reminder_days', is_array($reminderDays) ? implode(', ', $reminderDays) : '14, 7, 1') }}"
                                   placeholder="14, 7, 1"
                                   class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                   required>
                            <p class="text-xs text-text-muted mt-1">{{ __('subscriptions.reminder_days_help') }}</p>
                        </div>

                        <div class="min-w-0 sm:col-span-2">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_enforcement">
                                {{ __('subscriptions.enforcement_enabled') }}
                            </label>
                            @if($errors->has('enforcement_enabled') && $submittedOperation === 'configure')
                                <p id="term_enforcement-error" class="mb-1 text-sm text-danger">{{ $errors->first('enforcement_enabled') }}</p>
                            @endif
                            <select x-ref="enforcement_enabled"
                                    id="term_enforcement"
                                   aria-describedby="term-enforcement-help @if($errors->has('enforcement_enabled') && $submittedOperation === 'configure') term_enforcement-error @endif"
                                    @if($errors->has('enforcement_enabled') && $submittedOperation === 'configure') aria-invalid="true" @endif
                                    name="enforcement_enabled"
                                    class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20">
                                <option value="0" @selected((string) $oldFor('configure', 'enforcement_enabled', $subscription->enforcement_enabled ?? 0) === '0')>
                                    {{ __('platform.off') }}
                                </option>
                                <option value="1" @selected((string) $oldFor('configure', 'enforcement_enabled', $subscription->enforcement_enabled ?? 0) === '1')>
                                    {{ __('platform.on') }}
                                </option>
                            </select>
                            <p id="term-enforcement-help" class="text-sm text-text-secondary mt-1 leading-relaxed">
                                {{ __('subscriptions.enforcement_enabled_help') }}
                                @if(!$globalEnforcement)
                                    {{ __('subscriptions.platform_off') }}
                                @endif
                            </p>
                        </div>

                        <div class="min-w-0 sm:col-span-2">
                            <label class="block font-bold text-sm text-text-secondary mb-1.5" for="term_notes">
                                {{ __('subscriptions.notes') }}
                            </label>
                            @if($errors->has('notes') && $submittedOperation === 'configure')
                                <p id="term_notes-error" class="mb-1 text-sm text-danger">{{ $errors->first('notes') }}</p>
                            @endif
                            <textarea x-ref="notes"
                                      id="term_notes"
                                   @if($errors->has('notes') && $submittedOperation === 'configure') aria-invalid="true" aria-describedby="term_notes-error" @endif
                                      name="notes"
                                      rows="2"
                                      maxlength="2000"
                                      class="w-full rounded-control border border-border-control bg-surface p-3 text-sm text-text-primary focus:border-primary focus:ring-primary/20">{{ $oldFor('configure', 'notes', $subscription->notes ?? '') }}</textarea>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-border flex justify-end">
                        <button type="button"
                                class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer"
                                @keydown.enter.prevent
                                @keyup.enter.prevent="$el.click()"
                                @click="if ($el.form.reportValidity()) {
                                    summary = {
                                        plan: $refs.plan.value,
                                        fee: $refs.fee.value,
                                        currency: $refs.currency.value,
                                        grace_days: $refs.grace_days.value,
                                        reminder_days: $refs.reminder_days.value,
                                        enforcement: $refs.enforcement_enabled.selectedOptions[0].textContent,
                                        starts_on: $el.form.elements.starts_on.value,
                                        renews_on: $el.form.elements.renews_on.value
                                    };
                                    review = true;
                                }">
                            <span>{{ __('subscriptions.review_title') }}</span>
                            <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                        </button>
                    </div>
                </div>

                <!-- Review Step -->
                <div :hidden="!review" hidden x-cloak x-ref="reviewPanel" tabindex="-1" role="group" aria-label="{{ __('subscriptions.review_title') }}" class="scroll-mt-20 space-y-4">
                    <div class="space-y-2 border-y border-border py-3 text-sm wrap-anywhere">
                        <p class="font-bold"><bdi>{{ $companyName }}</bdi> <bdi dir="ltr" class="font-mono text-xs break-all">{{ $company->public_id }}</bdi></p>
                        <p class="font-bold">{{ __('subscriptions.review_title') }}</p>
                        <div class="grid gap-2 sm:grid-cols-2 text-sm wrap-anywhere">
                            <div><span class="text-text-muted">{{ __('subscriptions.plan') }}:</span> <strong x-text="summary.plan"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.fee') }}:</span> <strong dir="ltr" x-text="window.accountingExactMoney(summary.fee) + ' ' + summary.currency"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.grace_days') }}:</span> <strong dir="ltr" x-text="summary.grace_days"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.reminder_days') }}:</span> <strong dir="ltr" x-text="summary.reminder_days"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.starts_on') }}:</span> <strong dir="ltr" x-text="summary.starts_on"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.renews_on') }}:</span> <strong dir="ltr" x-text="summary.renews_on"></strong></div>
                            <div><span class="text-text-muted">{{ __('subscriptions.enforcement_enabled') }}:</span> <strong x-text="summary.enforcement"></strong></div>
                        </div>
                        @if(!$globalEnforcement)
                            <p class="text-text-secondary">{{ __('subscriptions.platform_off') }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-3 pt-2">
                        <button type="button"
                                class="inline-flex min-h-11 items-center justify-center rounded-control border border-border-control bg-surface px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer"
                                @click="review = false"
                                    @keydown.enter.prevent
                                    @keyup.enter.prevent="$el.click()"
                                :disabled="saving">
                            {{ __('subscriptions.review_edit') }}
                        </button>
                        <button type="submit"
                                class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer disabled:opacity-50"
                                :disabled="saving">
                            <x-icon name="check" class="w-4 h-4" />
                            <span>{{ __('subscriptions.save_terms') }}</span>
                        </button>
                    </div>
                </div>
            </form>
        </details>

        @if($subscription !== null)
            <!-- Form 2: Renew Subscription Period -->
            <details name="subscription-task" @if($submittedOperation === 'renew') open @endif
                 x-data="{ review: false, saving: false, newDate: @js($oldFor('renew', 'renews_on', now()->parse($subscription->renews_on)->addMonthNoOverflow()->toDateString())) }"
                 x-init="$watch('review', shown => $nextTick(() => (shown ? $refs.reviewPanel : $refs.newDateInput).focus()))"
                 @submit="if (!review || saving) { $event.preventDefault(); } else { saving = true; }">
                <summary class="cursor-pointer px-4 py-3 font-bold hover:bg-surface-soft">
                    {{ __('subscriptions.renew_title') }}
                    <span class="block text-sm font-normal text-text-secondary">{{ __('subscriptions.renew_desc') }}</span>
                </summary>

                <form method="POST" action="{{ route('platform.companies.subscription.update', [$company->public_id, 'renew']) }}" class="space-y-4 p-4">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $oldFor('renew', 'request_key', $requestKey) }}">
                    <input type="hidden" name="expected_revision" value="{{ $oldFor('renew', 'expected_revision', $subscription->revision) }}">

                    <div :hidden="review" class="space-y-4">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <p class="font-bold text-sm text-text-secondary mb-1.5">{{ __('subscriptions.current_renewal') }}</p>
                                <div class="min-h-11 w-full rounded-control border border-border bg-surface-soft px-3.5 flex items-center font-mono text-sm text-text-secondary" dir="ltr">
                                    {{ $subscription->renews_on }}
                                </div>
                            </div>

                            <div class="min-w-0">
                                <label class="block font-bold text-sm text-text-secondary mb-1.5" for="renew_new_date">
                                    {{ __('subscriptions.new_renews_on') }}
                                </label>
                            @if($errors->has('renews_on') && $submittedOperation === 'renew')
                                <p id="renew_new_date-error" class="mb-1 text-sm text-danger">{{ $errors->first('renews_on') }}</p>
                            @endif
                                <input x-ref="newDateInput"
                                       id="renew_new_date"
                                   @if($errors->has('renews_on') && $submittedOperation === 'renew') aria-invalid="true" aria-describedby="renew_new_date-error" @endif
                                       name="renews_on"
                                       type="date"
                                       dir="ltr"
                                       x-model="newDate"
                                       min="{{ now()->parse($subscription->renews_on)->addDay()->toDateString() }}"
                                       class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                       required>
                            </div>

                            <div class="min-w-0 sm:col-span-2">
                                <label class="block font-bold text-sm text-text-secondary mb-1.5" for="renew_notes">
                                    {{ __('subscriptions.notes') }}
                                </label>
                                @if($errors->has('notes') && $submittedOperation === 'renew')
                                    <p id="renew_notes-error" class="mb-1 text-sm text-danger">{{ $errors->first('notes') }}</p>
                                @endif
                                <textarea id="renew_notes"
                                          @if($errors->has('notes') && $submittedOperation === 'renew') aria-invalid="true" aria-describedby="renew_notes-error" @endif
                                          name="notes"
                                          rows="2"
                                          maxlength="2000"
                                          placeholder="{{ app()->getLocale() === 'ar' ? 'ملاحظة التجديد (اختياري)...' : 'Renewal notes (optional)...' }}"
                                          class="w-full rounded-control border border-border-control bg-surface p-3 text-sm text-text-primary focus:border-primary focus:ring-primary/20">{{ $oldFor('renew', 'notes') }}</textarea>
                            </div>
                        </div>

                        <div class="pt-3 border-t border-border flex justify-end">
                            <button type="button"
                                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer"
                                    @keydown.enter.prevent
                                    @keyup.enter.prevent="$el.click()"
                                    @click="if ($el.form.reportValidity()) { review = true; }">
                                <span>{{ __('subscriptions.review_title') }}</span>
                                <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                            </button>
                        </div>
                    </div>

                    <!-- Review Step -->
                    <div :hidden="!review" hidden x-cloak x-ref="reviewPanel" tabindex="-1" role="group" aria-label="{{ __('subscriptions.review_title') }}" class="scroll-mt-20 space-y-4">
                        <div class="space-y-2 border-y border-border py-3 text-sm wrap-anywhere">
                            <p class="font-bold"><bdi>{{ $companyName }}</bdi> <bdi dir="ltr" class="font-mono text-xs break-all">{{ $company->public_id }}</bdi></p>
                            <p class="font-bold text-sm text-text-primary">{{ __('subscriptions.renew_title') }}</p>
                            <p>{{ __('subscriptions.new_renews_on') }} <strong class="font-mono tabular-nums" dir="ltr" x-text="newDate"></strong></p>
                            <p>{{ __('subscriptions.new_charge') }} <strong class="font-mono tabular-nums" dir="ltr">{{ $exactMoney($subscription->fee) }} {{ $subscription->currency }}</strong></p>
                            <p class="text-text-secondary">{{ __('subscriptions.renew_desc') }}</p>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-3 pt-2">
                            <button type="button"
                                    class="inline-flex min-h-11 items-center justify-center rounded-control border border-border-control bg-surface px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer"
                                    @click="review = false"
                                    @keydown.enter.prevent
                                    @keyup.enter.prevent="$el.click()"
                                    :disabled="saving">
                                {{ __('subscriptions.review_edit') }}
                            </button>
                            <button type="submit"
                                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer disabled:opacity-50"
                                    :disabled="saving">
                                <x-icon name="check" class="w-4 h-4" />
                                <span>{{ __('subscriptions.renew_button') }}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </details>

            <!-- Form 3: Payment is scoped to the outstanding charges on this page. -->
            @if ($stalePayment)
                <div role="alert" class="space-y-2 px-4 py-3 text-sm">
                    <p>{{ __('subscriptions.stale_revision') }}</p>
                    <a data-review-charges class="inline-flex min-h-11 items-center font-semibold text-primary underline"
                       href="{{ route('platform.companies.subscription.show', ['publicId' => $company->public_id, 'page' => $charges->currentPage(), 'per_page' => $charges->perPage()]) }}">
                        {{ __('subscriptions.review_current_charges') }}
                    </a>
                </div>
            @else
                <details name="subscription-task" @if($submittedOperation === 'payment') open @endif
                     x-data="{
                        review: false,
                        saving: false,
                        summary: {},
                        selectedChargeId: @js($selectedChargeId),
                        charges: {
                            @foreach($outstandingCharges as $c)
                                '{{ $c->id }}': {
                                    currency: '{{ $c->currency }}',
                                    outstanding: '{{ SalesMoneyFormatter::formatMoneyInput($c->outstanding) }}',
                                    starts_on: '{{ $c->starts_on }}',
                                    ends_before: '{{ $c->ends_before }}'
                                },
                            @endforeach
                        },
                        amount: @js($oldFor('payment', 'amount', SalesMoneyFormatter::formatMoneyInput($selectedCharge->outstanding ?? null))),
                        currency: @js($oldFor('payment', 'currency', $selectedCharge->currency ?? $subscription->currency)),
                        updateCharge(id) {
                            const c = this.charges[id];
                            if (c) {
                                this.currency = c.currency;
                                this.amount = c.outstanding;
                            }
                        }
                     }"
                     x-init="$watch('review', shown => $nextTick(() => (shown ? $refs.reviewPanel : $refs.charge).focus()))"
                     @submit="if (!review || saving) { $event.preventDefault(); } else { saving = true; }">
                    <summary class="cursor-pointer px-4 py-3 font-bold hover:bg-surface-soft">
                        {{ __('subscriptions.payment_title') }}
                        <span class="block text-sm font-normal text-text-secondary">
                            @if(count($outstandingCharges) === 0)
                                {{ $charges->hasPages() ? __('subscriptions.no_outstanding_charges') : __('subscriptions.all_settled') }}
                            @else
                                {{ __('subscriptions.payment_desc') }}
                            @endif
                        </span>
                    </summary>
                    @if ($charges->hasPages())
                        <p class="px-4 pb-3 text-sm text-text-secondary">{{ __('subscriptions.charges_page_help') }} <a href="#charges" class="inline-flex min-h-11 max-w-full items-center wrap-anywhere font-semibold text-primary underline">{{ __('subscriptions.charges_heading') }}</a></p>
                    @elseif(count($outstandingCharges) === 0)
                        <a href="#charges" class="inline-flex min-h-11 items-center px-4 pb-3 text-sm font-semibold text-primary underline">{{ __('subscriptions.charges_heading') }}</a>
                    @endif

                    @if(count($outstandingCharges) > 0)
                        <form method="POST" action="{{ route('platform.companies.subscription.update', [$company->public_id, 'payment']) }}" class="space-y-4 p-4">
                            @csrf
                            <input type="hidden" name="charge_page" value="{{ $charges->currentPage() }}">
                            <input type="hidden" name="charge_page_size" value="{{ $charges->perPage() }}">
                            <input type="hidden" name="request_key" value="{{ $oldFor('payment', 'request_key', $requestKey) }}">
                            <input type="hidden" name="expected_revision" value="{{ $oldFor('payment', 'expected_revision', $subscription->revision) }}">
                            <input type="hidden" name="currency" :value="currency">

                            <div :hidden="review" class="space-y-4">
                                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                    <div class="min-w-0 sm:col-span-2">
                                        <label class="block font-bold text-sm text-text-secondary mb-1.5" for="pay_charge_id">
                                            {{ __('subscriptions.select_charge') }}
                                        </label>
                                    @if($errors->has('charge_id') && $submittedOperation === 'payment')
                                        <p id="pay_charge_id-error" class="mb-1 text-sm text-danger">{{ $errors->first('charge_id') }}</p>
                                    @endif
                                        <select x-ref="charge" id="pay_charge_id"
                                           @if($errors->has('charge_id') && $submittedOperation === 'payment') aria-invalid="true" aria-describedby="pay_charge_id-error" @endif
                                                name="charge_id"
                                                x-model="selectedChargeId"
                                                @change="updateCharge($event.target.value)"
                                                class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20"
                                                required>
                                            @if($selectedChargeId === '')
                                                <option value="" disabled selected>{{ __('subscriptions.select_charge') }}</option>
                                            @endif
                                            @foreach($outstandingCharges as $oc)
                                                <option value="{{ $oc->id }}" dir="ltr" @selected((string) $oc->id === $selectedChargeId)>
                                                    #{{ $oc->id }} ({{ $oc->starts_on }} → {{ $oc->ends_before }}) — {{ __('subscriptions.outstanding_amount') }}: {{ $exactMoney($oc->outstanding) }} {{ $oc->currency }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="min-w-0">
                                        <label class="block font-bold text-sm text-text-secondary mb-1.5" for="pay_amount">
                                            {{ __('subscriptions.payment_amount') }} (<span x-text="currency"></span>)
                                        </label>
                                    @if($errors->has('amount') && $submittedOperation === 'payment')
                                        <p id="pay_amount-error" class="mb-1 text-sm text-danger">{{ $errors->first('amount') }}</p>
                                    @endif
                                        <input id="pay_amount"
                                               inputmode="decimal"
                                           @if($errors->has('amount') && $submittedOperation === 'payment') aria-invalid="true" aria-describedby="pay_amount-error" @endif
                                               name="amount"
                                               type="text"
                                               dir="ltr"
                                               x-model="amount"
                                               pattern="^\d{1,14}(\.\d{1,6})?$"
                                               class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                               required>
                                    </div>

                                    <div class="min-w-0">
                                        <label class="block font-bold text-sm text-text-secondary mb-1.5" for="pay_received_on">
                                            {{ __('subscriptions.received_on') }}
                                        </label>
                                    @if($errors->has('received_on') && $submittedOperation === 'payment')
                                        <p id="pay_received_on-error" class="mb-1 text-sm text-danger">{{ $errors->first('received_on') }}</p>
                                    @endif
                                        <input id="pay_received_on"
                                           @if($errors->has('received_on') && $submittedOperation === 'payment') aria-invalid="true" aria-describedby="pay_received_on-error" @endif
                                               name="received_on"
                                               type="date"
                                               dir="ltr"
                                               max="{{ now()->setTimezone($company->timezone)->toDateString() }}"
                                               value="{{ $oldFor('payment', 'received_on', now()->setTimezone($company->timezone)->toDateString()) }}"
                                               class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm font-mono text-text-primary focus:border-primary focus:ring-primary/20"
                                               required>
                                    </div>

                                    <div class="min-w-0 sm:col-span-2">
                                        <label class="block font-bold text-sm text-text-secondary mb-1.5" for="pay_ref">
                                            {{ __('subscriptions.reference') }}
                                        </label>
                                    @if($errors->has('reference') && $submittedOperation === 'payment')
                                        <p id="pay_ref-error" class="mb-1 text-sm text-danger">{{ $errors->first('reference') }}</p>
                                    @endif
                                        <input id="pay_ref"
                                           @if($errors->has('reference') && $submittedOperation === 'payment') aria-invalid="true" aria-describedby="pay_ref-error" @endif
                                               name="reference"
                                               type="text"
                                               maxlength="255"
                                               placeholder="{{ app()->getLocale() === 'ar' ? 'رقم الإيصال أو الحوالة البنكية...' : 'Bank reference, receipt #...' }}"
                                               value="{{ $oldFor('payment', 'reference') }}"
                                               class="min-h-11 w-full rounded-control border border-border-control bg-surface px-3.5 text-sm text-text-primary focus:border-primary focus:ring-primary/20">
                                    </div>

                                    <div class="min-w-0 sm:col-span-2">
                                        <label class="block font-bold text-sm text-text-secondary mb-1.5" for="pay_notes">
                                            {{ __('subscriptions.notes') }}
                                        </label>
                                        @if($errors->has('notes') && $submittedOperation === 'payment')
                                            <p id="pay_notes-error" class="mb-1 text-sm text-danger">{{ $errors->first('notes') }}</p>
                                        @endif
                                        <textarea id="pay_notes"
                                                  @if($errors->has('notes') && $submittedOperation === 'payment') aria-invalid="true" aria-describedby="pay_notes-error" @endif
                                                  name="notes"
                                                  rows="1"
                                                  maxlength="2000"
                                                  placeholder="{{ app()->getLocale() === 'ar' ? 'ملاحظة إضافية (اختياري)...' : 'Internal receipt note (optional)...' }}"
                                                  class="w-full rounded-control border border-border-control bg-surface p-3 text-sm text-text-primary focus:border-primary focus:ring-primary/20">{{ $oldFor('payment', 'notes') }}</textarea>
                                    </div>
                                </div>

                                <div class="pt-3 border-t border-border flex justify-end">
                                    <button type="button"
                                            class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer"
                                            @keydown.enter.prevent
                                            @keyup.enter.prevent="$el.click()"
                                            @click="if ($el.form.reportValidity()) {
                                                const fields = $el.form.elements;
                                                const charge = charges[fields.charge_id.value];
                                                summary = {
                                                    charge_id: fields.charge_id.value,
                                                    starts_on: charge.starts_on,
                                                    ends_before: charge.ends_before,
                                                    amount: fields.amount.value,
                                                    currency: fields.currency.value,
                                                    received_on: fields.received_on.value,
                                                    reference: fields.reference.value.trim()
                                                };
                                                review = true;
                                            }">
                                        <span>{{ __('subscriptions.review_title') }}</span>
                                        <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                                    </button>
                                </div>
                            </div>

                            <!-- Review Step -->
                            <div :hidden="!review" hidden x-cloak x-ref="reviewPanel" tabindex="-1" role="group" aria-label="{{ __('subscriptions.review_title') }}" class="scroll-mt-20 space-y-4">
                                <div class="space-y-2 border-y border-border py-3 text-sm wrap-anywhere">
                                    <p class="font-bold"><bdi>{{ $companyName }}</bdi> <bdi dir="ltr" class="font-mono text-xs break-all">{{ $company->public_id }}</bdi></p>
                                    <p class="font-bold text-sm text-text-primary">{{ __('subscriptions.payment_title') }}</p>
                                    <p>{{ __('subscriptions.payment_amount') }} <bdi dir="ltr" class="font-mono font-bold tabular-nums" x-text="window.accountingExactMoney(summary.amount) + ' ' + summary.currency"></bdi></p>
                                    <p>{{ __('subscriptions.charge_id') }} <bdi dir="ltr" class="font-mono font-bold tabular-nums" x-text="summary.charge_id"></bdi></p>
                                    <p>
                                        {{ __('subscriptions.period') }}
                                        <bdi dir="ltr" class="font-mono font-bold tabular-nums">
                                            <span x-text="summary.starts_on"></span> → <span x-text="summary.ends_before"></span>
                                        </bdi>
                                    </p>
                                    <p>{{ __('subscriptions.received_on') }} <bdi dir="ltr" class="font-mono font-bold tabular-nums" x-text="summary.received_on"></bdi></p>
                                    <p>{{ __('subscriptions.reference') }} <bdi dir="auto" class="whitespace-pre-wrap font-bold tabular-nums" x-text="summary.reference || '—'"></bdi></p>
                                    <p class="text-text-secondary">{{ __('subscriptions.payment_desc') }}</p>
                                </div>

                                <div class="flex flex-wrap items-center justify-end gap-3 pt-2">
                                    <button type="button"
                                            class="inline-flex min-h-11 items-center justify-center rounded-control border border-border-control bg-surface px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer"
                                            @click="review = false"
                                            @keydown.enter.prevent
                                            @keyup.enter.prevent="$el.click()"
                                            :disabled="saving">
                                        {{ __('subscriptions.review_edit') }}
                                    </button>
                                    <button type="submit"
                                            class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover shadow-panel transition-colors cursor-pointer disabled:opacity-50"
                                            :disabled="saving">
                                        <x-icon name="check" class="w-4 h-4" />
                                        <span>{{ __('subscriptions.record_payment_button') }}</span>
                                    </button>
                                </div>
                            </div>
                        </form>
                    @endif
                </details>
            @endif
        @endif
    </div>

    <!-- Immutable Charges & Receipts History -->
    <div id="charges" class="scroll-mt-20 space-y-3">
        <div>
            <h2 class="text-base sm:text-lg font-bold text-text-primary">{{ __('subscriptions.charges_heading') }}</h2>
            <p class="text-xs sm:text-sm text-text-muted mt-0.5">{{ __('subscriptions.charges_desc') }}</p>
        </div>

        <div class="bg-surface border border-border rounded-card shadow-panel overflow-hidden">
            @if($charges->isEmpty())
                <div class="p-8 text-center text-sm text-text-muted">
                    <x-icon name="receipt" class="w-8 h-8 mx-auto mb-2 text-text-muted/60" />
                    <p>{{ __('subscriptions.no_charges') }}</p>
                </div>
            @else
                <ul class="divide-y divide-border text-sm">
                    @foreach($charges as $charge)
                        <li class="grid gap-3 p-4 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] xl:items-center">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-bold wrap-anywhere"><bdi>{{ $charge->plan }}</bdi></span>
                                    <x-badge :variant="$charge->is_settled ? 'success' : 'warning'">
                                        {{ $charge->is_settled ? __('subscriptions.settled') : __('subscriptions.has_outstanding') }}
                                    </x-badge>
                                </div>
                                <p class="mt-1 flex flex-wrap items-center gap-x-3 text-xs text-text-secondary">
                                    <span>{{ __('subscriptions.charge_id') }} <bdi class="font-mono tabular-nums" dir="ltr">{{ $charge->id }}</bdi></span>
                                    <bdi class="font-mono tabular-nums" dir="ltr">{{ $charge->starts_on }} → {{ $charge->ends_before }}</bdi>
                                </p>
                            </div>
                            <dl class="grid gap-1 sm:grid-cols-3 sm:gap-3">
                                @foreach(['amount' => 'charge_amount', 'paid' => 'paid_amount', 'outstanding' => 'outstanding_amount'] as $field => $label)
                                    <div class="flex flex-wrap justify-between gap-x-2 sm:block">
                                        <dt class="text-text-secondary">{{ __('subscriptions.'.$label) }}</dt>
                                        <dd class="font-mono tabular-nums wrap-anywhere {{ $field === 'outstanding' ? 'font-bold' : '' }}">
                                            <bdi dir="ltr">{{ $exactMoney($charge->$field) }} {{ $charge->currency }}</bdi>
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </li>
                    @endforeach
                </ul>

                <div class="p-4 border-t border-border">
                    <x-table-pagination :paginator="$charges->fragment('charges')" :livewire="false" />
                </div>
            @endif
        </div>
    </div>

    @if($payments->total())
        <section id="receipts" aria-labelledby="receipts-heading" class="scroll-mt-20 space-y-3">
            <h2 id="receipts-heading" class="text-base sm:text-lg font-bold text-text-primary">{{ __('subscriptions.payments_heading') }}</h2>
            <div class="divide-y divide-border bg-surface border border-border rounded-card">
                @foreach($payments as $payment)
                    <div class="min-w-0 wrap-anywhere px-4 py-3 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <strong class="font-mono tabular-nums" dir="ltr">{{ $exactMoney($payment->amount) }} {{ $payment->currency }}</strong>
                            <span>{{ __('subscriptions.charge_id') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $payment->charge_id }}</bdi></span>
                            <bdi class="font-mono tabular-nums text-text-secondary" dir="ltr">{{ $payment->received_on }}</bdi>
                        </div>
                        @if($payment->reference)
                            <p class="text-text-secondary break-words">{{ __('subscriptions.reference') }}: <bdi>{{ $payment->reference }}</bdi></p>
                        @endif
                        @if($payment->notes)
                            <p class="text-text-muted break-words" dir="auto">{{ $payment->notes }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
            {{ $payments->fragment('receipts')->links('platform.pagination', ['label' => __('subscriptions.payments_heading')]) }}
        </section>
    @endif
</div>
@endsection
