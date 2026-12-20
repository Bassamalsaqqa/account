@php
    $inputId = $controlId ?? 'money-'.str_replace('.', '-', $field);
    $invalid = $errors->has($field);
@endphp
<div class="min-w-0 space-y-1 text-sm">
    <label for="{{ $inputId }}" class="block font-semibold">
        {{ $label }}
        @if (isset($unit)) <bdi dir="ltr" class="font-mono tabular-nums">{{ $unit }}</bdi> @endif
    </label>
    <x-text-input :id="$inputId" wire:model="{{ $field }}" :type="$type ?? 'text'"
        :inputmode="($decimal ?? false) ? 'decimal' : null" :dir="($decimal ?? false) || ($type ?? '') === 'date' || $field === 'number' ? 'ltr' : 'auto'"
        :maxlength="$limit ?? null" :required="$required ?? true"
        :aria-invalid="$invalid ? 'true' : null" :aria-describedby="$invalid ? $inputId.'-error' : null"
        class="w-full min-w-0 {{ ($decimal ?? false) || ($type ?? '') === 'date' || $field === 'number' ? 'font-mono tabular-nums' : '' }}" />
    <x-input-error :id="$inputId.'-error'" :messages="$errors->get($field)" />
</div>
