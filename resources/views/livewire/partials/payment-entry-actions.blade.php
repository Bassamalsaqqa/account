<p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
<div class="flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface pt-3">
    @if ($isModal)
        <button type="button" @click="$dispatch('dialog-close')" class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer">{{ __('workflow.close') }}</button>
    @else
        <a href="{{ route($cancelRoute) }}"
           class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors">
            {{ $cancelLabel }}
        </a>
    @endif
    <button type="submit" :disabled="saving || window.isDocumentBlocked($wire)"
            class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors shadow-sm cursor-pointer" wire:loading.attr="disabled" wire:target="save">
        {{ $submitLabel }}
    </button>
</div>
