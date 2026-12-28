@extends('layouts.platform')

@php
    $permissions = request()->attributes->get('platform_permissions', []);
    $companyName = app()->getLocale() === 'en' ? ($company->name_en ?: $company->name_ar) : $company->name_ar;
    $supportError = $errors->hasAny(['owner_review', 'reason', 'current_password']);
@endphp

@section('breadcrumb')
    <span class="text-border-strong">/</span>
    <a href="{{ $directoryUrl }}" class="hover:text-primary text-text-secondary font-semibold">{{ __('platform.companies') }}</a>
    <span class="text-border-strong">/</span>
    <span class="text-text-primary font-semibold truncate max-w-xs"><bdi>{{ $companyName }}</bdi></span>
@endsection

@section('content')
<div class="space-y-4">
    <a href="{{ $directoryUrl }}" class="inline-flex min-h-11 lg:min-h-9.5 items-center gap-1.5 text-sm font-semibold text-text-secondary hover:text-primary">
        <x-icon name="chevron" class="size-4 rtl:rotate-180" />
        {{ __('platform.back') }}
    </a>

    <section class="rounded-card border border-border bg-surface p-4 sm:p-5" aria-labelledby="company-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 id="company-title" class="wrap-anywhere text-xl sm:text-2xl font-bold"><bdi>{{ $companyName }}</bdi></h1>
                    <x-badge :variant="$company->status === 'active' ? 'success' : 'neutral'">{{ __('platform.status_'.$company->status) }}</x-badge>
                </div>
                <bdi dir="ltr" class="font-mono text-xs text-text-secondary break-all">{{ $company->public_id }}</bdi>
            </div>
            @if(in_array('subscription.manage', $permissions, true))
                <a href="{{ route('platform.companies.subscription.show', $company->public_id) }}"
                   class="inline-flex min-h-11 lg:min-h-9.5 w-full sm:w-auto items-center justify-center gap-2 rounded-control bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-hover">
                    {{ __('subscriptions.manage') }}
                    <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                </a>
            @endif
        </div>

        <dl class="mt-4 grid grid-cols-2 gap-3 border-t border-border pt-4 text-sm sm:grid-cols-4 xl:grid-cols-6">
            <div>
                <dt class="text-text-secondary">{{ __('platform.currency') }}</dt>
                <dd class="font-mono font-semibold"><bdi dir="ltr">{{ $company->base_currency_code }}</bdi></dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('platform.locale') }}</dt>
                <dd class="font-semibold">{{ __('platform.language_'.$company->default_locale) }}</dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('platform.timezone') }}</dt>
                <dd class="wrap-anywhere font-semibold"><bdi dir="ltr">{{ $company->timezone }}</bdi></dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('platform.ai') }}</dt>
                <dd class="font-semibold">{{ __('platform.'.($aiEnabled ? 'on' : 'off')) }}</dd>
            </div>
            <div class="col-span-2 sm:col-span-4 xl:col-span-2">
                <dt class="mb-1 text-text-secondary">{{ __('platform.health') }}</dt>
                <dd>
                    @include('platform.health', ['checkedAt' => $health?->checked_at, 'domains' => $health?->domains])
                    <p class="mt-1 text-xs text-text-muted">{{ __('platform.health_help') }}</p>
                </dd>
            </div>
        </dl>
    </section>

    @if(in_array('company.impersonate', $permissions, true))
        @if($company->status !== 'active')
            <p class="text-sm text-text-secondary">{{ __('support.inactive') }}</p>
        @elseif(!$companyOwner)
            <section class="rounded-card border border-border bg-surface p-4 text-sm" aria-labelledby="support-title">
                <h2 id="support-title" class="text-base font-bold">{{ __('support.title') }}</h2>
                <p class="mt-1 font-semibold text-warning">{{ __('platform.impersonate_owner_missing') }}</p>
                <p>{{ __('support.owner_unavailable') }}</p>
            </section>
        @else
            <details class="rounded-card border border-border bg-surface" @if($supportError) open @endif>
                <summary class="cursor-pointer rounded-card px-4 py-3 font-bold hover:bg-surface-soft">
                    {{ __('support.title') }}
                </summary>
                <form method="POST" action="{{ route('platform.support.start', $company->public_id) }}"
                      class="grid gap-4 border-t border-border p-4 text-sm sm:grid-cols-2" aria-describedby="support-warning">
                    @csrf
                    <input type="hidden" name="owner_review" value="{{ \App\Application\Platform\SupportViewSession::ownerReview(request(), $company->id, $companyOwner->id) }}">
                    @error('owner_review')
                        <p role="alert" tabindex="-1" autofocus class="sm:col-span-2 scroll-mt-20 font-semibold text-danger">{{ $message }}</p>
                    @enderror
                    <div class="min-w-0">
                        <p class="text-text-secondary">{{ __('platform.name') }}</p>
                        <p class="font-bold wrap-anywhere"><bdi>{{ $companyName }}</bdi></p>
                        <bdi class="font-mono text-xs text-text-secondary break-all" dir="ltr">{{ $company->public_id }}</bdi>
                    </div>
                    <div class="min-w-0">
                        <p class="text-text-secondary">{{ __('platform.impersonate_target') }}</p>
                        <p class="font-bold wrap-anywhere"><bdi>{{ $companyOwner->name }}</bdi> <bdi class="font-mono text-xs" dir="ltr">#{{ $companyOwner->id }}</bdi></p>
                        <p class="text-xs text-text-secondary">{{ __('platform.impersonate_owner_available') }}</p>
                    </div>
                    <p id="support-warning" class="sm:col-span-2 max-w-prose leading-relaxed font-semibold text-warning">{{ __('support.help') }}</p>
                    <div class="min-w-0">
                        <x-input-label for="support-reason" :value="__('support.reason')" class="mb-1.5" />
                        <x-text-input id="support-reason" name="reason" required minlength="5" maxlength="200" dir="auto"
                                      :value="$supportError && is_string(old('reason')) ? old('reason') : ''"
                                      :aria-invalid="$errors->has('reason') ? 'true' : null"
                                      :aria-describedby="$errors->has('reason') ? 'support-reason-help support-reason-error' : 'support-reason-help'"
                                      :autofocus="$errors->has('reason')" class="w-full scroll-mt-20" />
                        <x-input-error id="support-reason-error" :messages="$errors->get('reason')" />
                        <p id="support-reason-help" class="mt-1 text-xs leading-relaxed text-text-muted">{{ __('support.reason_help') }}</p>
                    </div>
                    <div class="min-w-0">
                        <x-input-label for="support-password" :value="__('support.password')" class="mb-1.5" />
                        <x-password-input id="support-password" name="current_password" required autocomplete="current-password"
                                          :aria-invalid="$errors->has('current_password') ? 'true' : null"
                                          :aria-describedby="$errors->has('current_password') ? 'support-password-error' : null"
                                          :autofocus="$errors->has('current_password') && !$errors->has('reason')" class="scroll-mt-20" />
                        <x-input-error id="support-password-error" :messages="$errors->get('current_password')" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-secondary-button type="submit" aria-describedby="support-warning">
                            <x-icon name="shield" class="size-4" />
                            {{ __('support.start') }}
                        </x-secondary-button>
                    </div>
                </form>
            </details>
        @endif
    @endif

    <section aria-labelledby="members-title" class="space-y-3">
        <div>
            <h2 id="members-title" class="text-lg font-bold">{{ __('platform.members') }} <bdi dir="ltr" class="text-sm text-text-secondary tabular-nums">{{ $members->total() }}</bdi></h2>
            <p class="text-sm text-text-secondary">{{ __('platform.member_help') }}</p>
        </div>
        <ul class="divide-y divide-border rounded-card border border-border bg-surface text-sm">
            @forelse($members as $member)
                <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div class="min-w-0 wrap-anywhere">
                        <p class="font-bold"><bdi>{{ $member->name }}</bdi></p>
                        @if(!$member->is_owner || $member->role_names !== __('platform.owner'))
                            <p class="text-text-secondary"><bdi>{{ $member->role_names ?: '—' }}</bdi></p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="font-semibold">{{ __('platform.'.($member->is_owner ? 'owner' : 'member')) }}</span>
                        <x-badge :variant="$member->status === 'active' ? 'success' : 'neutral'">{{ __('platform.member_'.$member->status) }}</x-badge>
                    </div>
                </li>
            @empty
                <li class="p-4 text-center text-text-secondary">{{ __('platform.no_members') }}</li>
            @endforelse
        </ul>
        <x-table-pagination :paginator="$members" :livewire="false" />
    </section>
</div>
@endsection
