@props(['activeCount' => 0, 'statusOptions' => [], 'status' => null, 'statusProperty' => 'statusFilter', 'resetFocus' => null, 'filterTargets' => null])
@php($hasSecondaryFilters = trim((string) $slot) !== '')

{{-- Only use the initial count on mount. Clearing the last filter must not hide the control in use. --}}
<section x-data="{ filtersOpen: $el.dataset.initialFilters === '1' }"
         data-initial-filters="{{ $activeCount > 0 ? '1' : '0' }}"
         x-id="['filter-panel']"
         {{ $attributes->class(['flex min-w-0 flex-col gap-3 rounded-card bg-surface p-3 sm:p-4']) }}>
    <div class="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-2 lg:flex lg:flex-wrap">
        @isset($search)
            <div class="order-1 min-w-0 max-[28rem]:col-span-2 lg:flex-[1_1_14rem]">{{ $search }}</div>
        @endisset
        @if($hasSecondaryFilters)
        <button type="button" @click="filtersOpen = !filtersOpen"
                :aria-expanded="filtersOpen.toString()" :aria-controls="$id('filter-panel')"
                class="order-2 min-h-12 justify-self-start lg:order-3 inline-flex shrink-0 items-center justify-center gap-2 rounded-control border border-border-control bg-surface px-3 py-2 text-sm font-semibold text-text-primary active:bg-primary-50 focus-visible:outline-2 focus-visible:outline-primary">
            <x-icon name="filter" class="size-4.5" aria-hidden="true" />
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
            <div class="order-3 lg:order-2 col-span-2 flex min-w-0 flex-wrap items-center gap-2" aria-label="{{ __('refinement_lists.status_filters') }}">{{ $statuses }}</div>
        @endisset
        @if ($resetFocus)
            <button type="button" wire:click="resetFilters" wire:loading.attr="disabled"
                    wire:target="resetFilters,{{ $filterTargets }}"
                    @click="document.getElementById(@js($resetFocus))?.focus()"
                    class="touch-action order-4 justify-self-start text-sm font-semibold text-primary hover:underline">
                {{ __('stock_workflow.reset') }}
            </button>
        @elseif (isset($reset))
            <div class="order-4 col-span-2">{{ $reset }}</div>
        @endif
    </div>
    @if($hasSecondaryFilters)
    <div x-cloak x-show="filtersOpen" :id="$id('filter-panel')" class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3 [&_input]:text-base [&_select]:text-base md:[&_input]:text-sm md:[&_select]:text-sm">
        {{ $slot }}
    </div>
    @endif
    @if ($filterTargets)
        <p wire:loading.delay wire:target="resetFilters,{{ $filterTargets }}" role="status" class="text-sm text-text-secondary">{{ __('refinement.working') }}</p>
    @endif
</section>
