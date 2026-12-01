<div>
    <label for="{{ $field['id'] }}" class="block text-sm font-bold text-text-primary mb-1">
        {{ $field['label'] }}
    </label>
    <input
        @if (! empty($isFirstInput)) x-ref="firstInput" @endif
        id="{{ $field['id'] }}"
        type="text"
        wire:model="{{ $field['property'] }}"
        @if (! empty($maxlength)) maxlength="{{ $maxlength }}" @endif
        @if (! empty($field['dir'])) dir="{{ $field['dir'] }}" @endif
        @error($field['property']) aria-invalid="true" aria-describedby="{{ $field['errorId'] }}" @enderror
        @if (! empty($disabledExpr)) :disabled="{{ $disabledExpr }}" @endif
        class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
    />
    @error($field['property']) <span id="{{ $field['errorId'] }}" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
</div>
