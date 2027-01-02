import { check } from './protocol.js';
import { checkCard, references } from './sale.js';

export function profileControls(config, call, active, now) {
    const retries = new Map();
    const scoped = card => check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
    let handoff;
    let expiry, balanceTimer, selection;

    return {
        balanceEnabled: false, balanceOptions: null,
        clearBalance(restoreFocus = false) {
            const composer = restoreFocus && this.$refs?.composer;
            clearTimeout(balanceTimer);
            selection = this.balanceOptions = null;
            if (this.phase === 'balanceChoice') this.phase = 'idle';
            if (composer) this.$nextTick(() => composer.focus());
        },
        showBalanceChoices({ card, time }, text) {
            const delay = Date.parse(card.expires_at) - Date.parse(time);
            const { choices, role } = card;
            const unique = fn => new Set(choices.map(fn)).size === choices.length;
            check(delay > 0 && delay <= 300000 && unique(item => item.id) && unique(item => item.token)
                && unique(item => JSON.stringify([item.label.trim(), item.code?.trim()])));
            selection = { card, text };
            this.balanceOptions = { role, items: choices.map(({ id, label, code }) => ({ id, label, code })) };
            this.phase = 'balanceChoice';
            balanceTimer = setTimeout(() => {
                if (selection?.card === card) {
                    this.clearBalance(true);
                    this.error = 'balance_changed';
                }
            }, delay);
            balanceTimer.unref?.();
            this.$nextTick?.(() => this.$refs.balanceTitle?.focus());
        },
        selectBalance(id, event) {
            if (!event?.isTrusted || event.type !== 'click') return;
            if (this.busy || this.phase !== 'balanceChoice' || !selection) return;
            const { card, text } = selection;
            const choice = card.choices.find(item => item.id === id);
            const result = this.$refs?.result;
            this.clearBalance();
            if (!choice || !this.balanceEnabled || this.context || this.message.trim() !== text
                || !this.actions.includes('record.balance') || card.expires_at <= now()) {
                this.error = 'balance_changed';
                return;
            }
            return this.run('balanceRead', async token => {
                const visible = this.visibilityVersion();
                const reply = await this.profileCall(token, 'ask', { text }, false, choice.token);
                check(reply.card.kind === 'answer' && reply.card.metric === 'record.balance'
                    && reply.card.record.id === id && reply.card.record.label === choice.label);
                await this.showReply(token, reply, text, choice.code, visible);
                if (active(token) && result) this.$nextTick(() => result.focus({ preventScroll: true }));
            });
        },
        followUps: false, profile: null, unfinished: null, preview: null, transcript: '', confirmForget: false, notice: '',
        privacyAvailable: Boolean(config.profiles || config.privacy),
        previousPermission(item) {
            return item.allowed && ((item.purpose === 'memory' && !config.profiles)
                || (['audio', 'vision'].includes(item.purpose) && !this.profile.media.includes(item.purpose)));
        },
        openPrivacy() {
            if (!this.busy && this.recovering) return this.run('privacy', token => this.loadProfiles(token));
        },
        supports(verb) {
            return this.profile?.actions.includes(verb) ?? false;
        },
        allowsMedia(purpose) {
            if (!config.profiles) return true;
            return this.supports('media/review') && (purpose !== 'audio' || this.supports('media/accept'))
                && this.profile.media.includes(purpose)
                && this.profile.consent.some(entry => entry.purpose === purpose && entry.allowed);
        },
        resetProfiles() {
            this.clearBalance();
            this.balanceEnabled = false;
            this.aliasMode = null;
            this.followUps = false;
            this.resetStatements();
            clearTimeout(expiry);
            retries.clear();
            handoff = this.profile = this.unfinished = this.preview = null;
            this.confirmForget = false;
            this.notice = this.transcript = '';
        },
        async profileCall(token, verb, fields = {}, followUp = false, balance = null) {
            check(active(token));
            const body = { protocol_version: 1, profile_version: 1, ...fields };
            if (verb !== 'capabilities') check(this.supports(verb));
            if (!['capabilities', 'workspace'].includes(verb)) {
                // A lost response must not turn a deliberate retry into another operation.
                const payload = JSON.stringify([fields, followUp, balance]);
                const previous = retries.get(verb);
                body.request_key = previous?.payload === payload ? previous.key : crypto.randomUUID();
                retries.set(verb, { payload, key: body.request_key });
            }
            const result = await call(token, 'profiles/' + verb, body, followUp, balance);
            check(active(token));
            if (result.card.company) scoped(result.card);
            retries.delete(verb);
            return result;
        },
        async loadProfiles(token) {
            this.aliasMode = null;
            this.clearAlias();
            this.followUps = false;
            this.balanceEnabled = false;
            let card, followUps, aliases, balanceChoices;
            try {
                ({ card, followUps, aliases, balanceChoices } = await this.profileCall(token, 'capabilities'));
            } catch (error) {
                if (!active(token) || error.message !== 'NOT_FOUND') throw error;
                // With rollout off, the final withdrawal removes the recovery-only capability.
                this.profile = this.unfinished = null;
                this.privacyAvailable = false;
                return;
            }
            check(active(token) && new Set(card.consent.map(item => item.purpose)).size === card.consent.length);
            this.aliasMode = ['1', 'erase'].includes(aliases) ? aliases : null;
            this.profile = card;
            this.balanceEnabled = balanceChoices === true;
            this.followUps = followUps === true;
            this.privacyAvailable = true;
        },
        loadUnfinished() {
            if (this.busy || !this.canSend || !this.supports('workspace')) return;
            this.unfinished = null;
            return this.run('workspace', async token => {
                const { card, time } = await this.profileCall(token, 'workspace');
                check(active(token) && new Set(card.pending.map(row => row.operation_ref)).size === card.pending.length);
                this.unfinished = card.pending.filter(row => row.expires_at > time);
            });
        },
        resumeHere(item) {
            if (this.busy || !this.canResume || !this.unfinished?.includes(item)) return;
            return this.run('resume', async token => {
                check(item.expires_at > now(), 'STALE_REVIEW');
                const { operation_ref } = item;
                if (handoff?.operation_ref !== operation_ref || handoff.expires_at <= now() || handoff.review !== item.review_ref) {
                    const { card, time } = await this.profileCall(token, 'handoff', { ...references(item), destination: 'web' });
                    check(active(token) && card.operation_ref === operation_ref && card.destination === 'web' && card.expires_at > time);
                    handoff = { ...card, review: item.review_ref };
                }
                const { card, time } = await this.profileCall(token, 'resume', { operation_ref, handoff_ref: handoff.handoff_ref });
                check(card.expires_at > time && ['choice', 'review'].includes(card.kind));
                await checkCard(card, config, this.actions, item, { kind: 'resume' });
                if (!active(token)) return;
                handoff = this.unfinished = this.context = null;
                this.lines = [];
                this.present(card);
            });
        },
        changeConsent(item) {
            if (!this.canManage || !this.supports('consent') || !this.profile.consent.includes(item)
                || (this.withdrawalOnly && !item.allowed)) return;
            const { purpose, revision } = item;
            const allowed = !item.allowed;
            return this.run('consent', async token => {
                const { card } = await this.profileCall(token, 'consent', { purpose, allowed, revision });
                check(active(token) && card.purpose === purpose && card.allowed === allowed && card.revision !== revision);
                item.allowed = allowed;
                item.revision = card.revision;
                this.notice = 'updated';
                const media = ['audio', 'vision'].includes(purpose);
                if (media) {
                    this.media.clear();
                    this.actions = this.actions.filter(action => action !== 'media.prepare');
                }
                await this.loadProfiles(token);
                if (media && config.enabled && active(token) && this.phase === 'idle') await this.negotiate(token);
            });
        },
        forgetPrivate() {
            if (!this.canManage || !this.supports('forget') || !this.confirmForget) return;
            return this.run('forget', async token => {
                await this.profileCall(token, 'forget');
                if (!active(token)) return;
                this.resetProfiles();
                this.context = null;
                this.message = '';
                this.lines = [];
                this.media.clear();
                this.notice = 'forgotten';
                await this.loadProfiles(token);
            });
        },
        invoiceField(value) {
            return value.replace(/[\t\r\n\u0085\u2028\u2029]+/gu, ' ').trim();
        },
        async reviewMedia(token, input, audio) {
            const { operation_ref, media_ref } = input;
            const { card, time } = await this.profileCall(token, 'media/review', { operation_ref, media_ref });
            check(active(token) && card.operation_ref === operation_ref && card.expires_at > time
                && card.kind === (audio ? 'transcript' : 'invoice_document'));
            this.preview = card;
            this.transcript = card.text ?? '';
            this.media.clear();
            this.$nextTick?.(() => (audio ? this.$refs.transcript : this.$refs.documentReview)?.focus());
            expiry = setTimeout(() => {
                if (this.preview?.review_ref === card.review_ref && !this.busy) {
                    this.dismissMedia();
                    this.error = 'STALE_REVIEW';
                }
            }, Math.min(Date.parse(card.expires_at) - Date.parse(time), 2147483647));
            expiry.unref?.();
        },
        canCopyInvoice() {
            return this.preview?.kind === 'invoice_document' && this.preview.confidence === 'unverified'
                && this.preview.source === 'image' && config.profiles === true && config.records === true
                && config.purchases === true && this.allowsMedia('vision') && this.phase === 'idle'
                && this.storageReady && !this.busy && !this.workAction && !this.message.trim()
                && !this.media.file && !this.media.recording && !this.media.loading
                && this.newRecordActions().includes('purchase.draft');
        },
        copyInvoice(event, ref) {
            if (!event?.isTrusted || event.type !== 'click' || !this.canCopyInvoice()
                || this.preview.review_ref !== ref) return;
            const { supplier, number, expires_at } = this.preview;
            this.clearPreview();
            if (expires_at <= now()) {
                this.error = 'STALE_REVIEW';
                return;
            }
            this.openTask({ kind: 'record', action: 'purchase.draft' });
            if (this.phase !== 'recordEdit' || this.recordAction !== 'purchase.draft') return;
            // Only copy complete, single-line fields verbatim. Never interpret image text as an instruction.
            const usable = (text, limit) => typeof text === 'string' && text && text.trim() === text
                && [...text].length <= limit && !/[\x00-\x1f\x7f-\x9f\u2028-\u202e\u2066-\u2069]/u.test(text);
            if (usable(supplier, 200)) this.recordForm.vendor = supplier;
            if (usable(number, 128) && number !== '0') this.recordForm.vendor_invoice_number = number;
        },
        dismissMedia() {
            if (this.busy) return;
            this.clearPreview();
            this.error = '';
            this.$nextTick?.(() => this.$refs.composer?.focus());
        },
        clearPreview() {
            clearTimeout(expiry);
            this.preview = null;
            this.transcript = '';
            retries.delete('media/accept');
        },
        acceptTranscript() {
            const text = this.transcript.trim();
            const preview = this.preview;
            if (this.busy || !text || this.composing || preview?.kind !== 'transcript' || !this.allowsMedia('audio')) return;
            return this.run('turn', async token => {
                check(preview.expires_at > now(), 'STALE_REVIEW');
                const result = await this.profileCall(token, 'media/accept', { ...references(preview), text });
                check(result.card.kind === 'answer' || result.card.operation_ref === preview.operation_ref);
                await this.showReply(token, result, this.labels.voice);
            });
        },
    };
}
