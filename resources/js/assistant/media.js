import { preparePhoto } from './photo.js';

// Media stays in memory only until send, removal, dismissal or scope change.
export function mediaInput({ browser = globalThis, image = (file, options) => browser.createImageBitmap(file, options) } = {}) {
    const mime = ['audio/mp4', 'audio/ogg;codecs=opus'].find(type => browser.MediaRecorder?.isTypeSupported?.(type));
    let epoch = 0;
    let recorder, stream, interval, limit;
    const release = () => {
        clearInterval(interval);
        clearTimeout(limit);
        if (recorder?.state === 'recording') recorder.stop();
        stream?.getTracks().forEach(track => track.stop());
        recorder = stream = null;
    };

    return {
        prepared: false, zoomed: false, file: null, uploaded: null, url: '', error: '', loading: false, recording: false, seconds: 0,
        canRecord: Boolean(mime && browser.navigator?.mediaDevices?.getUserMedia),

        clear() {
            epoch++;
            release();
            if (this.url) URL.revokeObjectURL(this.url);
            this.prepared = this.zoomed = false;
            this.file = this.uploaded = null;
            this.url = this.error = '';
            this.loading = this.recording = false;
            this.seconds = 0;
        },
        async select(file) {
            this.clear();
            if (!file) return;
            const id = epoch;
            this.loading = true;
            try {
                const photo = await preparePhoto(file, image, browser, () => id === epoch);
                if (id !== epoch) return;
                this.preview(photo);
                this.prepared = photo !== file;
            } catch (error) {
                if (id === epoch) this.error = error?.message === 'photo_large' ? 'photo_large' : 'photo_invalid';
            } finally {
                if (id === epoch) this.loading = false;
            }
        },
        preview(file) {
            if (!file.size || file.size > 2097152) {
                this.error = 'media_invalid';
                return;
            }
            this.url = URL.createObjectURL(file);
            this.file = file;
        },
        async record() {
            if (!this.canRecord || this.loading || this.recording) return;
            this.clear();
            const id = epoch;
            this.loading = true;
            try {
                const input = await browser.navigator.mediaDevices.getUserMedia({ audio: true });
                if (epoch !== id) return input.getTracks().forEach(track => track.stop());
                stream = input;
                const chunks = [];
                recorder = new browser.MediaRecorder(input, { mimeType: mime, audioBitsPerSecond: 64000 });
                recorder.ondataavailable = event => { if (id === epoch) chunks.push(event.data); };
                recorder.onerror = () => {
                    if (id !== epoch) return;
                    this.clear();
                    this.error = 'microphone_error';
                };
                recorder.onstop = () => {
                    if (id !== epoch) return;
                    release();
                    this.loading = this.recording = false;
                    this.preview(new Blob(chunks, { type: mime.split(';')[0] }));
                };
                recorder.start();
                this.recording = true;
                const start = performance.now();
                interval = setInterval(() => { this.seconds = Math.floor((performance.now() - start) / 1000); }, 500);
                limit = setTimeout(() => this.stop(), 30000);
            } catch {
                if (id !== epoch) return;
                this.clear();
                this.error = 'microphone_error';
            } finally {
                if (id === epoch) this.loading = false;
            }
        },
        stop() {
            if (!this.recording) return;
            this.loading = true;
            this.recording = false;
            release();
        },
    };
}
