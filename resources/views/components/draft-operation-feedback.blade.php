@props(['payment' => false])
<div x-data="{ blocked: window.isDocumentBlocked($wire), busy: window.isDocumentBusy($wire), recovering: false,
        timer: null, delayed: false,
        init() { this.trackWait(); },
        destroy() { clearTimeout(this.timer); },
        queueState(detail) {
            if (detail.id !== $wire.$id) return;
            this.busy = detail.busy;
            this.blocked = detail.blocked;
            this.recovering = detail.recovering;
            this.trackWait();
            if (this.blocked && !this.busy && !this.recovering && this.$refs?.review) {
                this.$nextTick(() => window.requestAnimationFrame(() => {
                    if (!this.blocked || this.busy || this.recovering) return;
                    const action = this.$refs.review;
                    if (action?.isConnected && !action.disabled && action.getClientRects().length) action.focus();
                }));
            }
        },
        trackWait() {
            if (this.busy || this.recovering) {
                this.timer ??= setTimeout(() => {
                    this.delayed = true;
                    // Alpine can defer x-show until the next animation frame.
                    this.$nextTick(() => window.requestAnimationFrame(() => {
                        if (!this.delayed || !this.$el.isConnected || !this.$el.getClientRects().length) return;
                        this.$el.scrollIntoView({ block: 'center', behavior: 'instant' });
                    }));
                }, 30000);
            } else {
                clearTimeout(this.timer);
                this.timer = null;
                this.delayed = false;
            }
        },
        get waiting() { return this.delayed || (this.blocked && this.busy); }
    }"
    @document-operation-state.window="queueState($event.detail)"
    x-cloak x-show="blocked || delayed" role="alert" class="rounded-control border border-danger/30 bg-danger-bg p-3 text-sm text-danger space-y-2">
    <div x-show="waiting">{{ $waiting ?? __('mobile.operation_waiting') }}</div>
    <p x-show="!waiting">{{ __($payment ? 'mobile.payment_review' : 'mobile.operation_review') }}</p>
    <button type="button" @if ($payment) x-ref="review" @endif data-operation-review x-show="!waiting" @click="window.resyncDocumentQueue($wire, true).catch(() => {})" :disabled="busy || recovering"
            class="min-h-11 rounded-control border border-danger px-3 py-2 font-semibold disabled:opacity-50">
        {{ __($payment ? 'mobile.payment_check' : 'mobile.operation_discard') }}
    </button>
</div>
