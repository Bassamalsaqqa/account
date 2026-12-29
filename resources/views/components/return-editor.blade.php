@props(['editing', 'title', 'backUrl', 'backLabel'])

<div data-entry-form class="max-w-4xl mx-auto space-y-4 pb-28 md:pb-6" x-data="{
        saving: false, documentBusy: false, operationFailed: false,
        edited: false, discardOnce: false, stopListening: null,
        init() {
            this.stopListening = $wire.$interceptMessage(({ onSuccess }) => {
                onSuccess(({ payload }) => {
                    if (payload.effects?.redirect) this.edited = false;
                });
            });
        },
        destroy() { this.stopListening?.(); },
        canEdit() {
            return !this.saving && !this.documentBusy && !window.isDocumentBlocked($wire);
        },
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = true; })
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" x-init="$nextTick(() => {
        if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches && !location.hash && !$el.querySelector('[aria-invalid=true]')) {
            const target = $el.querySelector('[data-touch-stepper] input:not([disabled])') || $el.querySelector('select:not([disabled])');
            target?.focus({ preventScroll: true });
        }
    })"
    @if ($editing) data-saved-return @endif
    @input="edited = true"
    @change="edited = true"
    @beforeunload.window="if (discardOnce) { discardOnce = false; } else if (edited && $wire.$el.hasAttribute('data-saved-return')) { $event.preventDefault(); $event.returnValue = true; }"
    @document-operation-state.window="if ($event.detail.id === $wire.$id) {
        documentBusy = $event.detail.busy;
        if (documentBusy || $event.detail.blocked) edited = true;
    }">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('return_workflow.unknown_result') }}</p>
    <x-form-attention :focus="false" />

    <header class="flex items-center justify-between gap-4">
        <h1 class="text-2xl font-bold tracking-tight text-text-primary">{{ $title }}</h1>
        @if ($editing)
            <x-document-back :href="$backUrl" :editing="true" />
        @else
            <a href="{{ $backUrl }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
                {{ $backLabel }}
            </a>
        @endif
    </header>

    {{ $slot }}
</div>
