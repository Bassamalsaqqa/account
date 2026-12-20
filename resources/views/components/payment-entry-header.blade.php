@props(['title', 'backHref', 'backLabel', 'sourceNumber' => null])

<header class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
    <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-text-primary wrap-anywhere">{{ $title }}</h1>
    <a href="{{ $backHref }}"
       class="min-h-11 lg:min-h-9.5 min-w-0 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft text-sm font-semibold transition-colors">
        <x-icon name="arrow-right" class="w-4 h-4 shrink-0 rtl:rotate-0 ltr:rotate-180 text-primary" />
        <span class="wrap-anywhere">{{ $backLabel }}@if (filled($sourceNumber)): <bdi dir="ltr" class="tabular-nums">{{ $sourceNumber }}</bdi>@endif</span>
    </a>
</header>
