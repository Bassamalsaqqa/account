data-preview-rate="{{ $exchange_rate }}" data-preview-currency="{{ $currency_code }}"
x-data="{
    previewRate: $el.dataset.previewRate,
    previewCurrency: $el.dataset.previewCurrency,
    pendingRates: 0,
    stopPreviewListener: null,
    get previewCurrent() {
        return !this.pendingRates && this.previewRate === $wire.exchange_rate && this.previewCurrency === $wire.currency_code;
    },
    get previewVisibility() {
        return this.previewCurrent ? '' : 'visibility: hidden';
    },
    init() {
        const workspace = this.$el;
        this.stopPreviewListener = $wire.$interceptMessage(({ onSend, onFinish }) => {
            let tracked = false;
            onSend(({ payload }) => {
                tracked = 'exchange_rate' in payload.updates || 'currency_code' in payload.updates;
                if (tracked) this.pendingRates++;
            });
            onFinish(() => {
                // A queued change may already differ from the response that just rendered.
                this.previewRate = workspace.dataset.previewRate;
                this.previewCurrency = workspace.dataset.previewCurrency;
                if (tracked) {
                    this.pendingRates--;
                    tracked = false;
                }
            });
        });
    },
    destroy() { this.stopPreviewListener?.(); }
}"
