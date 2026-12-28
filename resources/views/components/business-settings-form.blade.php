@props(['action', 'editable'])

@if ($editable)
    <form wire:submit="{{ $action }}" class="space-y-4">
        {{ $slot }}
        <div class="flex justify-end border-t border-border pt-3">
            <x-primary-button wire:loading.attr="disabled" wire:target="{{ $action }}">
                <span wire:loading.remove wire:target="{{ $action }}">{{ __('settings.save_changes') }}</span>
                <span wire:loading wire:target="{{ $action }}">{{ __('settings.saving') }}</span>
            </x-primary-button>
        </div>
    </form>
@else
    <fieldset disabled class="min-w-0 space-y-4">
        <legend class="mb-3 text-sm font-semibold text-text-secondary">{{ __('settings.view_only') }}</legend>
        {{ $slot }}
    </fieldset>
@endif
