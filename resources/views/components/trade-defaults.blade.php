@props(['id', 'warehouse', 'currency', 'required'])
<div class="trade-defaults" x-data="{ editing: false }">
    @unless ($required)
        <button type="button" class="trade-defaults-toggle" aria-controls="{{ $id }}"
                :aria-expanded="editing" @click="editing = !editing">
            <x-icon name="box" class="size-5 shrink-0" />
            {{-- The select may still point to the placeholder while Livewire mounts a saved draft. --}}
            <bdi class="wrap-anywhere" data-warehouse="{{ $warehouse->id }}" data-label="{{ $warehouse->displayName() }}"
                 x-text="$wire.warehouse_id ? (Array.from($refs.location?.options ?? []).find(option => option.value === String($wire.warehouse_id))?.textContent.trim()
                     ?? ($el.dataset.warehouse === String($wire.warehouse_id) ? $el.dataset.label : '')) : ''">{{ $warehouse->displayName() }}</bdi>
            <bdi dir="ltr">{{ $currency }}</bdi>
            <span class="ms-auto font-semibold text-primary">{{ __('workflow.edit') }}</span>
        </button>
    @endunless
    <div id="{{ $id }}" @unless ($required) x-show="editing" x-cloak @endunless>
        {{ $slot }}
    </div>
</div>
