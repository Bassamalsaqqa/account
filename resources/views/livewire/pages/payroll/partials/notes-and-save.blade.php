<div>
    <label for="{{ $prefix }}-notes" class="mb-1 block text-sm font-semibold">{{ __('payroll.notes') }}</label>
    <x-textarea-input id="{{ $prefix }}-notes" wire:model="notes" rows="2" class="w-full"
        :aria-invalid="$errors->has('notes') ? 'true' : 'false'"
        :aria-describedby="$errors->has('notes') ? $prefix.'-notes-error' : null" />
    @error('notes') <span id="{{ $prefix }}-notes-error" role="alert" class="text-sm text-danger">{{ $message }}</span> @enderror
</div>
<div data-mobile-actions class="mobile-form-actions sticky z-20 flex justify-end border-t border-border bg-surface py-3 lg:static">
    <x-primary-button x-bind:disabled="calculation !== 'ready'" wire:loading.attr="disabled" wire:target="save" class="min-h-11 w-full sm:w-auto">
        <span wire:loading.remove wire:target="save">{{ $submitLabel }}</span>
        <span wire:loading wire:target="save" role="status">{{ __('payroll.saving') }}</span>
    </x-primary-button>
</div>
