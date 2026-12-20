@props(['activeCount' => 0, 'statusOptions' => [], 'status' => null, 'statusProperty' => 'statusFilter'])
@php($hasSecondaryFilters = trim((string) $slot) !== '')

<section x-data="{ filtersOpen: @js($activeCount > 0) }"
         x-id="['filter-panel']"
         {{ $attributes->class(['flex min-w-0 flex-col gap-3 md:rounded-card md:border md:border-border md:bg-surface md:p-4']) }}>
    <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-2 lg:flex lg:items-center">
        @isset($search)
            <div class="order-1 min-w-0 flex-1">{{ $search }}</div>
        @endisset
        @if($hasSecondaryFilters)
        <button type="button" @click="filtersOpen = !filtersOpen"
                :aria-expanded="filtersOpen.toString()" :aria-controls="$id('filter-panel')"
                class="order-2 lg:order-3 min-h-11 inline-flex shrink-0 items-center justify-center gap-2 rounded-control border border-border-control bg-surface px-3 py-2 text-sm font-semibold text-text-primary active:bg-primary-50 focus-visible:outline-2 focus-visible:outline-primary">
            <x-icon name="settings" class="h-4 w-4" />
            {{ __('refinement_lists.filters') }}
            @if($activeCount > 0)
                <span class="rounded-full bg-primary px-2 py-0.5 text-xs tabular-nums text-white" aria-label="{{ __('refinement_lists.active_filters') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($activeCount) }}</span>
            @endif
        </button>
        @endif
        @if ($statusOptions)
            <div role="group" aria-label="{{ __('refinement_lists.status_filters') }}"
                 class="order-3 col-span-2 flex min-w-0 flex-wrap gap-1 lg:order-2">
                @foreach ($statusOptions as $value => $label)
                    <button type="button" wire:click="$set('{{ $statusProperty }}', '{{ $value }}')"
                            wire:loading.attr="disabled" wire:target="{{ $statusProperty }}"
                            aria-pressed="{{ $status === $value ? 'true' : 'false' }}"
                            class="min-h-11 min-w-11 cursor-pointer rounded-control px-3 text-sm font-semibold lg:min-h-9 {{ $status === $value ? 'bg-primary text-white' : 'text-text-secondary hover:bg-surface-soft' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        @endif
        @isset($statuses)
            <div class="order-3 lg:order-2 col-span-2 flex min-w-0 items-center gap-2 overflow-x-auto" aria-label="{{ __('refinement_lists.status_filters') }}">{{ $statuses }}</div>
        @endisset
    </div>
    @if($hasSecondaryFilters)
    <div x-cloak x-show="filtersOpen" :id="$id('filter-panel')" class="grid grid-cols-1 gap-3 border-t border-border pt-3 md:grid-cols-2 lg:grid-cols-3 [&_input]:text-base [&_select]:text-base md:[&_input]:text-sm md:[&_select]:text-sm">
        {{ $slot }}
    </div>
    @endif
</section>
