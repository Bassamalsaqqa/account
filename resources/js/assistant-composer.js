// Register the text composer before Alpine starts. Recognition loads on microphone activation.
export function browserVoice(wire, options, runtime = globalThis, loadSpeech = () => import('./assistant-browser-voice.js')) {
    let speech, pendingLoad, launcher;
    const message = key => options.messages?.[key] || key;

    function cancelPendingLoad(state) {
        if (pendingLoad) {
            pendingLoad = undefined;
            state.busy = false;
        }
    }

    return {
        recording: false, busy: false, seconds: 0, error: '', interim: '',
        transcriptReady: false, sentText: '', sending: false, grace: false,
        init() {
            launcher = this.$root?.closest('.ai-product')?.querySelector('button.ai-launcher');
            this.leave = () => this.clear();
            this.visibilityHandler = () => {
                if (runtime.document?.visibilityState === 'hidden') this.clear();
            };
            this.offlineHandler = () => {
                this.edit();
                this.error = message('offline');
            };
            runtime.document?.addEventListener?.('livewire:navigating', this.leave);
            runtime.addEventListener?.('pagehide', this.leave);
            runtime.document?.addEventListener?.('visibilitychange', this.visibilityHandler);
            runtime.addEventListener?.('offline', this.offlineHandler);
        },
        destroy() {
            this.clear();
            runtime.document?.removeEventListener?.('livewire:navigating', this.leave);
            runtime.removeEventListener?.('pagehide', this.leave);
            runtime.document?.removeEventListener?.('visibilitychange', this.visibilityHandler);
            runtime.removeEventListener?.('offline', this.offlineHandler);
            // The initial entry button is replaced by the mounted launcher's button.
            runtime.requestAnimationFrame?.(() => {
                if (launcher?.isConnected && runtime.document.activeElement === runtime.document.body) launcher.focus();
            });
        },
        async start() {
            if (this.recording || this.busy || this.sending) return;
            this.error = '';
            if (runtime.navigator?.onLine === false) { this.error = message('offline'); return; }
            if (!runtime.isSecureContext || !(runtime.SpeechRecognition || runtime.webkitSpeechRecognition)) {
                this.error = message('unsupported');
                return;
            }

            if (!speech) {
                const load = loadSpeech();
                pendingLoad = load;
                this.busy = true;
                try {
                    const { createSpeechRecognition } = await load;
                    if (pendingLoad !== load) return;
                    speech = createSpeechRecognition(wire, options, runtime);
                } catch {
                    if (pendingLoad === load) this.error = message('unavailable');
                    return;
                } finally {
                    if (pendingLoad === load) cancelPendingLoad(this);
                }
            }
            speech.start.call(this);
        },
        stop() {
            speech?.stop.call(this);
        },
        edit() {
            cancelPendingLoad(this);
            speech?.edit.call(this);
            this.transcriptReady = Boolean(String(wire.text || '').trim());
            this.$refs?.description?.focus?.();
        },
        cancelVoice() {
            cancelPendingLoad(this);
            speech?.cancelVoice.call(this);
            this.transcriptReady = false;
        },
        clear() {
            this.cancelVoice();
            this.error = '';
            this.sentText = '';
            runtime.speechSynthesis?.cancel?.();
        },
        async send() {
            const wasInGrace = this.grace;
            speech?.cancelAutoSubmit.call(this);
            if (runtime.navigator?.onLine === false) {
                this.edit();
                this.error = message('offline');
                return;
            }
            if (this.sending || this.busy || !String(wire.text || '').trim()) return;
            if (speech && !speech.beginSend.call(this, wasInGrace)) return;
            this.sending = true;
            this.sentText = String(wire.text).slice(0, 4000);
            try { await wire.prepare(); }
            finally {
                this.sending = false;
                this.transcriptReady = false;
                speech?.finishSend();
            }
        },
        suggest(text) {
            if (this.recording || this.sending) return;
            cancelPendingLoad(this);
            speech?.cancelAutoSubmit.call(this);
            wire.$set('text', text, false);
            this.$refs?.description?.focus();
        },
    };
}

if (typeof window !== 'undefined') {
    const register = () => window.Alpine.data('accountingAssistant', (wire, options) => browserVoice(wire, options, window));
    if (window.Alpine) register();
    else document.addEventListener('alpine:init', register, { once: true });
}
