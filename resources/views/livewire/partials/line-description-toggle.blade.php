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
         data-entry-disclosure data-auto-open="{{ $autoOpen ? '1' : '0' }}"
         @if ($autoOpen) open @endif>
    <summary class="inline-flex items-center gap-1 py-0.5">
        <x-icon name="edit" class="hidden size-5" />
        <span>+ {{ __('sales.description') }}</span>
    </summary>
    <input wire:key="{{ $wireKey }}-{{ $rowKey }}"
           id="{{ $inputId }}"
           aria-label="{{ __('sales.description') }} {{ $index + 1 }}"
           @error($errorKey) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @enderror
           type="text"
           wire:model="lines.{{ $index }}.item_description"
           placeholder="{{ __('sales.description') }}..."
           class="mt-1 w-full min-h-11 lg:min-h-9 px-2 rounded-control bg-canvas text-base lg:text-sm text-text-primary"
           :disabled="documentBusy || saving"/>
</details>
@error($errorKey) <span id="{{ $inputId }}-error" role="alert" class="text-danger text-xs block">{{ $message }}</span> @enderror
