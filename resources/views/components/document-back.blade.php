@props(['href', 'editing', 'preview' => false])

<div wire:key="document-back-{{ $editing ? 'saved' : 'new' }}-{{ $preview ? 'preview' : 'edit' }}-{{ md5($href) }}"
     x-data="{ reviewExit: false }" class="shrink-0">
    <a id="document-back" href="{{ $href }}"
       @if ($preview)
           wire:click.prevent="cancelPreview"
       @else
           @click="if (!$event.defaultPrevented && !$event.ctrlKey && !$event.metaKey && !$event.shiftKey && !$event.altKey && $event.button === 0) {
               if (saving || documentBusy) {
                   $event.preventDefault();
               } else if (window.hasUnresolvedDocumentOperations($wire.$el)) {
                   $event.preventDefault();
                   $wire.$el.querySelector('[data-operation-review]')?.focus();
               } else if (typeof retryAction !== 'undefined' && retryAction) {
                   $event.preventDefault();
                   showPurchaseRecovery();
               } else if (!canEdit()) {
                   $event.preventDefault();
               } else if (edited) {
                   $event.preventDefault();
                   reviewExit = true;
               }
           }"
       @endif
       class="min-h-11 lg:min-h-9.5 inline-flex items-center px-3 rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
        {{ __('sales.back') }}
    </a>

    <template x-if="reviewExit">
        <x-dialog-shell :title="__($editing ? 'workflow.discard_changes_title' : 'workflow.discard_draft_title')"
                        data-draft-exit title-id="discard-title" aria-describedby="discard-impact" x-on:close.stop="reviewExit = false">
            <p id="discard-impact">{{ __($editing ? 'workflow.discard_changes_impact' : 'workflow.discard_draft_impact') }}</p>
            <x-slot:footer>
                <button type="button" x-ref="firstInput" @click="dismiss()" class="rounded-control bg-surface py-2 font-semibold hover:bg-surface-soft">
                    {{ __('workflow.cancel') }}
                </button>
                {{-- Leaving discards only unsaved edits. It never deletes a stored document. --}}
                <a href="{{ $href }}" data-discard-edits
                   @click="if ($event.ctrlKey || $event.metaKey || $event.shiftKey || $event.altKey || $event.button !== 0 || saving || window.hasUnresolvedDocumentOperations($wire.$el)) {
                       $event.preventDefault();
                   } else {
                       discardOnce = true;
                       setTimeout(() => discardOnce = false, 0);
                   }"
                   class="inline-flex items-center justify-center gap-2 rounded-control bg-danger py-2 font-semibold text-white hover:bg-danger-hover">
                    <x-icon name="trash" class="size-5 shrink-0" />
                    {{ __($editing ? 'workflow.discard_changes' : 'workflow.discard_draft') }}
                </a>
            </x-slot:footer>
        </x-dialog-shell>
    </template>
</div>
