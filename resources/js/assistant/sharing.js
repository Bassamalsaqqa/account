import { check } from './protocol.js';
import { recoveryStore } from './recovery.js';
import { checkSharing, sharingScope, sharingVersion, validSharingRequest } from './sharing-wire.js';

export function sharingControls(config, call, active, now, granted, supplied, root, checkPage) {
    let store, pending, timer, snapshot, generation = 0;
    const permitted = ui => config.sharing === true && config.statementReview && ui.sharingStatement
        && ui.phase === 'statement' && ui.statementForm?.metric === 'customers.statement'
        && granted(ui, 'customers.statement');
    const selected = ui => permitted(ui) && ui.statementPage?.party?.id
        && ui.statementPage.company.id === config.company && ui.statementPage.actor.id === config.actor
        && Object.entries(ui.statementForm).every(([key, value]) => ui.statementPage[key] === value);
    function focus(ui, field = 'sharingResult') {
        const current = generation;
        ui.$nextTick?.(() => {
            const host = root?.();
            const reveal = () => {
                if (generation !== current || ui.busy || !permitted(ui)) return;
                const target = host?.querySelector('[x-ref="' + field + '"]') ?? ui.$refs[field];
                if (!target?.isConnected) return;
                target.focus({ preventScroll: true });
                target.scrollIntoView({ block: 'center', behavior: 'instant' });
            };
            const view = host?.ownerDocument?.defaultView;
            if (view) view.requestAnimationFrame(reveal);
            else reveal();
        });
    }
    async function send(ui, token, verb, body) {
        check(permitted(ui), 'DENIED_WITHOUT_DATA');
        const result = await call(token, 'sharing/' + verb, body);
        check(permitted(ui) && result.card?.company?.id === config.company && result.card.actor?.id === config.actor,
            'DENIED_WITHOUT_DATA');
        checkSharing(verb, body, result);
        return result.card;
    }
    async function restore(ui, token, direction = 0) {
        const page = store.browse ? await store.browse(direction ? pending : null, direction) : { saved: await store.read() };
        const { saved } = page;
        if (!active(token)) return;
        check(permitted(ui), 'DENIED_WITHOUT_DATA');
        if (saved) check(saved.company === config.company && saved.actor === config.actor
            && saved.client_event_id === saved.status?.request_key && validSharingRequest('status', saved.status), 'storage');
        pending = saved;
        ui.sharingDamaged = !!page.damaged;
        ui.sharingPosition = page.position ?? 1;
        ui.sharingCount = page.count ?? Number(!!saved);
        ui.sharingPending = !!saved || ui.sharingDamaged;
    }
    async function settle(ui, token, approve) {
        ui.sharingOutcome = '';
        const proof = pending;
        const receipt = await send(ui, token, approve ? 'approve' : 'status',
            approve ? { ...proof.status, approved: true } : { ...proof.status });
        if (!active(token)) return;
        await store.forget(proof);
        if (!active(token)) return;
        check(permitted(ui), 'DENIED_WITHOUT_DATA');
        pending = null;
        ui.sharingPending = false;
        ui.sharingOutcome = receipt.state;
        await restore(ui, token);
        focus(ui);
    }
    function decide(ui, approve) {
        if (ui.busy || !ui.sharingReview || (approve && ui.cancellingShare)) return;
        if (!permitted(ui)) return ui.invalidate();
        const card = ui.sharingReview;
        const original = snapshot;
        if (approve) ui.clearSharing();
        else ui.cancellingShare = true;
        const current = generation;
        const fresh = () => current === generation && ui.canReviewSharing()
            && original === JSON.stringify([ui.statementPage, card]) && now() < card.review_expires_at;
        return ui.run('sharing', async token => {
            check(fresh(), 'STALE_REVIEW');
            await restore(ui, token);
            if (!active(token)) return;
            check(fresh(), 'STALE_REVIEW');
            const status = { ...sharingVersion, ...sharingScope, request_key: crypto.randomUUID(),
                review_ref: card.request_key, review_digest: card.review_digest, share_id: card.share_id };
            check(validSharingRequest('status', status));
            const proof = { client_event_id: status.request_key, company: config.company, actor: config.actor, status };
            await store.save(proof);
            if (!active(token)) return;
            check(permitted(ui), 'DENIED_WITHOUT_DATA');
            const ready = fresh();
            if (!approve) ui.clearSharing();
            pending = proof;
            ui.sharingPending = true;
            check(ready, 'STALE_REVIEW');
            await settle(ui, token, approve);
        });
    }
    return {
        cancellingShare: false, sharingDamaged: false, sharingPosition: 0, sharingCount: 0,
        sharingAvailable: false, sharingPending: false, sharingReview: null, sharingOutcome: '',
        clearSharing(reset = false) {
            generation++;
            clearTimeout(timer);
            this.cancellingShare = false;
            snapshot = this.sharingReview = null;
            this.sharingOutcome = '';
            if (reset) {
                pending = null;
                this.sharingDamaged = this.sharingPending = this.sharingAvailable = false;
                this.sharingCount = this.sharingPosition = 0;
            }
        },
        async discoverSharing() {
            if (!permitted(this) || this.busy) return;
            await this.run('sharing', async token => {
                try {
                    const card = await send(this, token, 'capabilities', { ...sharingVersion });
                    if (!active(token) || !card.available) return;
                    store = supplied ?? (config.key && recoveryStore(config.key, localStorage, 'assistant.web.sharing.v1'));
                    check(store, 'storage');
                    await restore(this, token);
                    if (active(token)) this.sharingAvailable = true;
                } catch (error) {
                    if (error.message === 'DENIED_WITHOUT_DATA' && error.status !== 403) throw error;
                    if (error.message === 'storage') throw error;
                }
            });
            if (!this.error && permitted(this)) focus(this, this.sharingPending ? 'sharingResult' : 'party_code');
        },
        canReviewSharing() {
            return !!(this.sharingAvailable && !this.sharingPending && !this.sharingOutcome && selected(this));
        },
        reviewSharing() {
            if (this.busy || !this.canReviewSharing() || this.sharingReview) return;
            const { party, party_code, from, to, request_key } = this.statementPage;
            const current = generation;
            return this.run('sharing', async token => {
                const body = { ...sharingVersion, ...sharingScope, request_key: crypto.randomUUID(),
                    party_id: party.id, party_code, from, to };
                let card;
                try {
                    card = await send(this, token, 'review', body);
                } catch (error) {
                    if (!active(token) || current !== generation) return;
                    if (error.status !== 403 || error.message !== 'DENIED_WITHOUT_DATA' || !selected(this)) throw error;
                    // A denied simulation may also mean access was revoked. Hide the page until reauthorized.
                    const previous = this.statementPage;
                    this.statementPage = null;
                    const request = { protocol_version: 1, statement_version: 1, ...this.statementForm,
                        party_id: party.id, page: previous.page, request_key: crypto.randomUUID() };
                    try {
                        const result = await call(token, 'statements/read', request);
                        if (!active(token) || current !== generation) return;
                        checkPage(result, request, config, party.label);
                        const comparable = { ...previous, request_key: request.request_key, as_of: result.card.as_of };
                        check(permitted(this) && JSON.stringify(comparable) === JSON.stringify(result.card));
                        this.statementPage = result.card;
                        this.statementDate = result.shopDate;
                        this.sharingOutcome = 'unavailable';
                        focus(this);
                    } catch {
                        if (active(token) && current === generation) throw error;
                    }
                    return;
                }
                if (!active(token) || current !== generation || !this.canReviewSharing()
                    || this.statementPage.request_key !== request_key || this.statementPage.party.id !== body.party_id) return;
                snapshot = JSON.stringify([this.statementPage, card]);
                this.sharingReview = card;
                timer = setTimeout(() => {
                    if (current !== generation) return;
                    this.clearSharing();
                    this.error = 'STALE_REVIEW';
                    this.focusResult();
                }, Date.parse(card.review_expires_at) - Date.parse(now()));
                focus(this);
            });
        },
        approveSharing() { return decide(this, true); },
        cancelSharing() { return decide(this, false); },
        showSharingPending() {
            if (this.busy || !this.sharingPending || !permitted(this)) return;
            this.sharingOutcome = '';
            focus(this);
        },
        moveSharing(direction) {
            if (this.busy || !this.sharingPending || ![-1, 1].includes(direction) || !permitted(this)) return;
            this.sharingOutcome = '';
            return this.run('sharing', async token => {
                await restore(this, token, direction);
                if (active(token)) focus(this);
            });
        },
        lookupSharing() {
            if (this.busy || !pending || !this.sharingPending) return;
            if (!permitted(this)) return this.invalidate();
            return this.run('sharing', token => settle(this, token, false));
        },
    };
}
