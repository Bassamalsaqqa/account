@props(['href', 'number'])

<a href="{{ $href }}" class="money-list-row block min-h-11 px-4 py-2.5 hover:bg-surface-soft active:bg-primary-50 transition-colors">
    <div class="merchant-row">
        <div class="min-w-0">
            <div class="merchant-row-title flex flex-wrap items-center gap-x-2 gap-y-0.5">
                <bdi dir="ltr" class="font-mono tabular-nums font-bold text-primary">{{ $number }}</bdi>
                {{ $status }}
            </div>
            <div class="mt-0.5 text-xs text-text-secondary">{{ $subtitle }}</div>
        </div>
        <div class="merchant-row-end text-end">
            <div class="min-w-0 font-bold tabular-nums text-text-primary">{{ $amount }}</div>
            <span class="text-sm text-primary font-semibold">{{ __('refinement_lists.open') }}</span>
        </div>
    </div>
</a>
