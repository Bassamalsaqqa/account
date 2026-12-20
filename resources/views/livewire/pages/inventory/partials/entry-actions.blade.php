<p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
<div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-2 border-t border-border bg-surface p-3 shadow-sm md:static md:shadow-none">
    <a href="{{ $backUrl }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-text-secondary hover:bg-surface-soft font-semibold text-sm">
        {{ __('inventory.cancel') }}
    </a>
    <button type="submit" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
            class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-5 rounded-control bg-primary text-white hover:bg-primary-hover font-bold text-sm shadow-button transition-colors disabled:opacity-50 cursor-pointer">
        <span wire:loading.remove wire:target="save">{{ $saveLabel }}</span>
        <span wire:loading wire:target="save">{{ __('inventory.saving') }}</span>
    </button>
</div>
