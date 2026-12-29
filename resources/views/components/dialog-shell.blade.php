@props([
    'title',
    'titleId' => null,
    'maxWidth' => 'max-w-[480px]',
    'padding' => 'p-4 sm:p-5',
    'closeAction' => null,
    'saveTarget' => null,
])

@php
    $id = $titleId ?? 'dialog-title-' . substr(md5($title . ($closeAction ?? '')), 0, 8);
    $wireClose = $closeAction
        ? (str_contains($closeAction, '(') ? "\$wire.{$closeAction}" : "\$wire.{$closeAction}()")
        : "\$dispatch('close')";
    $wireCloseTarget = ($closeAction && ! str_contains($closeAction, '(')) ? $closeAction : null;
@endphp

<div x-data="{
        returnTarget: null,
        dialogElement: null,
        isSaving: false,
        saveTarget: '{{ $saveTarget }}',
        init() {
            this.dialogElement = this.$el;
            this._stopWatching = window.watchDialogClose?.(this.$el, () => this.dismiss());
            this.returnTarget = window.captureDialogReturnTarget?.(this.$el);
            this.$nextTick(() => {
                const target = this.$refs.firstInput || [...this.$el.querySelectorAll('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [autofocus]')].find(el => el.getClientRects().length && !el.closest('details:not([open])'));
                target?.focus();
            });
            if (typeof Livewire !== 'undefined' && this.saveTarget) {
                this._cleanupCommit = Livewire.hook('commit', ({ component, commit, respond, succeed }) => {
                    if (component.id === $wire?.$id || this.dialogElement.contains(component.el)) {
                        const calls = commit.calls || [];
                        if (calls.some(c => c.method === this.saveTarget)) {
                            this.isSaving = true;
                            respond(() => { this.isSaving = false; });
                            succeed(() => requestAnimationFrame(() => {
                                if (!this.dialogElement?.isConnected) return;
                                const invalid = [...this.dialogElement.querySelectorAll('[aria-invalid=true]')]
                                    .find(field => field.getClientRects().length && !field.disabled);
                                invalid?.focus();
                            }));
                        }
                    }
                });
            }
            if (typeof this.$cleanup === 'function') {
                this.$cleanup(() => this.destroy());
            }
        },
        dismiss() {
            if (window.hasUnresolvedDocumentOperations?.(this.dialogElement)) {
                this.dialogElement.querySelector('[data-operation-review]')?.focus();
                return;
            }
            if (this.$refs?.dismissButton?.disabled || this.isSaving || this.dialogElement.querySelector('[data-entry-form][aria-busy=true]')) return;
            if (typeof saving !== 'undefined' && saving) return;
            @if($saveTarget)
                if (window.isDocumentBusy && window.isDocumentBusy($wire)) return;
            @endif
            {{ $wireClose }};
            return true;
        },
        destroy() {
            this._stopWatching?.();
            if (this._cleanupCommit) this._cleanupCommit();
            window.restoreDialogReturnTarget?.(this.returnTarget);
        }
     }"
     x-trap.inert.noscroll="true"
     @keydown.escape.window.stop.prevent="dismiss()"
     @mousedown.self="$event.preventDefault()"
     @click.self="dismiss()"
     @dialog-close.stop="dismiss()"
     class="app-dialog-enter dialog-shell fixed inset-0 z-50 flex items-center justify-center p-2 sm:p-4 bg-text-primary/50"
     role="dialog"
     aria-modal="true"
     aria-labelledby="{{ $id }}"
     {{ $attributes }}>
    <div @click.stop class="min-w-0 bg-surface rounded-card {{ $padding }} w-full {{ $maxWidth }} space-y-4 max-h-[90dvh] overflow-y-auto overscroll-contain">
        <div class="flex items-center justify-between gap-3">
            <h3 id="{{ $id }}" class="min-w-0 wrap-anywhere text-lg leading-normal font-bold text-text-primary">{{ $title }}</h3>
            <button type="button"
                    x-ref="dismissButton"
                    @click="dismiss()"
                    aria-label="{{ __('workflow.close') }}"
                    class="min-h-11 min-w-11 shrink-0 rounded-control text-text-muted hover:text-text-primary hover:bg-surface-soft flex items-center justify-center text-sm font-bold cursor-pointer transition-colors"
                    @if($closeAction || $saveTarget) wire:loading.attr="disabled" @endif
                    @if($wireCloseTarget) wire:target="{{ $wireCloseTarget }}" @endif>
                <x-icon name="close" class="size-5" />
            </button>
        </div>

        {{ $slot }}

        @if(isset($footer))
            <div class="dialog-footer flex flex-wrap items-center justify-end gap-2 pt-1 [&>*]:max-w-full [&>*]:wrap-anywhere">
                {{ $footer }}
            </div>
        @endif
    </div>
</div>
