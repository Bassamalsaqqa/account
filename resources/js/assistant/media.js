// Media stays in memory only until send, removal, dismissal or scope change.
export function mediaInput({ image = file => createImageBitmap(file), browser = globalThis } = {}) {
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
        file: null, uploaded: null, url: '', error: '', loading: false, recording: false, seconds: 0,
        canRecord: Boolean(mime && browser.navigator?.mediaDevices?.getUserMedia),

        clear() {
            epoch++;
            release();
            if (this.url) URL.revokeObjectURL(this.url);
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
                if (!['image/jpeg', 'image/png'].includes(file.type) || !file.size || file.size > 2097152) throw Error();
                const bitmap = await image(file);
                const { width, height } = bitmap;
                bitmap.close();
                if (!width || !height || width > 4096 || height > 4096 || width * height > 8000000) throw Error();
                if (id === epoch) this.preview(file);
            } catch {
                if (id === epoch) this.error = 'media_invalid';
            } finally {
                if (id === epoch) this.loading = false;
            }
        },
        preview(file) {
            if (!file.size || file.size > 2097152) {
                this.error = 'media_invalid';
                return;
            }
            this.file = file;
            this.url = URL.createObjectURL(file);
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
