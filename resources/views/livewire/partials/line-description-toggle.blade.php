@props([
    'rowKey',
    'index',
    'inputId',
    'wireKey',
    'errorKey',
    'autoOpen' => false,
])
<details wire:key="{{ $wireKey }}-wrap-{{ $rowKey }}"
         class="entry-line-details w-full basis-full"
         @if ($autoOpen) open @endif
         x-data="{ open: @js((bool) $autoOpen) }"
         x-effect="if (@js((bool) $autoOpen)) open = true"
         :open="open"
         @toggle="open = $el.open">
    <summary class="inline-flex items-center gap-1 py-0.5">
        <span>+ {{ __('sales.description') }}</span>
    </summary>
    <input wire:key="{{ $wireKey }}-{{ $rowKey }}"
           id="{{ $inputId }}"
           aria-label="{{ __('sales.description') }} {{ $index + 1 }}"
           @error($errorKey) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @enderror
           type="text"
           wire:model="lines.{{ $index }}.item_description"
           placeholder="{{ __('sales.description') }}..."
           required
           class="mt-1 w-full min-h-11 lg:min-h-9 px-2 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary"
           :disabled="documentBusy || saving"/>
</details>
@error($errorKey) <span id="{{ $inputId }}-error" role="alert" class="text-danger text-xs block">{{ $message }}</span> @enderror
