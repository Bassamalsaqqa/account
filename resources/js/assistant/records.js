import { payrollAction, payrollAllowed, payrollEnabled, payrollInput, payrollProfile, payrollReversalAction, payrollReversalVersion, payrollVersion } from './record-payroll.js';
import { purchaseReturn, returnAction, returnAllowed, returnInput, returnsEnabled, returnVersion } from './record-returns.js';
import { checkOpeningActions, openingAction, openingInput, openingsEnabled, openingVersion } from './record-openings.js';
import { checkCorrectionActions, correctionAction, correctionInput, correctionVersion, increase, singleWarehouseAction, stockOpeningAction, stockOpeningPosts, stockOpeningsEnabled, stockOpeningVersion } from './record-corrections.js';
import { inventoryVersion, transferAction } from './record-inventory.js';
import { check, checkRecordMenu, digest, staffAction, validRecord } from './protocol.js';
import { recordRecovery } from './record-recovery.js';
import { references } from './sale.js';
import {
    actionDigest, amendmentVersion, blankLine, catalogVersion, checkClock, checkDraftSource, checkRecordReview, checkScope,
    directoryAction, directoryVersion, staffEnabled, staffVersion, draftEdit, draftVersion, emptyForm, event,
    endpoint, matches, mutation, postingAction, postingEnabled, postingVersion, profile, purchaseAction, purchaseVersion, quoteAction, quoteCurrent, quoteVersion, recordRequest, targetProof,
    invoicePosting, receivingAction, receivingEnabled, receivingVersion, updateVersion, verifyResult, version,
} from './record-terms.js';

