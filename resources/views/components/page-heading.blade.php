@props(['title', 'icon' => null, 'count' => null, 'createHref' => null, 'createLabel' => null])

<header {{ $attributes->class([
    'workspace-heading flex min-w-0 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between',
    'flex-col gap-3' => $count === null,
    'flex-wrap items-center justify-between gap-2' => $count !== null,
]) }}>
    <div class="min-w-0 space-y-1">
        <h1 class="text-xl sm:text-2xl font-bold leading-normal text-text-primary min-w-0 wrap-anywhere">
            {{ $title }}
            @if ($count !== null)
                <bdi dir="ltr" class="align-middle text-sm font-medium tabular-nums text-text-secondary">({{ $count }})</bdi>
            @endif
        </h1>
        @isset($description)
            <div class="text-sm text-text-secondary">{{ $description }}</div>
        @endisset
    </div>
    @if ($createHref)
        <a href="{{ $createHref }}" aria-label="{{ $createLabel }}" title="{{ $createLabel }}"
           class="touch-action max-w-full gap-1.5 rounded-control bg-primary font-bold text-white hover:bg-primary-hover">
            <x-icon name="plus" class="size-5 shrink-0" aria-hidden="true" />
            <span class="wrap-anywhere">{{ $createLabel }}</span>
        </a>
    @endif
    @if (trim((string) $slot) !== '')
        <div class="flex min-w-0 max-w-full flex-wrap items-center gap-2">{{ $slot }}</div>
    @endif
</header>
