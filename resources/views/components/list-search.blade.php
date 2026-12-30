@props(['id', 'label'])

<label for="{{ $id }}" class="block font-semibold text-text-primary">{{ $label }}</label>
<div x-data="{ filled: false }" x-effect="filled = !!$wire.search" @input="filled = !!$refs.query.value" class="scanner-field field-actions flex min-w-0 items-center rounded-control"
     @click.self="$refs.query.focus()">
    <x-icon name="search" wire:loading.remove wire:target="search" class="pointer-events-none ms-3 size-5 shrink-0" aria-hidden="true" />
    <span wire:loading wire:target="search" role="status" class="pointer-events-none ms-3 size-5 shrink-0">
        <x-icon name="clock" class="size-5" aria-hidden="true" />
        <span class="sr-only">{{ __('search.loading') }}</span>
    </span>
    <x-text-input id="{{ $id }}" type="search" dir="auto" x-ref="query"
                  wire:model.live.debounce.300ms="search"
                  class="min-w-0 flex-1 px-2! [&::-webkit-search-cancel-button]:hidden" {{ $attributes }} />
    <button type="button" x-cloak x-show="filled"
            aria-label="{{ __('search.clear_search') }}" title="{{ __('search.clear_search') }}"
            @click="$refs.query.value = ''; $refs.query.dispatchEvent(new Event('input', { bubbles: true })); $refs.query.focus()"
            class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-control">
        <x-icon name="close" class="size-5" aria-hidden="true" />
    </button>
    {{ $slot }}
</div>
