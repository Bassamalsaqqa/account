<div class="relative min-w-0" x-data>
    <label class="sr-only" for="{{ $searchId }}">{{ $hint }}</label>
    <x-icon name="search" class="pointer-events-none absolute start-3 top-1/2 size-5 -translate-y-1/2 text-text-muted" />
    <x-text-input id="{{ $searchId }}" type="text" inputmode="search" enterkeyhint="search" autocomplete="off"
        maxlength="120" class="w-full scroll-mt-24 ps-10! pe-12!" wire:model.live.debounce.250ms="{{ $field }}"
        x-ref="search" x-on:keydown.enter.prevent
        x-on:keydown.escape.prevent="$wire.$set('{{ $field }}', '')"
        :placeholder="$hint" />
    <button type="button" x-cloak x-show="$wire.{{ $field }} !== ''"
            x-on:click="$wire.$set('{{ $field }}', ''); $refs.search.focus()"
            class="absolute inset-y-0 end-0 inline-flex min-w-11 cursor-pointer items-center justify-center rounded-control text-text-secondary hover:text-primary"
            aria-label="{{ __('catalog_workflow.clear') }}">
        <x-icon name="close" />
    </button>
    <span role="status" class="sr-only" wire:loading.delay wire:target="{{ $field }}">{{ __('catalog_workflow.searching') }}</span>
</div>
