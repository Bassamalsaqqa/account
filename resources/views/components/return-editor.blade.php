@props(['editing', 'title', 'backUrl'])

<div data-entry-form data-document-save-review class="max-w-4xl mx-auto space-y-4 pb-28 md:pb-6" x-data="{
        saving: false, documentBusy: false, operationBlocked: window.isDocumentBlocked($wire), operationFailed: false,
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
            return !this.saving && !this.documentBusy && !this.operationBlocked && !window.isDocumentBlocked($wire);
        },
        changeSource(select, current) {
            const requested = select.value;
            select.value = current ?? '';
            if (this.canEdit() && !window.isDocumentBusy($wire)) this.run('selectSource', [requested], true);
        },
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = terminal && method !== 'selectSource'; })
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" x-init="$nextTick(() => {
        if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches && !location.hash && !$el.querySelector('[aria-invalid=true]')) {
            const target = $el.querySelector('[data-touch-stepper] input:not([disabled])') || $el.querySelector('select:not([disabled])');
            target?.focus({ preventScroll: true });
        }
    })"
    @input="edited = true"
    @change="edited = true"
    @beforeunload.window="if (discardOnce) { discardOnce = false; } else if (edited) { $event.preventDefault(); $event.returnValue = true; }"
    @document-operation-state.window="if ($event.detail.id === $wire.$id) {
        documentBusy = $event.detail.busy || $event.detail.recovering;
        operationBlocked = $event.detail.blocked;
        if (documentBusy || $event.detail.blocked) edited = true;
    }">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('return_workflow.unknown_result') }}</p>
    <x-form-attention :focus="false" :summarize-fields="['issue_date', 'return_date', 'reason', 'notes', 'lines.*.return_quantity']" />

    <header class="flex items-center justify-between gap-4">
        <h1 class="text-2xl font-bold tracking-tight text-text-primary">{{ $title }}</h1>
        <x-document-back :href="$backUrl" :editing="$editing" />
    </header>

    {{ $slot }}
</div>
