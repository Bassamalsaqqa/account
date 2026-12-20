import { enqueueDocumentOperation } from './document-operations.js';

export function barcodeEntry(wire) {
    return {
        entry: '', scanned: false, pending: 0, feedback: '', needsReview: false,
        resolveReview(totalsValid) {
            if (this.needsReview && totalsValid === true) {
                this.needsReview = false;
                this.feedback = '';
            }
        },
        async submit() {
            const code = this.entry.trim();
            if (!code || this.pending >= 10) return;
            this.entry = '';
            this.pending++;
            this.scanned = false;
            this.needsReview = false;
            this.feedback = '';
            try {
                const result = await enqueueDocumentOperation(wire, 'scanCameraBarcode', [code]);
                this.scanned = Boolean(result?.ok && !result.requiresReview);
                this.needsReview = Boolean(result?.ok && result.requiresReview);
                this.feedback = this.scanned ? '' : (result?.message || '');
                if (!result?.ok && !this.entry && this.pending === 1) this.entry = code;
            } catch {
                this.scanned = false;
                if (!this.entry && this.pending === 1) this.entry = code;
                this.needsReview = false;
                this.feedback = this.$el.dataset.networkError;
            } finally { this.pending--; }
        },
        focusInput() {
            if (![...document.querySelectorAll('[role="dialog"],dialog[open]')].some(el => el.getClientRects().length)) this.$refs.scanner?.focus();
        },
    };
}

if (typeof window !== 'undefined') {
    const register = () => window.Alpine.data('barcodeEntry', barcodeEntry);
    if (window.Alpine) register();
    else document.addEventListener('alpine:init', register, { once: true });
}
