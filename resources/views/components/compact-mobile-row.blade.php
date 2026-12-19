@props([
    'rowId' => null,
    'hasDetails' => true,
])

<div
    data-row-surface
    x-data="{ expanded: false }"
    x-id="['mobile-row-details']"
    {{ $attributes->merge(['class' => 'compact-mobile-row px-3 py-2.5 transition-colors']) }}
>
    <div class="merchant-row">
        <div class="min-w-0 space-y-0.5">
            <div class="merchant-row-title flex flex-wrap items-center gap-x-2 gap-y-0.5">
                {{ $primary }}
            </div>
            @isset($subtitle)
                <div class="text-xs text-text-secondary">
                    {{ $subtitle }}
                </div>
            @endisset
        </div>

        <div class="merchant-row-end">
            @isset($trailing)
                <div class="min-w-0 text-end">
                    {{ $trailing }}
                </div>
            @endisset

            @if ($hasDetails && isset($details))
                @if ($rowId)
                    <x-row-details-toggle labelled :details-id="$rowId" />
                @else
                    <x-row-details-toggle labelled ::aria-controls="$id('mobile-row-details')" />
                @endif
            @endif
        </div>
    </div>

    @if ($hasDetails && isset($details))
        <div
            @if ($rowId) id="{{ $rowId }}" @else :id="$id('mobile-row-details')" @endif
            x-show="expanded"
            x-cloak
            class="mt-2.5 pt-2.5 border-t border-border/80 space-y-2.5 text-xs"
        >
            {{ $details }}
        </div>
    @endif
</div>
