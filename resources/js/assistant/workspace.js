import { saleCorrection, salePrompt } from './sale-correction.js';
import { forgetCommand } from './aliases.js';
import { payrollInstruction } from './record-payroll.js';
import { taskMenu as groupTasks } from './task-menu.js';
import { recordControls } from './records.js';
import { statementControls } from './statements.js';
import { profileControls } from './profiles.js';
import { cashInstruction, checkWorkflow, checkWorkReview, workflowVersion } from './workflows.js';
import { cashDraft, composeCash } from './workflow-inputs.js';
import { check, digest, post, transfer, valid, validWorkflow } from './protocol.js';
import { mediaInput } from './media.js';
import { checkCard, confirmation, decimalInput, quantityLabel, references, saleAction } from './sale.js';
import { evidence, lookup, observe, originalSaleReceipt, originalWorkReceipt, recoveryStore } from './recovery.js';

const mutation = () => ({ protocol_version: 1, request_key: crypto.randomUUID() });
const userErrors = new Set(['INVALID_REQUEST', 'UNSUPPORTED_VERSION', 'CANNOT_PREPARE', 'RATE_LIMITED',
    'UNVERIFIED', 'CONFLICT', 'STALE_REVIEW', 'STOPPED', 'DENIED_WITHOUT_DATA', 'storage', 'amount_error', 'quantity_error',
    'media_invalid', 'TOO_LARGE', 'UNSUPPORTED_MEDIA_TYPE', 'cash_error', 'record_name',
    'record_product_change', 'record_manual_price', 'credit_unavailable', 'receiving_unavailable', 'record_draft_unavailable', 'record_change',
    'purchase_reference', 'quote_number', 'directory_code', 'directory_change',
    'payroll_reversal_number', 'payroll_reversal_reason', 'payroll_reversal_unavailable',
    'payroll_unavailable', 'payroll_amount', 'payroll_dates', 'payroll_adjustment', 'payroll_earned', 'payroll_offset',
    'staff_change', 'staff_text', 'staff_date', 'record_fields', 'record_date',
    'return_reason', 'return_reference', 'return_unavailable', 'opening_amount', 'opening_date', 'opening_due', 'statement_unavailable']);

function shopClock(locale, timezone) {
    const options = {
        calendar: 'gregory', numberingSystem: 'latn', year: 'numeric', month: 'short', day: 'numeric',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZoneName: 'short',
    };
    try {
        return new Intl.DateTimeFormat(locale, { ...options, timeZone: timezone || 'UTC' });
    } catch {
        // Browsers with older timezone data can still show the exact UTC instant.
        return new Intl.DateTimeFormat(locale, { ...options, timeZone: 'UTC' });
    }
}

