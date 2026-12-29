@props(['id', 'warehouse', 'currency', 'required'])
<div class="trade-defaults" x-data="{ editing: false }">
    @unless ($required)
        <button type="button" class="trade-defaults-toggle" aria-controls="{{ $id }}"
                :aria-expanded="editing" @click="editing = !editing">
            <x-icon name="box" class="size-5 shrink-0" />
            {{-- During a Livewire morph the select ref may not have mounted yet. Keep the rendered name until it does. --}}
            <bdi class="wrap-anywhere" x-text="$wire.warehouse_id ? ($refs.location?.selectedOptions[0]?.textContent.trim() ?? $el.textContent) : ''">{{ $warehouse->displayName() }}</bdi>
            <bdi dir="ltr">{{ $currency }}</bdi>
            <span class="ms-auto font-semibold text-primary">{{ __('workflow.edit') }}</span>
        </button>
    @endunless
    <div id="{{ $id }}" @unless ($required) x-show="editing" x-cloak @endunless>
        {{ $slot }}
    </div>
</div>