export function recordControls(config, services, call, active, now, workspace) {
    let store, saved, review, replacement, timer, reviewedAt, verified, target;
    let opened, suspended, invoiceDigest, receivingSource, acknowledgement;
    const inventoryEnabled = () => config.enabled === true && config.records === true && config.inventory === true;
    const correctionsEnabled = () => inventoryEnabled() && config.corrections === true;
    const amendmentsEnabled = () => config.enabled === true && config.records === true
        && config.purchases === true && config.amendments === true;
    const editEnabled = action => purchaseAction(action) ? amendmentsEnabled()
        : config.enabled && config.records && config.drafts === true;
    const storage = () => store ??= recordRecovery(config, services);
    const reselectProfiles = new Set();
    async function discover(token, type) {
        const result = await call(token, endpoint(type, 'capabilities'), type);
        checkClock(result);
        check(validRecord(result.card, 'Capabilities') && matches(result.card, type));
        checkScope(result.card, config);
        if (result.reselection === true) reselectProfiles.add(type);
        else reselectProfiles.delete(type);
        return result;
    }
    async function discoverMenu(token, types) {
        const profiles = types.map(type => endpoint(type, 'capabilities').split('/')[0]);
        const result = await call(token, 'records/menu', { ...version, menu_version: 1, profiles });
        checkClock(result);
        checkRecordMenu(result.card, profiles);
        for (const card of result.card.cards) checkScope(card, config);
        return result;
    }
    const draftAction = action => draftEdit(action) ? action
        : action === 'purchase.draft' ? 'purchase.edit'
        : action === 'sale.draft' ? 'sale.edit' : action === 'quotation.draft' ? 'quotation.edit' : '';
    const form = ui => workspace() ? workspace().querySelector('.aw-record-form') : ui.$refs.recordFields;
    const focus = ui => ui.$nextTick?.(() => {
        const target = (workspace() ?? ui.$root)?.querySelector?.('.aw-records h2') ?? ui.$refs.recordTitle;
        if (!target || target.isConnected === false) return;
        const pane = target.closest('.aw-records');
        if (pane) pane.scrollTop = 0;
        target.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'nearest' });
    });
    const focusAction = (ui, action) => ui.$nextTick?.(() => {
        const choices = (workspace() ?? ui.$root)?.querySelectorAll?.('[data-record-action]') ?? [];
        const usable = button => !button.disabled && ui.recordActions.includes(button.dataset.recordAction);
        const opener = [...choices].find(button => button.dataset.recordAction === action && usable(button));
        const target = opener ?? [...choices].find(usable) ?? (ui.canSend ? ui.$refs?.composer : ui.$refs?.result);
        target?.focus();
    });
    const trustedClick = event => event?.isTrusted === true && event.type === 'click';
    function staleOn(date) {
        if (review?.receiving_version) return review.terms.invoice.purchase_date !== date;
        if (review?.inventory_version || review?.correction_version || review?.stock_opening_version) return review.terms.movement_date !== date;
        if (review?.posting_version) return review.terms.invoice.issue_date !== date;
        if (review?.return_version) return review.terms.return_date !== date;
        if (payrollProfile(review)) return review.terms?.date !== date;
        if (review?.opening_version) return review.terms.form.opening_date > date;
        if (review?.quote_version) return !quoteCurrent(review, date);
        const document = review?.terms?.after?.lines ? review.terms.after : review?.terms;
        return document?.lines && (document.purchase_date ?? document.issue_date) !== date;
    }
    function expire(ui) {
        clearTimeout(timer);
        if (!review || ui.phase !== 'recordReview') return;
        const delay = Date.parse(review.expires_at) - Date.parse(now());
        if (delay <= 0) {
            ui.phase = 'recordStale';
            return;
        }
        timer = setTimeout(() => expire(ui), Math.min(delay, 2147483647));
        timer.unref?.();
    }
    async function submitReview(ui, token, request, replay) {
        let result, nextTarget;
        try {
            result = await call(token, endpoint(request, review ? 'revise' : 'prepare'), request);
            if (request.reselect_lines) check(result.reselection === true, 'UNAVAILABLE');
            await checkRecordReview(result, config, request, review, replay,
                invoicePosting(request) ? { receipt: verified, invoiceDigest } : opened);
            nextTarget = await targetProof(result.card, receivingEnabled(config));
            if (request.receiving_version) check(ui.canReceive(), 'DENIED_WITHOUT_DATA');
        } catch (error) {
            if (active(token) && !result && !review && opened && error.message === 'STALE_REVIEW') {
                // The receipt still identifies the document, but no longer proves edit eligibility.
                opened = replacement = ui.recordForm = null;
                ui.phase = 'recordStale';
            }
            if (active(token) && (review || request.reselect_lines) && (result || !['STALE_REVIEW', 'DENIED_WITHOUT_DATA', 'STOPPED',
                'INVALID_REQUEST', 'CANNOT_PREPARE', 'CONFLICT', 'RATE_LIMITED'].includes(error.message))) {
                // The server may already have replaced the parent. Only replay the identical edit.
                ui.phase = 'recordInterrupted';
                ui.recordCard = ui.recordForm = null;
            }
            if (active(token) && payrollProfile(request) && review && !result && error.message === 'STALE_REVIEW') ui.phase = 'recordStale';
            if (request.payroll_reversal_version && error.message === 'CANNOT_PREPARE') throw Error('payroll_reversal_unavailable');
            if (request.payroll_version && error.message === 'CANNOT_PREPARE') throw Error('payroll_unavailable');
            if (request.return_version && error.message === 'CANNOT_PREPARE') throw Error(request.action === purchaseReturn ? 'purchase_return_unavailable' : 'return_unavailable');
            throw error;
        }
        if (!active(token)) return;
        replacement = null;
        if (!invoicePosting(request)) verified = null;
        else {
            ui.recordAction = request.action;
            ui.recordStatus = null;
        }
        reviewedAt = result.time;
        target = nextTarget;
        if (ui.advanceName) ui.resetStatementForm();
        ui.recordDate = result.shopDate;
        ui.recordParent = true;
        ui.saleLineOrigins = null;
        ui.recordForm = invoicePosting(request) ? null : request.form.changes
            ? { ...request.form, changes: { ...emptyForm(request.action).changes, ...request.form.changes } }
            : request.form.proposed ?? request.form;
        review = ui.recordCard = Object.freeze(result.card);
        ui.phase = staleOn(result.shopDate) ? 'recordStale' : 'recordReview';
        expire(ui);
        focus(ui);
    }
    function canPost(ui, action) {
        const card = ui.recordCard;
        return ui.phase === 'recordSaved' && ui.recordStatus === 'draft' && ui.storageReady
            && ui.recordActions.includes(action) && !!invoiceDigest
            && !!verified && !!card && validRecord(card, 'Result') && card.company_id === config.company
            && card.record.number === null && matches(card.record, verified.record)
            && Object.keys(verified).every(key => key === 'record' || card[key] === verified[key]);
    }
    function preparePosting(ui, action) {
        return ui.run('recordPrepare', async token => {
            const source = verified.operation_ref;
            const replay = !!replacement?.request;
            const request = replacement?.request ?? { ...mutation({ action }), action,
                form: action === receivingAction ? { source, received_in_full: true } : { source } };
            check(validRecord(request, 'PrepareRequest') && request.action === action && request.form.source === source);
            replacement = { request };
            try {
                await submitReview(ui, token, request, replay);
            } catch (error) {
                if (active(token) && error.message === 'CONFLICT' && error.status === 409) replacement = null;
                if (active(token) && error.message === 'CANNOT_PREPARE') {
                    replacement = null;
                    throw Error(action === receivingAction ? 'receiving_unavailable' : 'credit_unavailable');
                }
                if (active(token) && error.message === 'STALE_REVIEW') {
                    replacement = acknowledgement = null;
                    ui.recordStatus = 'unverified';
                    throw Error('record_draft_unavailable');
                }
                throw error;
            }
        });
    }
    async function finish(ui, token, result, { currentDraft = false, rejected = false } = {}) {
        const status = result ? await verifyResult(result, saved ?? review) : null;
        if (!active(token)) return;
        clearTimeout(timer);
        if (!result && invoicePosting(review) && verified) {
            if (review.receiving_version) ui.receiptWarehouse = review.terms.invoice.warehouse.label;
            acknowledgement = null;
            // Withdrawal returns to the original receipt. Editing still reopens it on the server.
            review = target = null;
            ui.recordAction = '';
            ui.recordParent = false;
            ui.recordCard = structuredClone(verified);
            // Cancellation proves withdrawal, not that a stale draft became current again.
            ui.recordStatus = currentDraft ? 'draft' : 'unverified';
            if (!currentDraft) invoiceDigest = null;
            ui.phase = 'recordSaved';
            focus(ui);
            return;
        }
        const warehouse = saved && saved === receivingSource?.attempt ? receivingSource.label : null;
        receivingSource = acknowledgement = null;
        ui.receiptWarehouse = '';
        ui.recordCard = result?.card ?? null;
        verified = result ? structuredClone(result.card) : null;
        invoiceDigest = status !== 'draft' ? null : ['sale.draft', 'purchase.draft'].includes(verified.action) ? verified.review_digest
            : ['sale.edit', 'purchase.edit'].includes(verified.action) ? (saved ?? target)?.invoice_digest : null;
        opened = null;
        ui.recordStatus = status;
        ui.phase = result ? 'recordSaved' : rejected ? 'recordRejected' : 'recordCancelled';
        review = ui.recordForm = replacement = target = null;
        const attempt = saved;
        saved = null;
        ui.receivingAttempt = ui.postingAttempt = ui.returnAttempt = ui.openingAttempt = ui.stockOpeningAttempt = ui.correctionAttempt = ui.inventoryAttempt = false;
        ui.payrollAttempt = false;
        if (attempt) {
            try {
                const count = await store.forget(attempt);
                if (active(token)) await ui.showAttempts(token, { count: count ?? 0, position: 0 }, true);
            } catch {
                if (active(token)) ui.storageReady = false;
            }
        }
        if (!active(token)) return;
        const edit = draftAction(verified?.action);
        if (edit && status === 'draft' && ui.storageReady) {
            // Receiving is discovered separately, only after a proved purchase save.
            const types = [];
            if (!ui.recordActions.length) {
                if (editEnabled(edit)) types.push(profile({ action: edit }));
                if (edit === 'sale.edit' && invoiceDigest && postingEnabled(config)) types.push(postingVersion);
            }
            if (edit === 'purchase.edit' && invoiceDigest && receivingEnabled(config)) {
                ui.recordActions = ui.recordActions.filter(action => action !== receivingAction);
                types.push(receivingVersion);
            }
            for (const type of types) {
                try {
                    const result = await discover(token, type);
                    if (!active(token)) return;
                    if (type === receivingVersion && result.card.actions.includes(receivingAction)) {
                        let label = warehouse;
                        if (!label) {
                            // Recovery stores only proof. Reopen the exact saved invoice before inviting attestation.
                            if (!ui.recordActions.includes(edit) || !amendmentsEnabled()) continue;
                            const request = { ...amendmentVersion, action: edit, source: verified.operation_ref };
                            const opened = await call(token, endpoint(request, 'open'), request);
                            if (!active(token)) return;
                            checkDraftSource(opened, config, request, verified);
                            const { terms } = opened.card;
                            if (config.recordLocales && !config.recordLocales.includes(terms.form.document_locale)) continue;
                            if (await digest({ action: 'purchase.draft', terms }) !== invoiceDigest) continue;
                            if (!active(token)) return;
                            label = terms.warehouse.label;
                        }
                        if (!label.trim()) continue;
                        ui.receiptWarehouse = label;
                        receivingSource = { ref: verified.operation_ref, label };
                    }
                    ui.recordActions = [...ui.recordActions, ...result.card.actions];
                } catch (error) {
                    if (!active(token)) return;
                    if (error.message === 'DENIED_WITHOUT_DATA' && error.status !== 403) throw error;
                }
            }
        }
        if (active(token)) focus(ui);
    }

    return {
        buyerPricesCleared: false, recordActions: [], recordAction: '', recordForm: null, recordCard: null, recordStatus: null,
        receiptWarehouse: '', receivingAttempt: false, postingAttempt: false, returnAttempt: false, openingAttempt: false, payrollAttempt: false,
        stockOpeningAttempt: false, correctionAttempt: false, inventoryAttempt: false, recordParent: false, recordDate: '', recordProblem: '',
        guardRecordPaste(event) {
            const input = event.target;
            const field = input.dataset?.recordField;
            if (!field || input.readOnly || input.disabled) return;
            const text = (event.clipboardData ?? event.dataTransfer)?.getData('text/plain');
            if (!/[\r\n\u2028\u2029]/u.test(text)) return;
            event.preventDefault();
            // Single-line inputs normally remove newlines before Alpine can validate the value.
            this.recordProblem = field;
            this.error = 'record_single_line';
            this.focusRecordField(input);
        },
        invalidRecordField(input) {
            // Native constraints fire once per invalid control, before submit.
            if (form(this)?.querySelector('[data-record-field]:invalid') !== input) return;
            this.recordProblem = input.dataset.recordField;
            this.error = this.isOpening() && input.type === 'date'
                ? (this.recordProblem === 'opening_date' ? 'opening_date' : 'opening_due')
                : this.isPayroll() && input.type === 'date' ? 'payroll_dates'
                : this.isStaff() && input.type === 'date' ? 'staff_date'
                : input.type === 'date' ? 'record_date' : input.validity.valueMissing ? 'record_required' : 'record_fields';
            this.focusRecordField(input);
        },
        focusRecordField(field) {
            this.$nextTick?.(() => {
                const input = field?.isConnected === false || !field ? form(this)?.querySelector('[data-record-field="' + this.recordProblem + '"]') : field;
                input?.focus({ preventScroll: true });
                input?.closest?.('label')?.scrollIntoView({ block: 'center' });
            });
        },
        clearRecordProblem(field) {
            if (field === this.recordProblem || this.error === 'staff_change' || (this.recordProblem === 'name_ar' && field === 'name_en')
                || (this.error === 'record_product_change' && field === 'sale_price')) {
                this.error = this.recordProblem = '';
            }
        },
        savedRecordUrl() {
            const card = this.recordCard;
            if (this.phase !== 'recordSaved' || this.recordStatus === 'removed' || !verified || !validRecord(card, 'Result') || card.company_id !== config.company
                || card.action !== verified.action || card.record.id !== verified.record.id) return null;
            // Only use a named detail route from the authenticated page, never an address from a reply.
            const template = config.recordRoutes?.[card.action];
            return template?.startsWith('/') && !template.startsWith('//') && !template.includes('\\')
                ? template.replace('RECORD_ID', card.record.id) : null;
        },
        reopenAction() {
            const action = draftAction(verified?.action);
            return action && this.phase === 'recordSaved' && this.recordStatus === 'draft' && this.storageReady
                && editEnabled(action) && this.recordActions.includes(action)
                && this.recordCard?.operation_ref === verified?.operation_ref && this.recordCard.action === verified.action
                && this.recordCard.company_id === config.company && matches(this.recordCard.record, verified.record) ? action : '';
        },
        canSwitchToCredit() {
            return this.saleHandoff && postingEnabled(config) && this.storageReady && !review && !saved
                && !this.recordAction && this.recordActions.includes('sale.draft') && this.recordActions.includes(postingAction);
        },
        async acceptSaleDraft(token, result, previous, key) {
            const { card, time, shopDate } = result;
            check(this.canSwitchToCredit() && card.action === 'sale.draft' && card.record_version === 1
                && card.operation_ref !== previous.operation_ref && card.review_ref !== previous.review_ref
                && card.action_ref !== previous.action_ref);
            const before = previous.terms, after = card.terms;
            await checkRecordReview(result, config, { ...version, action: card.action, request_key: key, form: after.form });
            check(before.business_date === after.issue_date && before.currency === after.currency && after.form.due_date === null
                && before.customer.id === after.customer.id && before.warehouse.id === after.warehouse.id
                && before.discount === '0.00' && before.tax === '0.00' && after.tax_amount === before.tax
                && before.total === after.total && after.subtotal === before.total && before.lines.length === after.lines.length);
            for (const [i, line] of before.lines.entries()) {
                const next = after.lines[i];
                check(line.product.id === next.product.id && line.unit.id === next.unit.id && line.quantity === next.quantity
                    && line.unit_price === next.unit_price && line.line_total === next.total && line.tax === next.tax_amount
                    && line.tax_rate === '0' && !line.tax_inclusive && line.discount === '0.00' && next.tax === null
                    && next.basis === (line.basis.kind === 'catalogue' ? 'catalogue' : 'manual'));
            }
            const proof = await targetProof(card);
            if (!active(token)) return;
            target = proof;
            verified = opened = replacement = null;
            reviewedAt = time;
            this.recordAction = card.action;
            this.recordParent = true;
            this.saleLineOrigins = null;
            this.recordDate = shopDate;
            this.recordForm = structuredClone(after.form);
            review = this.recordCard = Object.freeze(card);
            this.phase = 'recordReview';
            expire(this);
            focus(this);
        },
        canReviewCredit() {
            return postingEnabled(config) && ['sale.draft', 'sale.edit'].includes(verified?.action)
                && canPost(this, postingAction);
        },
        reviewCredit() {
            if (!this.busy && this.canReviewCredit()) return preparePosting(this, postingAction);
        },
        canReceive() {
            return receivingEnabled(config) && purchaseAction(verified?.action)
                && receivingSource?.ref === verified.operation_ref && this.receiptWarehouse === receivingSource.label
                && canPost(this, receivingAction);
        },
        receiveGoods(click) {
            if (this.busy || !trustedClick(click) || !this.canReceive()) return;
            acknowledgement = click;
            return preparePosting(this, receivingAction);
        },
        openDraft() {
            const action = this.reopenAction();
            if (this.busy || !action) return;
            const receipt = verified;
            return this.run('recordOpen', async token => {
                const request = { ...profile({ action }), action, source: receipt.operation_ref };
                let result;
                try {
                    result = await call(token, endpoint(request, 'open'), request);
                } catch (error) {
                    if (active(token) && ((error.status === 409 && error.message === 'STALE_REVIEW')
                        || (error.status === 422 && error.message === 'CANNOT_PREPARE'))) {
                        this.recordStatus = 'unverified';
                        throw Error('record_draft_unavailable');
                    }
                    throw error;
                }
                checkDraftSource(result, config, request, receipt);
                if (request.amendment_version) check(amendmentsEnabled() && (!config.recordLocales
                    || config.recordLocales.includes(result.card.terms.form.document_locale)), 'DENIED_WITHOUT_DATA');
                else check(config.canChangePrice === true || !result.card.terms.form.lines.some(line => line.unit_price !== null),
                    'record_manual_price');
                if (!active(token)) return;
                replacement = null;
                opened = result.card;
                this.recordForm = structuredClone(opened.terms.form);
                this.saleLineOrigins = null;
                this.recordAction = action;
                this.recordDate = result.shopDate;
                this.recordParent = false;
                this.recordProblem = '';
                this.recordCard = this.recordStatus = null;
                this.phase = 'recordEdit';
                focus(this);
            });
        },
        resetRecords() {
            this.buyerPricesCleared = false;
            if (this.advanceName) this.resetStatementForm();
            clearTimeout(timer);
            this.receiptWarehouse = '';
            receivingSource = acknowledgement = invoiceDigest = suspended = opened = saved = review = replacement = reviewedAt = verified = target = null;
            this.recordActions = [];
            this.recordAction = this.recordDate = this.recordProblem = '';
            this.recordCard = this.recordForm = this.recordStatus = null;
            this.receivingAttempt = this.postingAttempt = this.returnAttempt = this.payrollAttempt = this.openingAttempt = this.stockOpeningAttempt = this.correctionAttempt = this.inventoryAttempt = this.recordParent = false;
        },
        suspendRecord() {
            if (suspended) return true;
            if (!['recordEdit', 'recordReview', 'recordStale', 'recordInterrupted'].includes(this.phase)) return false;
            clearTimeout(timer);
            const { phase, recordAction, recordForm, recordCard, recordParent, recordProblem } = this;
            suspended = { phase, recordAction, recordForm, recordCard, recordParent, recordProblem };
            this.recordAction = this.recordProblem = this.recordDate = '';
            this.recordParent = false;
            this.recordForm = this.recordCard = null;
            this.phase = 'unavailable';
            return true;
        },
        pausePostingIfDisabled() {
            if (payrollProfile(review) || review?.stock_opening_version || review?.return_version) {
                const enabled = payrollProfile(review) ? payrollAllowed(config, review) : review.return_version ? returnAllowed(config, review.action) : stockOpeningsEnabled(config);
                if (enabled || this.phase === 'recordInterrupted' || suspended?.phase === 'recordInterrupted') return false;
            } else if (!invoicePosting(review) || (review.receiving_version ? receivingEnabled(config) : postingEnabled(config))) return false;
            suspended = null;
            this.pauseRecord();
            return true;
        },
        pauseRecord() {
            if (this.advanceName) this.resetStatementForm();
            clearTimeout(timer);
            if (this.phase === 'recordInterrupted') return;
            this.recordActions = [];
            this.recordAction = '';
            this.receiptWarehouse = '';
            receivingSource = acknowledgement = invoiceDigest = opened = verified = this.recordCard = this.recordForm = replacement = null;
            if (!review) {
                this.phase = 'blocked';
                return;
            }
            const { action, company, action_ref, review_digest } = review;
            review = { ...profile(review), ...target, ...references(review), action, company: { id: company.id }, action_ref, review_digest };
            this.phase = 'recordPaused';
        },
        retainRecordAttempt() {
            if (!saved) return false;
            const attempt = saved;
            this.resetRecords();
            saved = attempt;
            this.inventoryAttempt = saved.inventory_version === 1;
            this.stockOpeningAttempt = saved.stock_opening_version === 1;
            this.correctionAttempt = saved.correction_version === 1;
            this.receivingAttempt = saved.receiving_version === 1;
            this.postingAttempt = saved.posting_version === 1;
            this.returnAttempt = saved.return_version === 1;
            this.payrollAttempt = payrollProfile(saved);
            this.openingAttempt = saved.opening_version === 1;
            this.phase = 'recordPending';
            focus(this);
            return true;
        },
        async leaveRecordEdit() {
            if (this.busy || saved || this.phase !== 'recordInterrupted' || !replacement) return;
            // Only a revision was requested. Drop the local edit without
            // claiming that either review was cancelled on the server.
            const action = this.recordAction;
            this.resetRecords();
            this.phase = 'idle';
            await this.start();
            if (this.phase !== 'idle') return;
            focusAction(this, action);
        },
        async recordCount() {
            return storage().count();
        },
        async recoverRecord(token, direction = 0) {
            const page = await storage().browse(saved, direction);
            if (!active(token)) return true;
            if (!page.saved && !page.damaged) return false;
            await this.showAttempts(token, page, true);
            if (!active(token)) return true;
            this.resetRecords();
            this.resetProfiles();
            this.lines = this.actions = this.workActions = [];
            this.message = this.workAction = '';
            saved = page.saved;
            this.inventoryAttempt = saved?.inventory_version === 1;
            this.stockOpeningAttempt = saved?.stock_opening_version === 1;
            this.correctionAttempt = saved?.correction_version === 1;
            this.receivingAttempt = saved?.receiving_version === 1;
            this.postingAttempt = saved?.posting_version === 1;
            this.returnAttempt = saved?.return_version === 1;
            this.payrollAttempt = payrollProfile(saved);
            this.openingAttempt = saved?.opening_version === 1;
            this.phase = saved ? 'recordPending' : 'recordUnreadable';
            focus(this);
            return true;
        },
        async loadRecords(token) {
            this.recordActions = [];
            const action = suspended?.recordAction ?? this.recordAction;
            const types = [version];
            if (config.updates === true) types.push(updateVersion);
            if (config.drafts === true) types.push(draftVersion);
            if (config.catalog === true) types.push(catalogVersion);
            if (staffEnabled(config)) types.push(staffVersion);
            if (config.directories === true) types.push(directoryVersion);
            if (config.records === true && config.quotes === true) types.push(quoteVersion);
            if (config.records === true && config.purchases === true) types.push(purchaseVersion);
            if (inventoryEnabled()) types.push(inventoryVersion);
            if (amendmentsEnabled()) types.push(amendmentVersion);
            if (correctionsEnabled()) types.push(correctionVersion);
            if (openingsEnabled(config)) types.push(openingVersion);
            if (postingEnabled(config)) types.push(postingVersion);
            if (stockOpeningsEnabled(config)) types.push(stockOpeningVersion);
            if (returnsEnabled(config)) types.push(returnVersion);
            if (payrollEnabled(config)) types.push(payrollVersion);
            if (payrollAllowed(config, payrollReversalVersion)) types.push(payrollReversalVersion);
            let found = false;
            const batches = config.recordMenu === true ? [types] : types.map(type => [type]);
            if (action === receivingAction && receivingEnabled(config)) batches.push([receivingVersion]);
            for (const batch of batches) {
                try {
                    const single = batch.length === 1;
                    const result = single ? await discover(token, batch[0]) : await discoverMenu(token, batch);
                    if (!active(token)) return;
                    const cards = single ? [result.card] : result.card.cards;
                    for (const card of cards) {
                        if (card.opening_version) checkOpeningActions(card.actions);
                        if (card.correction_version) checkCorrectionActions(card.actions);
                    }
                    this.recordDate = result.shopDate;
                    this.recordActions = [...this.recordActions, ...cards.flatMap(card => card.return_version
                        ? card.actions.filter(name => returnAllowed(config, name)) : card.actions)];
                    found = true;
                } catch (error) {
                    if (!active(token)) return;
                    const relevant = action && batch.includes(profile({ action }));
                    if (relevant && error.message === 'STOPPED' && error.status === 503) {
                        // Lost edits still need an exact retry. A suspended review can
                        // be withdrawn without restoring any of its fields to the page.
                        if (suspended?.phase === 'recordInterrupted') {
                            throw Error('UNAVAILABLE');
                        }
                        suspended = null;
                        this.pauseRecord();
                        return 'paused';
                    }
                    if (error.message === 'DENIED_WITHOUT_DATA' && error.status === 403) continue;
                    if (relevant) throw error;
                    if (error.message === 'STOPPED' && error.status === 503) continue;
                    if (['NOT_FOUND', 'UNAVAILABLE'].includes(error.message)) continue;
                    if (batch.length > 1 || ['UNVERIFIED', 'DENIED_WITHOUT_DATA'].includes(error.message)) throw error;
                }
            }
            if (suspended) {
                check(this.recordActions.includes(action), 'DENIED_WITHOUT_DATA');
                Object.assign(this, suspended);
                suspended = null;
                expire(this);
            }
            if ((this.phase === 'recordReview' || (this.phase === 'recordEdit' && payrollProfile(review))) && staleOn(this.recordDate)) {
                clearTimeout(timer);
                this.phase = 'recordStale';
            }
            if (this.phase === 'recordEdit' && opened?.amendment_version && opened.terms.purchase_date !== this.recordDate) {
                // A new shop day cannot redate a saved invoice. Leave only the receipt or cancellation.
                check(this.recordActions.includes(this.recordAction), 'DENIED_WITHOUT_DATA');
                if (review) this.phase = 'recordStale';
                else {
                    opened = replacement = this.recordForm = null;
                    this.recordAction = this.recordProblem = '';
                    this.recordCard = structuredClone(verified);
                    this.recordStatus = 'unverified';
                    this.phase = 'recordSaved';
                }
                if (!review) this.error = 'record_draft_unavailable';
            }
            if (found) return 'verified';
        },
        isReceiving() {
            return this.recordAction === receivingAction || this.recordCard?.receiving_version === 1 || this.receivingAttempt;
        },
        isPosting() {
            return this.recordAction === postingAction || this.recordCard?.posting_version === 1 || this.postingAttempt;
        },
        isReturn() {
            return returnAction(this.recordAction) || this.recordCard?.return_version === 1 || this.returnAttempt;
        },
        isPurchaseReturn(action = this.recordCard?.action || this.recordAction) {
            return action === purchaseReturn;
        },
        isPayrollReversal() {
            return payrollReversalAction(this.recordAction) || this.recordCard?.payroll_reversal_version === 1
                || (this.payrollAttempt && saved?.payroll_reversal_version === 1);
        },
        isPayroll() {
            return payrollAction(this.recordAction) || payrollReversalAction(this.recordAction) || payrollProfile(this.recordCard) || this.payrollAttempt;
        },
        isOpening() {
            return openingAction(this.recordAction) || this.recordCard?.opening_version === 1 || this.openingAttempt;
        },
        stockOpeningPosts,
        isStockOpening() {
            return this.recordAction === stockOpeningAction || this.recordCard?.stock_opening_version === 1 || this.stockOpeningAttempt;
        },
        isCorrection() {
            return correctionAction(this.recordAction) || this.recordCard?.correction_version === 1 || this.correctionAttempt;
        },
        isIncrease() { return increase(this.recordAction); },
        stockLabel(key) {
            if (key === 'recordSaved' && (this.recordStatus === 'removed'
                || (this.recordStatus === 'void' && (this.isReceiving() || this.isPosting())))) {
                return this.labels.recordStatus[this.recordStatus];
            }
            if (this.isReceiving()) return this.labels.receiving[key];
            if (this.isPosting()) return this.labels.posting[key];
            if (this.isReturn()) {
                const state = key === 'recordSaved' && this.recordStatus === 'void' ? 'void' : key;
                if (state === 'recordSave' && !this.recordAction && !this.recordCard) return this.labels.returns.posting;
                return (this.isPurchaseReturn() && this.labels.purchaseReturns[state]) || this.labels.returns[state];
            }
            if (this.isPayrollReversal()) return this.labels.payrollReversal[key === 'recordSaved' ? this.recordCard.action : key];
            if (this.isPayroll()) return this.labels.payroll[key === 'recordSaved'
                ? (this.recordStatus === 'reversed' ? 'reversed' : this.recordCard.action) : key];
            if (this.isOpening()) return this.labels.openings[key === 'recordSaved' && this.recordStatus === 'reversed' ? 'reversed' : key];
            if (this.isStockOpening()) return this.labels.stockOpenings[key];
            if (this.isCorrection()) return this.labels.corrections[key];
            if (this.isInventory()) return this.labels.inventory[key];
        },
        isInventory() {
            return this.recordAction === transferAction || this.recordCard?.inventory_version === 1
                || this.inventoryAttempt;
        },
        isQuoteStatus() { return quoteAction(this.recordAction); },
        isPurchase() { return purchaseAction(this.recordAction) || this.recordAction === receivingAction; },
        canEditRecord() {
            if (payrollProfile(review)) return this.phase !== 'recordStale' && !staleOn(this.recordDate);
            return !this.isReceiving() && !this.isPosting() && (!this.isDraftEdit() || !!opened)
                && (this.recordAction !== 'purchase.edit' || opened.terms.purchase_date === this.recordDate);
        },
        isStaff() { return staffAction(this.recordAction); },
        isDirectory() { return directoryAction(this.recordAction); },
        isDraftEdit() { return draftEdit(this.recordAction); },
        newRecordActions() { return this.recordActions.filter(action => action !== postingAction && action !== receivingAction && !draftEdit(action)); },
        chooseRecord(action) {
            if (this.busy || this.phase !== 'idle' || !this.newRecordActions().includes(action) || this.workAction
                || !this.storageReady || this.message.trim() || this.preview || this.media.file || this.media.recording || this.media.loading) return;
            if (returnAction(action) && !returnAllowed(config, action)) return;
            if (payrollReversalAction(action) && !payrollAllowed(config, payrollReversalVersion)) return;
            if (payrollAction(action) && !payrollEnabled(config)) return;
            if (openingAction(action) && !openingsEnabled(config)) return;
            if (action === stockOpeningAction && !stockOpeningsEnabled(config)) return;
            if (correctionAction(action) && !correctionsEnabled()) return;
            if (action === transferAction && !inventoryEnabled()) return;
            this.recordAction = action;
            const locales = config.recordLocales ?? ['en', 'ar'];
            this.buyerPricesCleared = false;
            this.recordForm = emptyForm(action, locales.includes(config.locale) ? config.locale : locales[0]);
            this.recordProblem = '';
            this.error = this.notice = '';
            this.phase = 'recordEdit';
            focus(this);
        },
        saleLineOrigins: null,
        editSaleProduct(index) {
            if (!['sale.draft', 'sale.edit'].includes(this.recordAction) || !this.recordForm?.lines[index]) return;
            this.saleLineOrigins ??= this.recordForm.lines.map((_, i) => i);
            this.saleLineOrigins[index] = null;
        },
        saleEditReference(index = null) {
            if (this.phase !== 'recordEdit' || !['sale.draft', 'sale.edit'].includes(this.recordAction)) return '';
            const terms = this.recordCard?.terms ?? opened?.terms;
            const snapshot = terms?.after ?? terms;
            if (!snapshot?.form || !this.recordForm) return '';
            if (index === null) return snapshot.form.customer === this.recordForm.customer ? snapshot.customer.id : '';
            const lines = this.recordForm.lines;
            const origin = this.saleLineOrigins === null ? index : this.saleLineOrigins[index];
            if (!Number.isInteger(origin) || !lines[index] || lines[index].product !== snapshot.form.lines[origin]?.product) return '';
            return snapshot.lines[origin]?.product.id ?? '';
        },
        customerChanged() {
            if (this.phase !== 'recordEdit' || !['sale.draft', 'quotation.draft'].includes(this.recordAction)) return;
            for (const line of this.recordForm.lines) {
                if (line.unit_price == null || line.unit_price === '') continue;
                line.unit_price = '';
                this.buyerPricesCleared = true;
            }
        },
        changeRecordLine(index) {
            const lines = this.recordForm?.lines;
            if (this.busy || this.phase !== 'recordEdit' || !lines) return;
            this.saleLineOrigins ??= lines.map((_, i) => i);
            if (index === undefined && lines.length < 12) {
                lines.push(blankLine(this.recordAction));
                this.saleLineOrigins.push(null);
            } else if (lines.length > 1 && Number.isInteger(index) && index >= 0 && index < lines.length) {
                lines.splice(index, 1);
                this.saleLineOrigins.splice(index, 1);
            } else return;
            this.clearRecordProblem(this.recordProblem);
            this.$nextTick?.(() => {
                const row = Math.min(index ?? lines.length, lines.length - 1);
                form(this)?.querySelectorAll('.aw-row')[row]?.querySelector('input')?.focus();
            });
        },
        editRecord() {
            if (this.busy || !review || !this.canEditRecord() || !['recordReview', 'recordStale'].includes(this.phase)) return;
            clearTimeout(timer);
            this.phase = 'recordEdit';
            this.error = '';
            if (review.quote_version) return this.prepareRecord();
            focus(this);
        },
        retryRecord() {
            if (this.busy || this.phase !== 'recordInterrupted' || !replacement || (!review && !replacement.request.reselect_lines)) return;
            // A parent may already be superseded. Do not rebuild, redate or edit
            // this request, including when a second attempt is rate limited.
            return this.run('recordPrepare', async token => {
                if (review?.return_version) check(returnAllowed(config, review?.action), 'DENIED_WITHOUT_DATA');
                if (payrollProfile(review)) check(payrollAllowed(config, review), 'DENIED_WITHOUT_DATA');
                if (review?.opening_version) check(openingsEnabled(config), 'DENIED_WITHOUT_DATA');
                if (review?.stock_opening_version) check(stockOpeningsEnabled(config), 'DENIED_WITHOUT_DATA');
                if (review?.correction_version) check(correctionsEnabled(), 'DENIED_WITHOUT_DATA');
                if (review?.amendment_version) check(amendmentsEnabled(), 'DENIED_WITHOUT_DATA');
                if (!this.recordActions.includes(this.recordAction)) {
                    const state = await this.loadRecords(token);
                    if (!active(token) || state === 'paused') return;
                    check(state === 'verified', 'UNAVAILABLE');
                    check(this.recordActions.includes(this.recordAction), 'DENIED_WITHOUT_DATA');
                }
                return submitReview(this, token, replacement.request, true);
            });
        },
        prepareRecord() {
            const action = this.recordAction;
            if (this.busy || action === postingAction || action === receivingAction || this.phase !== 'recordEdit' || !this.recordActions.includes(action) || saved) return;
            if (this.error === 'record_single_line' && this.recordProblem) return this.focusRecordField();
            if (['sale.draft', 'sale.edit'].includes(action)) {
                const terms = this.recordCard?.terms ?? opened?.terms;
                const current = terms?.after ?? terms;
                // Saved edits resolve against the source as well as the latest proposal.
                const snapshots = [current, terms?.before].filter(snapshot => snapshot?.form?.lines);
                const lines = this.recordForm.lines;
                const moved = i => this.saleLineOrigins !== null && this.saleLineOrigins[i] !== i;
                const row = lines.findIndex((line, index) => snapshots.some(snapshot => {
                    const original = snapshot.form.lines;
                    const label = line.product.trim();
                    if (!label || original[index]?.product !== label) return false;
                    // A unique SKU can also be its own display name. Check both
                    // reviews for a competing identity, including a name matching
                    // another row's code, before reusing a positional selection.
                    if (moved(index) || current.form.lines[index]?.product !== label) {
                        const id = snapshot.lines[index].product.id;
                        return snapshots.some(review => review.lines.some(({ product }, i) =>
                            product.id !== id && (product.label === label || review.form.lines[i].product === label)));
                    }
                    return original.some((prior, i) => prior.product === label
                        && snapshot.lines[i].product.id !== snapshot.lines[index].product.id
                        && (moved(i) || lines[i]?.product.trim() !== current.form.lines[i]?.product
                            || current.lines[i]?.product.id !== snapshot.lines[i].product.id));
                }));
                if (row >= 0) {
                    this.recordProblem = row + '-product';
                    this.error = 'record_reselect_product';
                    return this.focusRecordField();
                }
            }
            return this.run('recordPrepare', async token => {
                this.recordProblem = '';
                let request;
                try {
                    if (payrollReversalAction(action)) check(payrollAllowed(config, payrollReversalVersion), 'DENIED_WITHOUT_DATA');
                    if (payrollAction(action)) check(payrollEnabled(config), 'DENIED_WITHOUT_DATA');
                    if (staffAction(action)) check(staffEnabled(config), 'DENIED_WITHOUT_DATA');
                    if (openingAction(action)) check(openingsEnabled(config), 'DENIED_WITHOUT_DATA');
                    if (returnAction(action)) check(returnAllowed(config, action), 'DENIED_WITHOUT_DATA');
                    const fields = payrollAction(action) ? payrollInput(this.recordForm)
                        : returnAction(action) ? returnInput(this.recordForm)
                        : openingAction(action) ? openingInput(this.recordForm)
                        : singleWarehouseAction(action) ? correctionInput(action, this.recordForm) : this.recordForm;
                    request = recordRequest(action, fields, review, this.recordDate, opened?.source.operation_ref);
                } catch (error) {
                    this.recordProblem = error.field ?? '';
                    if (action === 'product.edit' && error.message === 'record_change') throw Error('record_product_change');
                    throw error;
                }
                if (action === stockOpeningAction) check(stockOpeningsEnabled(config), 'DENIED_WITHOUT_DATA');
                if (correctionAction(action)) check(correctionsEnabled(), 'DENIED_WITHOUT_DATA');
                if (action === transferAction) check(inventoryEnabled(), 'DENIED_WITHOUT_DATA');
                if (purchaseAction(action)) {
                    const proposed = request.form.proposed ?? request.form;
                    if (request.amendment_version) {
                        check(amendmentsEnabled(), 'DENIED_WITHOUT_DATA');
                        check(opened.terms.purchase_date === this.recordDate, 'STALE_REVIEW');
                        check(proposed.vendor === opened.terms.form.vendor
                            && proposed.document_locale === opened.terms.form.document_locale, 'record_fields');
                    }
                    check(config.records === true && config.purchases === true
                        && (!config.recordLocales || config.recordLocales.includes(proposed.document_locale)), 'record_fields');
                } else check(config.canChangePrice === true || !(request.form.proposed ?? request.form).lines?.some(line => line.unit_price !== null), 'record_fields');
                if ((action === 'sale.draft' && review) || action === 'sale.edit') {
                    const prior = review?.terms?.after ?? review?.terms ?? opened?.terms;
                    const lines = (request.form.proposed ?? request.form).lines;
                    const mask = lines.flatMap((line, i) => (this.saleLineOrigins !== null && this.saleLineOrigins[i] !== i)
                        || line.product !== prior?.form.lines[i]?.product ? [i] : []);
                    if (mask.length) {
                        const type = action === 'sale.edit' ? draftVersion : version;
                        if (!reselectProfiles.has(type)) await discover(token, type);
                        check(reselectProfiles.has(type), 'UNAVAILABLE');
                        request.reselect_lines = mask;
                    }
                }
                const fingerprint = await digest({ ...request, request_key: null });
                if (!active(token)) return;
                const replay = replacement?.fingerprint === fingerprint;
                if (replay) request.request_key = replacement.request.request_key;
                replacement = { fingerprint, request };
                return submitReview(this, token, request, replay);
            });
        },
        saveRecord(ref, click) {
            if ((invoicePosting(review) || payrollProfile(review) || review?.staff_version || review?.return_version || review?.stock_opening_version) && !trustedClick(click)) return;
            if (payrollProfile(review) && this.phase === 'recordReview' && !this.busy
                && (!payrollAllowed(config, review) || this.recordCard !== review || !this.recordActions.includes(review.action))) return this.pauseRecord();
            if ((review?.stock_opening_version || review?.return_version) && this.phase === 'recordReview' && !this.busy
                && !(review.return_version ? returnAllowed(config, review.action) : stockOpeningsEnabled(config))) return this.pauseRecord();
            if (review?.receiving_version && this.phase === 'recordReview' && !this.busy) {
                if (click === acknowledgement) return;
                if (!receivingEnabled(config) || !this.recordActions.includes(receivingAction)
                    || this.recordCard !== review || this.recordAction !== receivingAction) return this.pauseRecord();
            }
            if (this.busy || this.phase !== 'recordReview' || !review || ref !== review.review_ref
                || saved || !this.storageReady || !this.recordActions.includes(review.action) || this.recordAction !== review.action) return;
            return this.run('recordSave', async token => {
                const { action, terms, action_ref, review_digest, expires_at } = review;
                checkScope(review, config);
                if (review.staff_version) check(staffEnabled(config) && this.recordCard === review, 'DENIED_WITHOUT_DATA');
                if (invoicePosting(review) || payrollProfile(review) || review.return_version || review.opening_version || review.inventory_version || review.correction_version || review.stock_opening_version || review.amendment_version) {
                    const enabled = payrollProfile(review) ? payrollAllowed(config, review) : review.receiving_version ? receivingEnabled(config) : review.posting_version ? postingEnabled(config)
                        : review.return_version ? returnAllowed(config, review.action)
                        : review.stock_opening_version ? stockOpeningsEnabled(config)
                        : review.opening_version ? openingsEnabled(config) : review.correction_version ? correctionsEnabled()
                        : review.inventory_version ? inventoryEnabled() : amendmentsEnabled();
                    check(enabled && this.recordCard === review, 'DENIED_WITHOUT_DATA');
                    check(!staleOn(this.recordDate), 'STALE_REVIEW');
                }
                check(validRecord(review, 'Review') && await digest({ action, terms }) === review_digest);
                const command = { ...mutation(review), ...references(review), client_event_id: crypto.randomUUID(), action_ref, review_digest };
                command.payload_digest = await digest(command);
                check(validRecord(command, 'ConfirmRequest'));
                if (invoicePosting(review) || draftEdit(action)) check(![command.request_key, command.client_event_id].includes(terms.source.operation_ref));
                const action_digest = await actionDigest(review);
                if (!active(token)) return;
                const dispatched = now();
                if (expires_at <= dispatched) return expire(this);
                const proof = { ...profile(review), ...target, ...references(review), ...event(command), review_digest,
                    action_digest, company_id: config.company, expires_at, dispatched };
                try {
                    const page = await store.save(proof);
                    if (active(token)) await this.showAttempts(token, page, true);
                } catch {
                    throw Error('storage');
                }
                if (!active(token)) return;
                if ((payrollProfile(proof) || proof.staff_version || proof.receiving_version || proof.stock_opening_version || proof.return_version)
                    && (!(payrollProfile(proof) ? payrollAllowed(config, proof) : proof.staff_version ? staffEnabled(config) : proof.receiving_version ? receivingEnabled(config)
                        : proof.return_version ? returnAllowed(config, action) : stockOpeningsEnabled(config)) || !this.recordActions.includes(action)
                    || this.recordCard !== review || staleOn(this.recordDate)
                    || (payrollProfile(proof) && (this.recordAction !== action || config.company !== review.company.id || config.actor !== review.actor.id)))) {
                    this.pauseRecord();
                    await store.forget(proof);
                    return;
                }
                if (expires_at <= now()) {
                    expire(this);
                    await store.forget(proof);
                    return;
                }
                clearTimeout(timer);
                saved = proof;
                this.inventoryAttempt = proof.inventory_version === 1;
                this.stockOpeningAttempt = proof.stock_opening_version === 1;
                this.correctionAttempt = proof.correction_version === 1;
                this.receivingAttempt = proof.receiving_version === 1;
                this.postingAttempt = proof.posting_version === 1;
                this.returnAttempt = proof.return_version === 1;
                this.payrollAttempt = payrollProfile(proof);
                this.openingAttempt = proof.opening_version === 1;
                // Keep the warehouse name only in this workspace, never in recovery storage.
                receivingSource = purchaseAction(action) && receivingEnabled(config)
                    ? { attempt: proof, label: (terms.after ?? terms).warehouse.label } : null;
                this.receiptWarehouse = '';
                acknowledgement = verified = invoiceDigest = opened = review = this.recordCard = this.recordForm = null;
                this.recordAction = '';
                this.phase = 'recordPending';
                const result = await call(token, endpoint(command, 'confirm'), command);
                checkClock(result, dispatched);
                if (payrollProfile(command) || command.opening_version || command.return_version) check(result.recordStatus === 'posted');
                await finish(this, token, result);
            });
        },
        checkRecord() {
            if (this.busy || !saved || this.phase !== 'recordPending') return;
            return this.run('recordCheck', async token => {
                const request = { ...profile(saved), ...event(saved), lookup_id: crypto.randomUUID() };
                check(validRecord(request, 'StatusRequest') && request.lookup_id !== saved.review_ref
                    && request.lookup_id !== saved.source_ref);
                const result = await call(token, endpoint(saved, 'status'), request);
                checkClock(result, saved.dispatched);
                const { card, started, time } = result;
                if (card.kind === 'record_result') return finish(this, token, result);
                if (payrollProfile(saved)) check(result.recordStatus == null);
                check(matches(card, profile(saved)) && matches(card, event(saved)) && card.company_id === config.company
                    && started <= card.checked_at && card.checked_at <= time);
                if (validRecord(card, 'ProvenAbsence')) {
                    check(matches(card, references(saved)) && card.lookup_id === request.lookup_id
                        && card.expires_at === saved.expires_at && card.review_digest === saved.review_digest);
                    this.phase = 'recordAbsent';
                } else {
                    check(validRecord(card, 'Status'));
                    if (saved.stock_opening_version && card.state === 'rejected') return finish(this, token, null, { rejected: true });
                    if (card.state === 'cancelled') return finish(this, token, null);
                }
                focus(this);
            });
        },
        cancelRecord() {
            if (this.busy || !['recordEdit', 'recordReview', 'recordStale', 'recordAbsent', 'recordPaused'].includes(this.phase)) return;
            const parent = saved ?? review;
            if (!parent) {
                if (this.advanceName) this.resetStatementForm();
                // Recovered receipts may have discovered only draft editing. Back
                // returns to the receipt and its pending-attempt navigation.
                const receipt = verified;
                const status = opened ? 'draft' : 'unverified';
                opened = this.recordForm = replacement = null;
                if (receipt) {
                    this.error = this.recordAction = this.recordProblem = '';
                    this.recordCard = structuredClone(receipt);
                    this.recordStatus = status;
                    this.phase = 'recordSaved';
                    focus(this);
                    return;
                }
                const action = this.recordAction;
                this.error = this.recordAction = '';
                this.phase = 'idle';
                focusAction(this, action);
                return;
            }
            const withdrawingCurrent = this.phase === 'recordReview' && invoicePosting(review) && this.recordCard === review;
            clearTimeout(timer);
            this.phase = saved ? 'recordPending' : this.phase === 'recordPaused' ? 'recordPaused' : 'recordStale';
            return this.run('recordCancel', async token => {
                const request = { ...mutation(parent), ...references(parent) };
                if (invoicePosting(parent) || parent.amendment_version) check(request.request_key !== (parent.source_ref ?? parent.terms.source.operation_ref));
                const result = await call(token, endpoint(parent, 'cancel'), request);
                checkClock(result, parent.dispatched ?? reviewedAt);
                if (result.card.kind === 'record_result') return finish(this, token, result);
                if (payrollProfile(parent)) check(result.recordStatus == null);
                check(validRecord(result.card, 'Cancelled') && matches(result.card, profile(parent)) && matches(result.card, references(parent)));
                const currentDraft = withdrawingCurrent && parent.expires_at > result.time && !staleOn(result.shopDate)
                    && this.recordActions.includes(parent.action)
                    && (parent.receiving_version ? receivingEnabled(config) : postingEnabled(config));
                await finish(this, token, null, { currentDraft });
            });
        },
    };
}