export function workspace(config, services = {}) {
    let clock;
    const { company, actor, proof } = config;
    const csrf = () => document.querySelector('meta[name=csrf-token]').content;
    const scopedFetch = (url, options) => {
        check(/^[0-9a-f]{64}$/.test(config.proof), 'DENIED_WITHOUT_DATA');
        return fetch(url, { ...options, headers: { ...options.headers, 'X-Assistant-Workspace': config.proof } });
    };
    const send = services.send ?? ((action, data, followUp, balance) => post(action, data, csrf(), scopedFetch, followUp, balance));
    const upload = services.upload ?? ((file, permit) => transfer(file, permit, csrf(), scopedFetch));
    const elapsed = services.elapsed ?? (() => performance.now());
    let epoch = 0;
    let salesTurn, customerTurn, handoffRequest;
    let visibilityEpoch = 0;
    const loseVisibility = () => {
        if (document.hidden) {
            visibilityEpoch++;
            salesTurn = customerTurn = null;
        }
    };
    let store, saved, command, activeLookup, parent, timer, viewport, root;
    let cashCount = 0;
    let anchor, lastStatement = '', replacement;
    const endpoint = (verb, source) => source?.workflow_version === 1 ? 'workflows/' + verb : verb;
    // Age a server observation monotonically. Never trust the device calendar.
    const now = () => new Date(anchor.time + elapsed() - anchor.tick).toISOString().slice(0, 19) + 'Z';
    const active = token => token === epoch;
    const call = async (token, action, body, followUp = false, balance = null) => {
        check(active(token));
        const result = await send(action, body, followUp, balance);
        check(active(token));
        anchor = { time: Date.parse(result.time), tick: elapsed() };
        return result;
    };

    return {
        ...recordControls(config, services, call, active, now, () => root),
        ...statementControls(config, call, active, now, services.sharingStore, () => root),
        ...profileControls(config, call, active, now),
        saleHandoff: false, open: false, busy: '', phase: 'idle', error: '', message: '', lines: [], card: null, edit: null, documentStatus: null,
        actions: [], context: config.context, storageReady: true, composing: false, quantityLabel,
        labels: config.labels, media: mediaInput(),
        shopTime(instant) {
            if (!valid(instant, 'Instant')) return '';
            clock ??= shopClock(config.locale === 'ar' ? 'ar' : 'en', config.timezone);
            return clock.format(new Date(instant));
        },
        workActions: [], workAction: '',
        cashInputs: null, cashField: '', cashText: false,
        attemptCount: 0, attemptPosition: 0,
        get feedbackError() {
            return this.edit || (this.phase === 'recordEdit' && this.recordProblem) ? '' : this.error;
        },
        get inRecords() { return this.phase.startsWith('record'); },
        get receiptHasEffect() {
            return this.phase === 'recordSaved' && (this.recordCard?.payroll_version === 1 || this.recordCard?.payroll_reversal_version === 1 || this.recordCard?.return_version === 1 || this.recordCard?.opening_version === 1);
        },
        get canBrowseAttempts() {
            return this.attemptCount > 1 && ['pending', 'refresh', 'retry', 'unreadable', 'recordPending', 'recordUnreadable', 'recordAbsent'].includes(this.phase) && !this.message
                && (!this.cashInputs || !Object.values(this.cashInputs).some(Boolean));
        },
        get useTransactionLabels() {
            return !!this.workAction || (this.phase === 'pending' && !this.card);
        },
        get writingWork() {
            return this.workAction && ['idle', 'stale', 'refresh', 'replace'].includes(this.phase)
                && this.workActions.includes(this.workAction);
        },
        get guidingCash() { return this.writingWork && !!this.cashInputs && !this.cashText; },
        get canAttach() { return !this.workAction && this.canSend && this.actions.includes('media.prepare'); },
        get canSend() {
            if (this.workAction) return this.writingWork;
            return this.phase === 'idle' && !this.preview
                && (this.actions.length > 0 || (this.supports('ask') && this.profile.metrics.length > 0));
        },
        get recovering() { return ['pending', 'unreadable', 'recordPending', 'recordUnreadable'].includes(this.phase); },
        get canOpenPrivacy() {
            return !this.profile && this.recovering && this.privacyAvailable;
        },
        get withdrawalOnly() {
            return this.phase !== 'idle' || !config.enabled || !config.profiles;
        },
        get canManage() {
            return this.profile && !this.busy && !this.preview && !this.media.loading && !this.media.recording
                && !this.media.file && (this.recovering || (!this.workAction && ['idle', 'blocked'].includes(this.phase)));
        },
        get canResume() {
            return this.canSend && this.canManage && !this.message.trim() && this.actions.includes(saleAction)
                && this.supports('handoff') && this.supports('resume');
        },
        get canReview() { return ['review', 'retry'].includes(this.phase); },
        get hasReview() { return this.card?.kind === 'review' && this.canReview; },
        get canEdit() { return !this.busy && this.phase === 'review'; },
        get ready() { return this.canReview && !this.edit && !this.busy && this.storageReady; },
        get terminal() { return ['cancelled', 'committed', 'rejected', 'recordSaved', 'recordCancelled', 'recordRejected'].includes(this.phase); },
        get paymentReversed() { return this.card?.kind === 'receipt' && this.documentStatus === 'reversed'; },
        get canCancel() {
            return ['review', 'choice', 'stale', 'replace', 'handoffLost'].includes(this.phase)
                || (!!saved && ['refresh', 'retry'].includes(this.phase));
        },
        get canRefresh() { return !this.workAction && ['refresh', 'stale'].includes(this.phase) && this.actions.includes(saleAction); },
        get absentSale() {
            if (this.phase !== 'refresh' || !this.canRefresh || !saved) return null;
            return { total: saved.total, currency: saved.currency, dispatched: saved.dispatched };
        },
        get isWide() { return (this.workAction && this.canReview) || this.hasReview || this.phase === 'committed'; },

        init() {
            // Event handlers run on transient Alpine templates. Keep the
            // owning element, then resolve the current target after rendering.
            root = this.$el;
            globalThis.document?.addEventListener?.('visibilitychange', loseVisibility);
            viewport = () => {
                const visual = window.visualViewport;
                const height = visual?.height ?? window.innerHeight;
                this.$el.toggleAttribute('data-short', height < 480);
                this.$el.style.setProperty('--aw-height', height + 'px');
                this.$el.style.setProperty('--aw-offset', (visual?.offsetTop ?? 0) + 'px');
            };
            if (config.full) this.launch();
        },
        async launch(trigger) {
            if (this.open) return;
            // Pointer activation does not focus buttons in every browser. Give
            // the shared dialog the actual trigger to restore after trap teardown.
            if (!config.full && trigger?.matches?.('.aw-trigger')) trigger.focus({ preventScroll: true });
            this.open = true;
            viewport();
            window.visualViewport?.addEventListener('resize', viewport);
            window.visualViewport?.addEventListener('scroll', viewport);
            window.addEventListener('resize', viewport);
            await this.start();
        },
        close() {
            if (['statementRead', 'staffSearch', 'alias', 'balanceRead'].includes(this.busy)) this.invalidate();
            if (this.busy) return;
            this.open = false;
            this.clearCash();
            if (this.phase === 'recordSaved') {
                this.resetRecords();
                this.phase = 'idle';
            }
            this.resetProfiles();
            this.media.clear();
            this.detach();
        },
        goBack(event) {
            if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (history.length > 1 && document.referrer && new URL(document.referrer).origin === location.origin) {
                event.preventDefault();
                history.back();
            }
        },
        detach() {
            window.visualViewport?.removeEventListener('resize', viewport);
            window.visualViewport?.removeEventListener('scroll', viewport);
            window.removeEventListener('resize', viewport);
        },
        destroy() {
            globalThis.document?.removeEventListener?.('visibilitychange', loseVisibility);
            this.invalidate();
            this.detach();
        },
        invalidate() {
            epoch++;
            salesTurn = customerTurn = null;
            this.clearCash();
            this.resetRecords();
            this.resetProfiles();
            clearTimeout(timer);
            this.media.clear();
            handoffRequest = command = parent = saved = activeLookup = null;
            this.attemptCount = this.attemptPosition = 0;
            this.lines = [];
            this.message = this.error = this.busy = '';
            this.edit = this.card = null;
            this.documentStatus = null;
            this.actions = this.workActions = [];
            this.workAction = lastStatement = '';
            replacement = null;
            this.context = null;
            this.phase = 'blocked';
        },
        focusResult(block = this.terminal ? 'center' : 'nearest') {
            const token = epoch;
            this.$nextTick?.(() => {
                const reveal = () => {
                    if (!active(token)) return;
                    const target = root ? root.querySelector('.aw-feedback') : this.$refs.result;
                    if (!target || target.isConnected === false) return;
                    target.focus({ preventScroll: true });
                    target.scrollIntoView({ block, behavior: 'instant' });
                };
                // Let the review unmount and the live result replace the progress
                // label before measuring it above the fixed phone navigation.
                const view = root?.ownerDocument?.defaultView;
                if (this.terminal && view?.requestAnimationFrame) view.requestAnimationFrame(reveal);
                else reveal();
            });
        },
        async run(name, work) {
            if (this.busy) return;
            salesTurn = customerTurn = null;
            const token = ++epoch;
            this.busy = name;
            this.notice = '';
            this.error = '';
            try {
                await work(token);
            } catch (error) {
                if (!active(token)) return;
                const code = userErrors.has(error.message) ? error.message : 'UNAVAILABLE';
                // A refused or lost correction may be edited in the same workspace.
                // Only a new server review can make it approvable again.
                if (['STOPPED', 'STALE_REVIEW', 'CONFLICT'].includes(code)) this.clearCash();
                if (code === 'STALE_REVIEW' && name === 'turn') {
                    this.media.uploaded = null;
                    this.clearPreview();
                }
                if (code === 'DENIED_WITHOUT_DATA') {
                    this.invalidate();
                    if (name === 'balanceRead') {
                        // A changed match set and revoked access are indistinguishable.
                        // Clear private state and require rediscovery before another ask.
                        this.phase = 'unavailable';
                        this.error = 'balance_changed';
                        this.focusResult();
                        return;
                    }
                } else if (this.inRecords && name !== 'capabilities') {
                    if (code === 'STOPPED' && !this.recovering) {
                        this.pauseRecord();
                    } else if (code === 'STALE_REVIEW' && this.phase === 'recordReview') {
                        this.phase = 'recordStale';
                    }
                    if (this.phase === 'recordEdit' && this.recordProblem) {
                        this.focusRecordField();
                    } else this.focusResult();
                } else if (code === 'STOPPED') {
                    this.resetStatements();
                    this.resetRecords();
                    this.clearPreview();
                    this.unfinished = null;
                    this.message = '';
                    this.lines = [];
                    this.media.clear();
                    this.actions = this.workActions = [];
                    lastStatement = '';
                    if (!saved) this.workAction = '';
                    this.phase = saved ? 'pending' : 'blocked';
                    this.card = this.edit = parent = command = null;
                    this.documentStatus = null;
                } else if (saved) {
                    if (name === 'revise' || name === 'cancel' || code === 'STALE_REVIEW' || code === 'CONFLICT') command = null;
                    // A refused refresh leaves the proven-absent parent available
                    // for targeted cancellation. A lost reply needs a fresh lookup.
                    const refused = name === 'revise' && !this.workAction && this.phase === 'refresh'
                        && ['STALE_REVIEW', 'CANNOT_PREPARE'].includes(code);
                    if (!refused) this.phase = 'pending';
                } else if (name === 'capabilities') {
                    // Missing discovery is not a revocation. Keep unfinished work
                    // out of the view until the exact action is granted again.
                    this.recordActions = [];
                    if (!['UNAVAILABLE', 'RATE_LIMITED'].includes(code) || !this.suspendRecord()) this.resetRecords();
                    this.resetProfiles();
                    this.actions = this.workActions = [];
                    if (this.workAction) this.message = '';
                    this.workAction = lastStatement = '';
                    this.lines = [];
                    this.card = this.edit = parent = null;
                    this.documentStatus = null;
                    this.phase = 'unavailable';
                } else if (this.phase !== 'handoffLost' && ['revise', 'cancel'].includes(name)) {
                    // A lost edit may already have invalidated the old action.
                    this.phase = 'stale';
                    this.edit = null;
                }
                this.error = code;
                if (saved || name === 'sharing') this.focusResult();
            } finally {
                if (active(token)) this.busy = '';
            }
        },
        // The two encrypted stores retain independent keys and validation. Only
        // the counts cross the boundary until the merchant selects a neighbour.
        async showAttempts(token, page, record = false) {
            const count = page?.count ?? 1;
            const other = record ? await store.count?.() : await this.recordCount();
            if (!active(token)) return;
            cashCount = record ? other ?? 0 : count;
            this.attemptCount = count + (other ?? 0);
            this.attemptPosition = (record ? cashCount : 0) + (page?.position ?? 1);
        },
        async loadAttempt(token, direction = 0, fromEnd = false) {
            const page = store.browse ? await store.browse(saved, direction, fromEnd) : { saved: saved ?? await store.read() };
            if (!active(token)) return;
            const pending = page.saved;
            if (pending) check(pending.company_id === config.company, 'DENIED_WITHOUT_DATA');
            if (!pending && !page.damaged) {
                this.attemptCount = this.attemptPosition = cashCount = 0;
                return;
            }
            await this.showAttempts(token, page);
            if (!active(token)) return;
            if (page.damaged || pending.client_event_id !== saved?.client_event_id) {
                // Approval, draft and privacy controls never travel between attempts.
                this.clearCash();
                clearTimeout(timer);
                this.resetRecords();
                this.resetProfiles();
                this.media.clear();
                this.card = this.edit = this.documentStatus = parent = command = activeLookup = null;
                this.lines = [];
                this.actions = this.workActions = [];
                this.message = this.workAction = lastStatement = '';
                replacement = null;
            }
            saved = pending;
            if (page.damaged) {
                this.storageReady = false;
                this.phase = 'unreadable';
            }
        },
        async moveAttempt(direction) {
            if (this.busy || !this.canBrowseAttempts || (!saved && !this.inRecords && this.phase !== 'unreadable') || ![-1, 1].includes(direction)
                || this.attemptPosition + direction < 1 || this.attemptPosition + direction > this.attemptCount) return;
            return this.run('recovery', async token => {
                const wasRecord = this.inRecords;
                if (this.attemptPosition + direction > cashCount) {
                    if (await this.recoverRecord(token, wasRecord ? direction : 0) && active(token)) {
                        this.clearCash();
                        clearTimeout(timer);
                        this.media.clear();
                        this.card = this.edit = this.documentStatus = saved = parent = command = activeLookup = null;
                        lastStatement = '';
                        replacement = null;
                    }
                    return;
                }
                await this.loadAttempt(token, wasRecord ? 0 : direction, wasRecord);
                if (!active(token)) return;
                if (saved) this.phase = 'pending';
                this.focusResult();
            });
        },
        async start() {
            return this.run('capabilities', async token => {
                this.clearCash();
                this.resetStatements();
                try {
                    store ??= services.store ?? recoveryStore(config.key);
                    await this.loadAttempt(token);
                    if (active(token) && !saved && this.phase !== 'unreadable' && await this.recoverRecord(token)) return;
                } catch (error) {
                    if (!active(token)) return;
                    if (error.message === 'DENIED_WITHOUT_DATA') throw error;
                    this.storageReady = false;
                }
                if (!active(token)) return;
                if (saved || this.phase === 'unreadable') {
                    if (saved) this.phase = 'pending';
                    this.focusResult();
                    return;
                }
                if (this.pausePostingIfDisabled()) return;
                if (!config.enabled || !config.records || !this.storageReady) {
                    if (this.retainRecordAttempt()) return;
                    // Discovery will not run. A prior review cannot outlive its
                    // access check just because an unrelated read remains available.
                    this.resetRecords();
                    if (this.inRecords) this.phase = 'idle';
                }
                if ((config.profiles || config.privacy) && ['idle', 'blocked', 'unavailable'].includes(this.phase)) {
                    try {
                        await this.loadProfiles(token);
                    } catch (error) {
                        // An older server may only implement the primary protocol.
                        if (!['NOT_FOUND', 'UNSUPPORTED_VERSION'].includes(error.message)) throw error;
                        this.resetProfiles();
                    }
                    if (!active(token)) return;
                }
                if (!config.enabled) {
                    this.phase = 'blocked';
                    return;
                }
                if (config.statements === true && ['idle', 'blocked', 'unavailable'].includes(this.phase) && !this.workAction) {
                    await this.loadStatements(token);
                    if (!active(token)) return;
                }
                await this.negotiate(token);
                if (config.records === true && this.storageReady && active(token)) {
                    const result = await this.loadRecords(token);
                    if (!active(token) || result === 'paused') return;
                    if (this.recordAction && !this.recordActions.includes(this.recordAction)) throw Error('DENIED_WITHOUT_DATA');
                }
                if (config.workflows === true && this.storageReady && active(token)) {
                    await this.loadWorkflows(token);
                    if (!active(token)) return;
                    if (this.workAction && !this.workActions.includes(this.workAction)) {
                        throw Error('DENIED_WITHOUT_DATA');
                    }
                }
                if (['unavailable', 'blocked'].includes(this.phase)) this.phase = 'idle';
                if (this.phase === 'idle' && !this.canSend && !this.workActions.length && !this.newRecordActions().length
                    && !this.statementMetrics.length && !this.supports('consent') && !this.supports('forget')) this.phase = 'blocked';
                if (!config.full && this.canSend) this.$nextTick?.(() => this.$refs.composer?.focus());
            });
        },
        async negotiate(token) {
            this.saleHandoff = false;
            this.actions = [];
            let result;
            try {
                result = await call(token, 'capabilities', { protocol_version: 1, card_versions: [1] });
            } catch (error) {
                if ((this.profile || this.statementMetrics.length || config.workflows === true || config.records === true) && !saved && (!parent || parent.kind === 'work_review')
                    && ((error.status === 503 && error.message === 'STOPPED')
                        || (error.status === 403 && error.message === 'DENIED_WITHOUT_DATA'))) {
                    this.lines = [];
                    this.media.clear();
                    this.unfinished = null;
                    return;
                }
                if (active(token) && !saved) this.resetProfiles();
                throw error;
            }
            const { card } = result;
            check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
            this.saleHandoff = result.saleHandoff === true;
            this.actions = card.actions.filter(action => ['record.balance', 'media.prepare'].includes(action)
                || (action === saleAction && this.storageReady));
            check(this.actions.some(action => action !== 'media.prepare'), this.storageReady ? 'UNSUPPORTED_VERSION' : 'storage');
            if (this.card?.kind === 'review' || this.card?.kind === 'choice') {
                check(this.actions.includes(saleAction), 'DENIED_WITHOUT_DATA');
            }
        },
        async loadWorkflows(token) {
            this.workActions = [];
            let result;
            try {
                result = await call(token, 'workflows/capabilities', { protocol_version: 1, ...workflowVersion });
            } catch (error) {
                if (['NOT_FOUND', 'UNSUPPORTED_VERSION', 'STOPPED'].includes(error.message)
                    || (error.status === 403 && error.message === 'DENIED_WITHOUT_DATA')) return;
                throw error;
            }
            const { card } = result;
            check(validWorkflow(card, 'Workflows'));
            check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
            this.workActions = card.actions;
        },
        clearCash() {
            this.cashInputs = null;
            this.cashField = '';
            this.cashText = false;
        },
        focusCash(field = 'amount') {
            this.$nextTick?.(() => this.$refs.cashForm?.querySelector('#aw-cash-' + field)?.focus());
        },
        resetCash() {
            if (this.busy || !this.writingWork || !this.storageReady) return;
            this.clearCash();
            this.cashInputs = cashDraft();
            this.error = '';
            this.focusCash();
        },
        reviewCash() {
            if (this.busy || this.composing || !this.cashInputs || this.cashText || this.phase === 'pending') return;
            if (!this.writingWork || !this.storageReady || !config.enabled || !config.workflows) return this.clearCash();
            const { text, field } = composeCash(this.workAction, this.cashInputs, config.locale);
            this.cashField = field ?? '';
            if (field) return this.focusCash(field);
            return this.prepareWork(text, this.workAction, true);
        },
        get taskMenu() { return groupTasks(this.newRecordActions(), this.workActions, this.statementMetrics); },
        taskLabel({ action, kind }) {
            if (kind === 'statement') return this.labels.statementTitle[action];
            if (kind === 'work') return this.labels.work[action].title;
            return this.labels.records[action];
        },
        openTask({ action, kind }) {
            salesTurn = customerTurn = null;
            if (kind === 'statement') this.chooseStatement(action);
            else if (kind === 'work') this.chooseWork(action);
            else if (kind === 'record') this.chooseRecord(action);
        },
        chooseWork(action) {
            if (this.busy || this.phase !== 'idle' || this.message.trim() || this.preview || this.media.file
                || this.media.loading || this.media.recording || (action && !this.workActions.includes(action))) return;
            salesTurn = customerTurn = null;
            this.workAction = action;
            this.error = '';
            if (action) return this.resetCash();
            this.clearCash();
            this.$nextTick?.(() => this.$refs.composer?.focus());
        },
        editWork() {
            if (this.busy || !this.workAction || !this.canReview || !parent) return;
            this.phase = 'replace';
            if (!lastStatement && this.writingWork) {
                this.cashInputs = cashDraft(parent.terms);
                this.focusCash();
                return;
            }
            this.message = lastStatement;
            this.$nextTick?.(() => this.$refs.composer?.focus());
        },
        prepareWork(text, action = this.workAction, guided = false) {
            const previous = parent ?? saved;
            if (this.busy || !this.storageReady || !this.workActions.includes(action)) return;
            if (this.workAction) {
                if (!this.writingWork || action !== this.workAction || (this.phase !== 'idle' && !previous)) return;
            } else if (this.phase !== 'idle' || previous) return;
            const verb = previous ? 'revise' : 'prepare';
            return this.run(verb, async token => {
                const body = { ...mutation(), ...workflowVersion, ...(previous ? references(previous) : {}), text };
                // Reuse the key for an identical lost preparation, never for edited text.
                const fingerprint = await digest({ action, ...body, request_key: null });
                if (!active(token)) return;
                if (replacement?.fingerprint === fingerprint) body.request_key = replacement.key;
                replacement = { fingerprint, key: body.request_key };
                const { card, time, shopDate } = await call(token, 'workflows/' + verb, body);
                await checkWorkReview(card, config, action, previous, text, time, shopDate);
                if (!active(token)) return;
                if (saved) await this.finishAttempt();
                if (!active(token)) return;
                replacement = null;
                this.workAction = action;
                this.clearCash();
                lastStatement = guided ? '' : text;
                this.message = '';
                this.present(Object.freeze(card));
            });
        },
        async sendMessage() {
            if (this.busy || !this.canSend || this.composing || this.media.loading || this.media.recording) return;
            const text = this.message.trim();
            const file = this.media.file;
            if ((!text && !file) || (file && (!this.canAttach || text))) return;
            const forget = !file && forgetCommand(text);
            if (forget) {
                salesTurn = customerTurn = null;
                return this.handleForget(forget);
            }
            this.clearAlias();
            // Only the immediately preceding visible typed read can supply context.
            const previous = salesTurn, customer = customerTurn;
            salesTurn = customerTurn = null;
            const guidance = !file && salePrompt(text);
            if (guidance) {
                this.error = guidance;
                this.focusResult('start');
                return;
            }
            const visibleAtStart = visibilityEpoch;
            const eligible = !file && !globalThis.document?.hidden && this.followUps === true && config.profiles && company && actor
                && company === config.company && actor === config.actor && proof === config.proof
                && this.phase === 'idle' && !this.context && !this.workAction && !this.card && !parent && !saved
                && !this.recordForm && !this.recordCard && this.supports('ask') && this.profile.metrics.includes('sales.summary');
            const english = /^same as last month but after returns[?؟]?$/iu.test(text);
            if (!file && (english || /^نفس الشي الشهر الماضي بعد المرتجعات[?؟]?$/u.test(text))) {
                const latest = this.lines.at(-1);
                const age = previous ? elapsed() - previous.tick : NaN;
                // Some monotonic clocks pause while the device sleeps. Either clock can expire a turn.
                const wallAge = previous ? Date.now() - previous.wall : NaN;
                if (eligible && previous && Math.min(age, wallAge) >= 0 && Math.max(age, wallAge) < 1_200_000
                    && latest === previous.line) {
                    const currency = previous.currency;
                    const resolved = english
                        ? `Sales last month${currency ? ' in ' + currency : ''} after returns`
                        : `كم بعنا الشهر الماضي${currency ? ' ' + currency : ''} بعد المرتجعات؟`;
                    return this.run('turn', async token => {
                        const reply = await this.profileCall(token, 'ask', { text: resolved }, true);
                        check(reply.card.metric === 'sales.summary');
                        return this.showReply(token, reply, resolved);
                    });
                }
                this.error = 'follow_up_guidance';
                this.focusResult('start');
                return;
            }
            // Keep recipient details out of questions, drafts and workflow revisions.
            const localText = text.normalize('NFKC').replace(/[\u0640\u064B-\u065F\u200B-\u200F]/gu, '');
            if (!file && /^(?:طيب )?(?:ابعتله|إبعتله|ابعثله|ابعت له|ابعث له) كشف الشهر الماضي[.!]?$/.test(localText)) {
                const current = () => {
                    const age = elapsed() - customer.tick, wallAge = Date.now() - customer.wall;
                    return customer.line === this.lines.at(-1) && !globalThis.document?.hidden && visibleAtStart === visibilityEpoch
                        && company && actor && company === config.company && actor === config.actor && proof === config.proof
                        && Math.min(age, wallAge) >= 0 && Math.max(age, wallAge) < 1_200_000;
                };
                if (customer && current()
                    && this.phase === 'idle' && !this.context && !this.workAction && config.statementReview
                    && this.statementMetrics.includes('customers.statement') && this.statementDate) {
                    this.message = '';
                    this.chooseStatement('customers.statement');
                    if (this.statementForm) return this.previousCustomerStatement(customer.line, current);
                }
                this.error = 'share_guidance';
                return;
            }
            const statement = /\bstatements?\b|كشف|كشوف|بيانا?\s+ل?(?:ال|ل)?حساب/iu.test(localText);
            const shareIntent = /\b(?:re-?send|send|share|email|mail|forward|deliver|whats\s*app|text|link|sharing|sending)\b|بعت|بعث|رسل|رسال|شارك|مشاركة|واتس|رابط|تحويل|^حول\s+/iu.test(localText);
            if (!file && !statement && (shareIntent || /[إا]لى\s/u.test(localText)) && /بيانات\s+ل?(?:ال|ل)?حساب/u.test(localText)) {
                this.error = 'share_guidance';
                this.focusResult('start');
                return;
            }
            if (!file && statement) {
                // Classify only the local destination. Unknown wording must never fall through to chat.
                const customer = /\bcustomers?\b|زبون|عميل/iu.test(localText);
                const question = /[?؟]|^(?:how|what|where|why|when|who)\b|^(?:كيف|لماذا|هل|متى|كم|وين)\s/iu.test(localText);
                const sharing = !question && shareIntent;
                const other = /\b(?:vendors?|suppliers?|payroll|employees?|staff|banks?|banking|salary|wages?|credit (?:card|union)|cash|profit|income|tax)\b|موظف|مورد|رواتب|راتب|بنك|مصرف|صندوق|ضريب/iu.test(localText);
                if (customer && !other && (!sharing || config.statementReview)
                    && this.phase === 'idle' && !this.workAction && !this.context
                    && this.statementMetrics.includes('customers.statement')) {
                    this.message = '';
                    this.chooseStatement('customers.statement');
                    if (this.statementForm) {
                        this.sharingStatement = sharing;
                        if (sharing && config.sharing === true) return this.discoverSharing();
                        return;
                    }
                    this.message = text;
                }
                this.error = sharing ? 'share_guidance' : 'statement_unavailable';
                this.focusResult('start');
                return;
            }
            if (!file && this.phase === 'idle' && !this.workAction && !this.context && this.supports('ask')
                && this.profile.metrics.includes('inventory.expiry')
                && /^(?:قديش قرب ينتهي|what expires soon|how much is expiring soon)[?؟]?$/iu.test(text)) {
                this.error = 'expiry_guidance';
                this.focusResult('start');
                return;
            }
            if (!file && this.phase === 'idle' && !this.workAction && !this.context
                && /^(?:شيك +(?:آجل|اجل|مؤجل)|post[ -]?dated +(?:cheque|check))(?:\s|[?؟]|$)/iu.test(text)) {
                this.error = 'cheque_guidance';
                this.focusResult('start');
                return;
            }
            const payroll = !file && payrollInstruction(this.message);
            if (payroll) {
                if (payroll.amount && company && actor && company === config.company && actor === config.actor
                    && proof === config.proof && this.phase === 'idle' && !this.workAction && !this.context && !this.card
                    && !parent && !saved && !this.recordForm && !this.recordCard
                    && !this.unfinished?.length && !this.edit && !this.cashInputs && !this.attemptCount) {
                    const original = this.message;
                    this.message = '';
                    this.chooseRecord('employee.advance');
                    if (this.phase === 'recordEdit') {
                        this.recordForm.amount = payroll.amount;
                        this.advanceName = payroll.name;
                        return;
                    }
                    this.message = original;
                }
                this.error = 'advance_guidance';
                this.focusResult('start');
                return;
            }
            if (this.phase === 'idle' && !file && !this.workAction && !this.context && !this.card && !parent && !saved
                && config.workflows === true && this.storageReady && this.workActions.length) {
                const action = cashInstruction(text);
                if (action && this.workActions.includes(action)) return this.prepareWork(text, action);
            }
            if (this.workAction) return this.prepareWork(text);
            return this.run('turn', async token => {
                if (!file && this.supports('ask')) {
                    const fields = this.context ? { text, context_ref: this.context.ref } : { text };
                    const choices = this.balanceEnabled && !this.context && !this.workAction && this.actions.includes('record.balance');
                    const reply = await this.profileCall(token, 'ask', fields, false, choices ? true : null);
                    if (reply.card.kind === 'balance_choices') {
                        check(choices);
                        return this.showBalanceChoices(reply, text);
                    }
                    await this.showReply(token, reply, text, null, visibleAtStart);
                    if (eligible && visibleAtStart === visibilityEpoch && active(token) && reply.card.kind === 'insight' && reply.card.metric === 'sales.summary') {
                        const match = /^(?:sales this month(?: in ([a-z]{3}))?|كم بعنا هالشهر(?: ([a-z]{3}))?)[?؟]?$/i.exec(text);
                        const currency = (match?.[1] ?? match?.[2])?.toUpperCase();
                        if (match && (!currency || ['ILS', 'USD', 'JOD', 'EUR'].includes(currency))) {
                            salesTurn = { tick: elapsed(), wall: Date.now(), line: this.lines.at(-1), currency };
                        }
                    }
                    return;
                }
                const body = { ...mutation(), input: { kind: 'text', text } };
                if (file) {
                    const audio = file.type.startsWith('audio/');
                    check(this.allowsMedia(audio ? 'audio' : 'vision'), 'media_invalid');
                    if (this.media.uploaded) return this.reviewMedia(token, this.media.uploaded, audio);
                    const permit = await call(token, 'media/prepare', {
                        ...mutation(), content_type: file.type, byte_count: file.size,
                    });
                    check(permit.card.expires_at > permit.time);
                    body.input = await upload(file, permit.card);
                    if (!active(token)) return;
                    if (config.profiles) {
                        this.media.uploaded = body.input;
                        return this.reviewMedia(token, body.input, audio);
                    }
                }
                if (this.context) body.context_ref = this.context.ref;
                const sent = file ? this.labels[file.type.startsWith('audio/') ? 'voice' : 'photo'] : text;
                await this.showReply(token, await call(token, 'turn', body), sent);
            });
        },
        visibilityVersion() { return visibilityEpoch; },
        async showReply(token, { card, time, history }, sent, accountCode = null, visible = null) {
            if (!active(token)) return;
            if (card.kind === 'insight') {
                check(this.profile.metrics.includes(card.metric) && card.as_of <= time);
            } else {
                await checkCard(card, config, this.actions);
                if (!active(token)) return;
                if (card.kind === 'answer') check(card.as_of <= time);
            }
            const answer = ['answer', 'insight'].includes(card.kind) ? card : null;
            if (history) {
                check(answer?.metric === 'record.balance' && (!accountCode || history.code === accountCode));
                accountCode = history.code;
            }
            this.lines = [...this.lines.slice(-7), { text: sent, answer, accountCode, ...(history && { payment: history.date }) }];
            if (history?.code && visible === visibilityEpoch && !globalThis.document?.hidden) {
                customerTurn = { tick: elapsed(), wall: Date.now(), line: this.lines.at(-1) };
            }
            this.media.clear();
            this.clearPreview();
            this.message = '';
            if (!answer) this.present(card);
            this.$nextTick?.(() => this.$refs.latest?.scrollIntoView({ block: 'nearest' }));
        },
        present(card) {
            clearTimeout(timer);
            parent = card;
            this.card = card;
            this.documentStatus = null;
            this.edit = null;
            this.phase = card.kind === 'work_review' ? 'review' : card.kind;
            this.scheduleExpiry();
            this.focusResult();
        },
        scheduleExpiry() {
            clearTimeout(timer);
            const delay = Date.parse(parent.expires_at) - Date.parse(now());
            if (delay <= 0) {
                this.clearCash();
                this.phase = saved ? 'refresh' : 'stale';
                if (this.workAction && !this.message) this.message = lastStatement;
                this.edit = null;
                return;
            }
            timer = setTimeout(() => {
                if (!this.busy && (this.canReview || this.phase === 'choice')) this.scheduleExpiry();
            }, Math.min(delay, 2147483647));
            timer.unref?.();
        },
        beginEdit(field, line = null) {
            if (!this.canEdit || this.edit || (field === 'unit_price' && !config.canChangePrice)) return;
            this.error = '';
            this.edit = { field, line, value: field === 'correction' ? '' : (line ?? this.card.terms)[field] };
            this.$nextTick?.(() => {
                this.$refs.amount?.focus();
                this.$refs.amount?.select();
            });
        },
        applyEdit() {
            if (!this.edit || !this.canEdit) return;
            const { field, line, value } = this.edit;
            try {
                if (field === 'correction') {
                    const change = saleCorrection(value, this.card.terms, config.canChangePrice);
                    if (change) return this.revise(change);
                    this.error = salePrompt(value, true) ?? 'sale_unclear';
                    if (this.error === 'sale_credit_review' && this.canSwitchToCredit()) this.error = 'sale_credit_offer';
                    this.$refs?.amount?.focus();
                    return;
                }
                const change = { kind: 'set_' + field, [field]: decimalInput(value, field, this.card.terms.total) };
                if (line) change.line_ref = line.line_ref;
                return this.revise(change);
            } catch (error) {
                this.error = error.message;
                this.$refs?.amount?.focus();
            }
        },
        async revise(change) {
            if (this.busy || this.workAction) return;
            const refresh = change.kind === 'refresh';
            if (refresh ? !this.canRefresh : !['review', 'choice'].includes(this.phase)) return;
            const previous = parent ?? saved;
            if (!previous) return;
            if (!refresh && previous.expires_at <= now()) return this.scheduleExpiry();
            if (change.kind === 'choose') {
                const choices = previous.options ?? previous.terms.lines.map(line => line.offer).filter(Boolean);
                if (!choices.some(choice => choice.choice_ref === change.choice_ref)
                    || (previous.terms && !config.canChangePrice)) return;
            }
            return this.run('revise', async token => {
                const body = { ...mutation(), ...references(previous), change };
                const { card } = await call(token, 'revise', body);
                await checkCard(card, config, this.actions, previous, change);
                if (!active(token)) return;
                if (saved) await this.finishAttempt();
                if (active(token)) this.present(card);
            });
        },
        async switchCredit(click) {
            const retry = this.phase === 'handoffLost';
            if (this.busy || !click?.isTrusted || click.type !== 'click' || !this.canSwitchToCredit() || this.workAction
                || !parent || parent.kind !== 'review' || saved || (!retry && (this.phase !== 'review'
                    || this.edit?.field !== 'correction' || salePrompt(this.edit.value, true) !== 'sale_credit_review'))) return;
            if (!retry && parent.expires_at <= now()) return this.scheduleExpiry();
            if (!retry) handoffRequest = { ...mutation(), ...references(parent), review_digest: parent.review_digest };
            if (!handoffRequest) return;
            clearTimeout(timer);
            return this.run('revise', async token => {
                // Once sent, even a lost response must take the old approval out of use.
                this.phase = 'handoffLost';
                this.edit = this.card = null;
                const result = await call(token, 'sale-handoff', handoffRequest);
                const { card, time, documentStatus } = result;
                if (card.kind === 'receipt') {
                    check(valid(card, 'Receipt') && card.company_id === config.company && card.posted_at <= time
                        && card.operation_ref === parent.operation_ref && card.invoice_id !== card.payment_id
                        && card.review_digest === parent.review_digest && ['posted', 'reversed'].includes(documentStatus)
                        && ['currency', 'minor_units', 'total', 'cash_received', 'due'].every(key => card[key] === parent.terms[key]));
                    this.documentStatus = documentStatus;
                    this.card = card;
                    this.phase = 'committed';
                    this.focusResult();
                } else {
                    await this.acceptSaleDraft(token, result, parent, handoffRequest.request_key);
                }
                if (active(token)) handoffRequest = parent = null;
            });
        },
        async cancel() {
            const previous = saved ?? parent;
            if (this.busy || !this.canCancel || !previous) return;
            return this.run('cancel', async token => {
                const { card, started, time, documentStatus } = await call(token, endpoint('cancel', previous), {
                    ...mutation(), ...(this.workAction ? workflowVersion : {}), ...references(previous),
                });
                if (this.workAction && card.kind === 'work_receipt') {
                    if (saved) check(saved.dispatched <= started && started <= time && originalWorkReceipt(saved, card, time));
                    check(validWorkflow(card, 'WorkReceipt') && card.company_id === config.company
                        && card.operation_ref === previous.operation_ref && card.review_digest === previous.review_digest
                        && card.posted_at <= time);
                    await checkWorkflow(card, previous.action);
                    if (!active(token)) return;
                    this.documentStatus = documentStatus;
                    this.card = card;
                    this.phase = 'committed';
                } else if (!this.workAction && card.kind === 'receipt') {
                    if (saved) {
                        check(saved.dispatched <= started && started <= time && originalSaleReceipt(saved, card, time));
                    } else {
                        // Before our own dispatch, only the authorized endpoint
                        // knows the identifiers of a concurrent approval.
                        check(previous.terms && card.company_id === config.company && card.posted_at <= time
                            && card.operation_ref === previous.operation_ref && card.invoice_id !== card.payment_id
                            && card.review_digest === previous.review_digest
                            && ['currency', 'minor_units', 'total', 'cash_received', 'due']
                                .every(key => card[key] === previous.terms[key]));
                    }
                    this.documentStatus = documentStatus ?? null;
                    this.card = card;
                    this.phase = 'committed';
                } else {
                    check(this.workAction ? validWorkflow(card, 'Cancelled') : valid(card, 'Cancelled'));
                    check(Object.entries(references(previous)).every(([key, value]) => card[key] === value));
                    this.phase = 'cancelled';
                    this.card = null;
                    this.documentStatus = null;
                }
                if (saved) await this.finishAttempt();
                if (!active(token)) return;
                this.message = lastStatement = '';
                this.clearCash();
                replacement = null;
                handoffRequest = parent = this.edit = null;
                clearTimeout(timer);
                this.focusResult();
            });
        },
        async approve(ref) {
            if (!this.ready || !parent || ref !== parent.review_ref) return;
            if (this.workAction ? parent.kind !== 'work_review' || !this.workActions.includes(parent.action) || parent.action !== this.workAction
                : !this.actions.includes(saleAction)) return;
            if (parent.expires_at <= now()) return this.scheduleExpiry();
            return this.run('confirm', async token => {
                if (this.workAction) {
                    check(validWorkflow(parent, 'WorkReview'));
                    check(parent.company.id === config.company && parent.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
                    await checkWorkflow(parent, this.workAction);
                    if (!active(token)) return;
                }
                const firstAttempt = this.phase === 'review';
                if (firstAttempt) {
                    const draft = await confirmation(parent);
                    if (!active(token)) return;
                    const proof = evidence(draft, parent, now());
                    let page;
                    try {
                        page = await store.save(proof);
                    } catch {
                        throw Error('storage');
                    }
                    if (!active(token)) return;
                    saved = proof;
                    command = draft;
                    await this.showAttempts(token, page);
                    if (!active(token)) return;
                }
                check(command && saved);
                this.phase = 'pending';
                clearTimeout(timer);
                if (this.workAction && parent.expires_at <= now()) {
                    // No network dispatch occurred. A previous attempt still needs its proof.
                    if (firstAttempt) await this.finishAttempt();
                    if (active(token)) this.scheduleExpiry();
                    return;
                }
                const result = await call(token, endpoint('confirm', saved), command);
                await this.receive(result, command, token);
            });
        },
        async checkStatus() {
            if (this.busy || !saved || this.phase !== 'pending') return;
            return this.run('status', async token => {
                const request = lookup(saved);
                activeLookup = request.lookup_id;
                const result = await call(token, endpoint('status', saved), request);
                if (active(token)) await this.receive(result, request, token);
            });
        },
        async receive({ card, started, time, documentStatus }, request, token) {
            if (!active(token) || !saved || this.terminal || (request.lookup_id && request.lookup_id !== activeLookup)) return;
            const workAction = saved.workflow_version === 1 ? saved.action : '';
            if (saved.workflow_version === 1 && card.kind === 'work_receipt') {
                check(validWorkflow(card, 'WorkReceipt'));
                await checkWorkflow(card, saved.action);
                if (!active(token)) return;
            }
            const decision = observe(saved, card, {
                requested: started, time, request, active: request.lookup_id ? activeLookup : undefined,
                mayApprove: this.storageReady && config.enabled && (!saved.workflow_version || config.workflows === true),
                retained: Boolean(command && parent && parent.review_ref === saved.review_ref),
            });
            if (decision === 'show_original' || decision === 'stop') {
                this.clearCash();
                await this.finishAttempt();
                if (!active(token)) return;
                this.workAction = workAction;
                this.card = decision === 'show_original' ? card : null;
                this.documentStatus = this.card ? documentStatus ?? null : null;
                this.phase = card.state;
                this.message = lastStatement = '';
                replacement = null;
                parent = null;
            } else if (decision === 'manual_same_request' || decision === 'fresh_review') {
                // Status remains available during a stop. A proof of absence
                // alone cannot restore permission to attempt the sale.
                if (saved.workflow_version === 1) {
                    await this.loadWorkflows(token);
                    if (!active(token)) return;
                    check(this.workActions.includes(saved.action), 'STOPPED');
                } else {
                    await this.negotiate(token);
                    if (!active(token)) return;
                    check(this.actions.includes(saleAction), 'STOPPED');
                }
                this.workAction = workAction;
                this.phase = decision === 'manual_same_request' ? 'retry' : 'refresh';
                if (this.phase === 'retry') this.scheduleExpiry();
                else if (this.workAction && !this.message) this.message = lastStatement;
            } else {
                this.phase = 'pending';
            }
            this.focusResult();
        },
        async finishAttempt() {
            const token = epoch;
            const resolved = saved;
            command = saved = activeLookup = null;
            this.attemptCount = this.attemptPosition = 0;
            try {
                const remaining = await store.forget(resolved);
                const records = await this.recordCount();
                if (active(token)) this.attemptCount = (remaining ?? 0) + records;
            } catch {
                if (active(token)) this.storageReady = false;
            }
        },
        async newConversation() {
            if (this.busy || !this.terminal) return;
            this.resetRecords();
            this.card = null;
            this.documentStatus = null;
            this.workAction = '';
            this.workActions = [];
            this.phase = 'idle';
            this.lines = [];
            await this.start();
        },
    };
}

if (typeof window !== 'undefined') {
    const register = () => window.Alpine.data('assistantWorkspace', workspace);
    if (window.Alpine) register();
    else document.addEventListener('alpine:init', register, { once: true });
}
