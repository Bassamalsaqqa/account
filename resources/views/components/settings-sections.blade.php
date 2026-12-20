@props(['groupedSections', 'activeSection'])

<nav class="divide-y divide-border text-sm" aria-label="{{ __('settings.sections') }}">
    @foreach ($groupedSections as $group)
        @php
            $items = $group['items'];
            $current = in_array($activeSection, array_column($items, 'key'), true);
        @endphp
        <details class="group/task py-1" data-entry-disclosure data-auto-open="{{ $current ? '1' : '0' }}"
                 @if ($current || count($items) === 1) open @endif>
            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-control px-2 py-1.5 hover:bg-surface-soft active:bg-primary-50 lg:pointer-fine:min-h-9 [&::-webkit-details-marker]:hidden">
                <span class="min-w-0 flex-1 wrap-anywhere">
                    <span class="block font-bold text-text-primary">{{ $group['label'] }}</span>
                    <span class="block text-xs leading-normal text-text-secondary group-open/task:hidden">{{ implode(' · ', array_column($items, 'label')) }}</span>
                </span>
                <x-icon name="chevron-down" aria-hidden="true" class="size-4.5 shrink-0 text-text-secondary group-open/task:rotate-180" />
            </summary>
            @foreach ($items as $sec)
                @php($isActive = $activeSection === $sec['key'])
                <a href="{{ $sec['url'] }}"
                   wire:navigate
                   @if ($isActive) aria-current="page" @endif
                   @class([
                       'flex min-h-11 items-center gap-2 rounded-control border-s-[3px] px-2 py-1.5 text-start active:bg-primary-100 lg:pointer-fine:min-h-9.5',
                       'border-primary bg-primary-50 font-bold text-primary' => $isActive,
                       'border-transparent font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary' => ! $isActive,
                   ])>
                    <x-icon :name="$sec['icon']" aria-hidden="true" class="size-4.5 shrink-0" />
                    <span class="min-w-0 wrap-anywhere leading-normal">{{ $sec['label'] }}</span>
                </a>
            @endforeach
        </details>
    @endforeach
</nav>
