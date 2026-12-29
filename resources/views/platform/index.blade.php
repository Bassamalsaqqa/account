@extends('layouts.platform')

@section('breadcrumb')
    <span class="text-border-strong">/</span>
    <span class="text-text-primary font-semibold">{{ __('platform.companies') }}</span>
@endsection

@section('content')
@php
    $directory = array_filter([
        'directory_q' => $search,
        'directory_page' => $companies->currentPage() > 1 ? $companies->currentPage() : null,
        'directory_size' => $companies->perPage() !== \App\Support\TablePageSize::DEFAULT ? $companies->perPage() : null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp
<div class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl sm:text-2xl font-bold text-text-primary">{{ __('platform.companies') }}</h1>
        @if(in_array('company.provision', request()->attributes->get('platform_permissions', []), true))
            <a href="{{ route('platform.companies.create') }}"
               class="inline-flex min-h-11 shell:min-h-9.5 items-center gap-2 rounded-control border border-border-control bg-surface px-3 text-sm font-semibold hover:bg-surface-soft">
                <x-icon name="plus" class="size-4" />
                {{ __('platform.create') }}
            </a>
        @endif
    </div>

    <form role="search" method="GET" action="{{ route('platform.index') }}" class="flex flex-wrap items-end gap-2 rounded-card bg-surface p-3">
        <div class="min-w-0 flex-1 basis-48">
            <x-input-label for="platform-search" class="mb-1" :value="__('platform.search')" />
            <x-text-input type="search" id="platform-search" name="q" dir="auto" maxlength="100" class="w-full" :value="$search"
                          :aria-invalid="$errors->has('q') ? 'true' : null"
                          :aria-describedby="$errors->has('q') ? 'platform-search-error' : null" />
        </div>
        @if(isset($directory['directory_size']))
            <input type="hidden" name="per_page" value="{{ $directory['directory_size'] }}">
        @endif
        <x-primary-button class="max-sm:w-full">
            <x-icon name="search" class="size-4" />
            {{ __('platform.find') }}
        </x-primary-button>
    </form>
    @error('q')
        <x-input-error id="platform-search-error" :messages="$message" />
    @enderror

    <details class="text-sm text-text-secondary">
        <summary class="w-fit cursor-pointer rounded-control py-2 font-semibold hover:text-primary">{{ __('platform.summary_heading') }}</summary>
        <div class="space-y-4 rounded-card bg-surface p-4">
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach($platformSummary as $key => $count)
                    <div>
                        <dt>{{ __('platform.summary_'.$key) }}</dt>
                        <dd class="text-lg font-bold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ $count }}</bdi></dd>
                    </div>
                @endforeach
            </dl>
            @if($billingSummary !== null)
                <h2 class="border-t border-border pt-3 font-semibold">{{ __('subscriptions.summary_title') }}</h2>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach($billingSummary as $state => $count)
                        <div>
                            <dt>{{ __('subscriptions.summary_'.$state) }}</dt>
                            <dd class="text-lg font-bold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ $count }}</bdi></dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>
    </details>

    @if($search !== '')
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <p role="status">{{ __('platform.matches') }} <bdi dir="ltr" class="font-bold tabular-nums">{{ $companies->total() }}</bdi></p>
            <a class="inline-flex min-h-11 lg:min-h-9.5 items-center font-semibold text-primary hover:underline"
               href="{{ route('platform.index', isset($directory['directory_size']) ? ['per_page' => $directory['directory_size']] : []) }}">{{ __('platform.clear_search') }}</a>
        </div>
    @endif

    <ul aria-label="{{ __('platform.companies') }}" class="divide-y divide-border rounded-card bg-surface">
        @forelse($companies as $company)
            @php($name = app()->getLocale() === 'en' ? ($company->name_en ?: $company->name_ar) : $company->name_ar)
            <li>
                <a id="company-{{ $company->public_id }}" href="{{ route('platform.companies.show', ['publicId' => $company->public_id] + $directory) }}"
                   class="group grid scroll-mt-20 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 px-3 py-3 text-sm hover:bg-surface-soft focus-visible:-outline-offset-2 sm:px-4 xl:grid-cols-[minmax(0,2fr)_8rem_minmax(0,2fr)_auto]">
                    <div class="min-w-0">
                        <p class="font-bold text-base text-text-primary wrap-anywhere group-hover:text-primary"><bdi>{{ $name }}</bdi></p>
                        <p class="text-xs text-text-muted"><bdi dir="ltr" class="break-all font-mono">{{ $company->public_id }}</bdi></p>
                    </div>
                    <div class="text-end xl:text-start">
                        <x-badge :variant="$company->status === 'active' ? 'success' : 'neutral'">{{ __('platform.status_'.$company->status) }}</x-badge>
                        <p class="mt-0.5 font-mono text-xs text-text-secondary"><span class="sr-only">{{ __('platform.currency') }}</span> <bdi dir="ltr">{{ $company->base_currency_code }}</bdi></p>
                    </div>
                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs text-text-secondary">
                        <span>{{ __('platform.ai') }} <strong>{{ __('platform.'.($company->ai_enabled ? 'on' : 'off')) }}</strong></span>
                        <div>
                            <span class="sr-only">{{ __('platform.health') }}</span>
                            @include('platform.health', ['checkedAt' => $company->checked_at, 'domains' => $company->domains])
                        </div>
                    </div>
                    <span class="inline-flex items-center justify-end gap-1 font-semibold text-primary group-hover:underline">
                        {{ __('platform.view') }}
                        <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                    </span>
                </a>
            </li>
        @empty
            <li class="p-6 text-center text-sm text-text-secondary">
                @if($companies->total() > 0)
                    <a class="inline-flex min-h-11 items-center font-semibold text-primary underline" href="{{ $companies->url(1) }}">{{ __('platform.first_page') }}</a>
                @else
                    {{ $search === '' ? __('platform.no_companies') : __('platform.empty') }}
                @endif
            </li>
        @endforelse
    </ul>

    <x-table-pagination :paginator="$companies" :livewire="false" />
</div>
@endsection
