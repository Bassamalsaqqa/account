@props(['record', 'label', 'tabs', 'active', 'property' => 'activeTab', 'counts' => []])

<div role="tablist" aria-label="{{ $label }}"
     @keydown="window.handleTablistKeydown?.($event, $el)"
     class="flex flex-wrap items-center gap-x-1 gap-y-1 border-b border-border text-sm font-semibold">
    @foreach ($tabs as $key => $title)
        @continue($title === null)
        <button type="button" role="tab" id="tab-{{ $record }}-{{ $key }}" aria-controls="panel-{{ $record }}"
                aria-selected="{{ $active === $key ? 'true' : 'false' }}" tabindex="{{ $active === $key ? '0' : '-1' }}"
                wire:key="record-tab-{{ $record }}-{{ $key }}" wire:click="$set('{{ $property }}', '{{ $key }}')"
                class="min-h-11 min-w-11 max-w-full flex-none cursor-pointer border-b-2 px-2 py-1 text-start wrap-anywhere transition-colors focus-visible:outline-2 focus-visible:outline-primary lg:min-h-9 {{ $active === $key ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">
            {{ $title }}
            @isset ($counts[$key])
                <bdi dir="ltr" class="tabular-nums">({{ $counts[$key] }})</bdi>
            @endisset
        </button>
    @endforeach
</div>
