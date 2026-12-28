@props(['record', 'label', 'tabs', 'active', 'property' => 'activeTab', 'counts' => []])

<div role="tablist" aria-label="{{ $label }}"
     @keydown="window.handleTablistKeydown?.($event, $el)"
     class="flex flex-wrap items-center gap-1 text-sm font-semibold">
    @foreach ($tabs as $key => $title)
        @continue($title === null)
        <button type="button" role="tab" id="tab-{{ $record }}-{{ $key }}" aria-controls="panel-{{ $record }}"
                aria-selected="{{ $active === $key ? 'true' : 'false' }}" tabindex="{{ $active === $key ? '0' : '-1' }}"
                wire:key="record-tab-{{ $record }}-{{ $key }}" wire:click="$set('{{ $property }}', '{{ $key }}')"
                class="min-h-11 min-w-11 max-w-full flex-none cursor-pointer rounded-control px-3 py-1 text-start wrap-anywhere transition-colors focus-visible:outline-2 focus-visible:outline-primary lg:min-h-9 {{ $active === $key ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
            {{ $title }}
            @isset ($counts[$key])
                <bdi dir="ltr" class="tabular-nums">({{ $counts[$key] }})</bdi>
            @endisset
        </button>
    @endforeach
</div>
