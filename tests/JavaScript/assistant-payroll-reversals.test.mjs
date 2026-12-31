import assert from 'node:assert/strict';
import test from 'node:test';
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest } from '../../resources/js/assistant/protocol.js';
import { payrollReversalVersion as version, payrollVersion } from '../../resources/js/assistant/record-payroll.js';
import { recordRecovery } from '../../resources/js/assistant/record-recovery.js';
import { checkRecordReview, recordRequest } from '../../resources/js/assistant/record-terms.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const { company, actor } = sale.enabled;
const config = { company: company.id, actor: actor.id, enabled: true, workflows: true, records: true,
    payroll: true, payrollReversals: true, baseCurrency: 'ILS' };
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus = null) => ({ card, started: time, time, shopDate, recordStatus });
const actions = ['employee.advance.reverse', 'salary.entry.reverse', 'salary.payment.reverse'];
const capabilities = { ...version, kind: 'record_capabilities', company, actor, actions };
const employee = { id: '01JSZX6QRP3T8X14AA00000101', code: '0012', label: 'سلمى' };
const account = { id: '01JSZX6QRP3T8X14AA00000102', label: 'صندوق المحل' };
const source = { id: '01JSZX6QRP3T8X14AA00000103', number: '0007', date: '2026-12-29' };
const record = { id: '01JSZX6QRP3T8X14AA00000104', number: source.number };
const allocation = { id: '01JSZX6QRP3T8X14AA00000105', number: '0006', amount: '100.01' };
const form = { number: source.number, reason: 'تكرار  التسجيل' };
const click = { type: 'click', isTrusted: true };
const empty = { read: async () => null };

async function review(action, previous) {
    const entry = action === 'salary.entry.reverse';
    const terms = { form: { ...form, reason: previous ? 'Wrong employee' : form.reason }, date: shopDate, currency: 'ILS',
        source, employee, account: entry ? null : account, amount: entry ? '0.00' : allocation.amount,
        period: entry ? { start: '2026-12-01', end: source.date, earned: allocation.amount } : null,
        allocation: action === 'employee.advance.reverse' ? null : allocation };
    return { ...version, action, company, actor, terms, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: previous?.operation_ref ?? crypto.randomUUID(), review_ref: crypto.randomUUID(),
        revision: previous ? 2 : 1, expires_at: '2026-12-30T09:05:00Z', action_ref: (previous ? 'b' : 'a').repeat(43),
        review_digest: await digest({ action, terms }) };
}

test('reversal discovery requires a separate strict opt-in and preserves ordinary payroll', async () => {
    const base = { ...records.capabilities[0].response, company, actor };
    const ordinary = { ...payrollVersion, company, actor, kind: 'record_capabilities', actions: ['employee.advance'] };
    for (const override of [{ payrollReversals: undefined }, { payrollReversals: 1 }, { payrollReversals: 'true' },
        { payroll: false }, { records: false }, { workflows: false }, { enabled: false }, { baseCurrency: 'USD' }, {}]) {
        const enabled = !Object.keys(override).length;
        const payroll = enabled || Object.hasOwn(override, 'payrollReversals');
        const ui = recordControls({ ...config, ...override, recordMenu: true }, {}, async (_, path, request) => {
            if (!payroll) return reply(base);
            assert.equal(path, 'records/menu');
            assert.deepEqual(request.profiles, enabled ? ['records', 'payroll', 'payroll_reversals'] : ['records', 'payroll']);
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: enabled ? [base, ordinary, { ...capabilities, actions: [actions[1]] }] : [base, ordinary] });
        }, () => true);
        await ui.loadRecords(1);
        assert.deepEqual(ui.recordActions, [...base.actions, ...(payroll ? ordinary.actions : []), ...(enabled ? [actions[1]] : [])]);
    }
});

test('number and reason preserve Unicode scalars and reject hidden or multiline input', () => {
    const prepare = changes => recordRequest(actions[0], { ...form, ...changes }, null, shopDate).form;
    const ui = recordControls(config, {}, assert.fail, () => true);
    for (const [field, limit] of [['number', 120], ['reason', 200]]) {
        const exact = '𐐀'.repeat(limit);
        assert.equal(prepare({ [field]: exact })[field], exact);
        for (const value of [null, 1, '', exact + 'x', ' leading', 'trailing ', 'a\u202eb', 'a\ud800', 'x\ty', 'a\u2029b']) {
            assert.throws(() => prepare({ [field]: value }));
        }
        for (const value of ['1\n2', 'x\ry', 'a\u2028b']) {
            let blocked = false;
            ui.guardRecordPaste({ target: { dataset: { recordField: field } }, clipboardData: { getData: () => value },
                preventDefault() { blocked = true; } });
            assert.ok(blocked);
            assert.equal(ui.recordProblem, field);
            assert.equal(ui.error, 'record_single_line');
        }
    }
    assert.throws(() => prepare({ amount: '1.00' }));
});

for (const action of actions) {
    test(action + ' reconciles original effects and only permits reason corrections', async () => {
        const first = await review(action);
        const request = recordRequest(action, form, null, shopDate);
        await checkRecordReview(reply(first), config, request);
        const next = await review(action, first);
        const revised = recordRequest(action, next.terms.form, first, shopDate);
        await checkRecordReview(reply(next), config, revised, first);
        assert.throws(() => recordRequest(action, { ...form, number: '7' }, first, shopDate));
        assert.throws(() => recordRequest(action, form, first, '2026-12-31'));
        const mutations = [
            t => { t.source.number = '7'; }, t => { t.source.date = '2026-12-31'; },
            t => { t.employee.id = t.source.id; }, t => { t.source.id = actor.id; },
            t => { t.amount = '01.00'; }, t => { t.form.reason = 'different'; },
            t => { t.currency = 'USD'; }, t => { t.date = source.date; },
        ];
        if (first.terms.period) mutations.push(t => { t.period.end = shopDate; }, t => { t.amount = '0.01'; },
            t => { t.period.earned = '100.00'; }, t => { t.account = account; });
        else mutations.push(t => { t.account = null; }, t => { t.amount = '0.00'; });
        if (first.terms.allocation) mutations.push(t => { t.allocation.amount = '100.00'; }, t => { t.allocation = null; });
        else mutations.push(t => { t.allocation = allocation; });
        for (const mutate of mutations) {
            const card = structuredClone(first);
            mutate(card.terms);
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, request));
        }
        for (const key of ['source', 'employee', 'account', 'allocation'].filter(key => next.terms[key])) {
            const card = structuredClone(next);
            card.terms[key].id = record.id;
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, revised, first));
        }
    });

    test(action + ' keeps uncertain attempts across a stop until the exact inverse is verified', async () => {
        const first = await review(action);
        const next = await review(action, first);
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const payrollReversalStore = recoveryStore(btoa('r'.repeat(32)), storage, 'assistant.web.payroll_reversals.v1');
        let receipt, status, confirms = 0;
        const services = { store: empty, recordStore: empty, payrollReversalStore, elapsed: () => 0,
            send: async (path, body) => {
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'payroll_reversals/capabilities') return reply(capabilities);
                if (path === 'payroll_reversals/prepare') return reply(first);
                if (path === 'payroll_reversals/revise') return reply(next);
                if (path === 'payroll_reversals/confirm') {
                    confirms++;
                    const { action_ref, ...proof } = body;
                    receipt = { ...proof, kind: 'record_result', state: 'saved', action, company_id: company.id, record, saved_at: time };
                    return reply(receipt, 'reversed');
                }
                if (path === 'payroll_reversals/status') return status;
                throw Error('NOT_FOUND');
            } };
        const ui = workspace(config, services);
        await ui.start();
        ui.chooseRecord(action);
        assert.deepEqual(ui.recordForm, { number: '', reason: '' });
        Object.assign(ui.recordForm, form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        ui.editRecord();
        ui.recordForm.reason = next.terms.form.reason;
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        await ui.saveRecord(first.review_ref, click);
        await ui.saveRecord(next.review_ref, { type: 'click', isTrusted: false });
        await ui.saveRecord(next.review_ref, { type: 'keydown', isTrusted: true });
        assert.equal(confirms, 0);
        await ui.saveRecord(next.review_ref, click);
        assert.equal(ui.phase, 'recordPending', ui.error);
        assert.equal(ui.recordForm, null);
        const proof = await payrollReversalStore.read();
        assert.equal(proof.entity_digests.length, 6);
        assert.equal(proof.target_digest, await digest({ id: null, number: source.number }));
        for (const key of ['number', 'reason', 'terms', 'action_ref', 'source', 'employee']) assert.ok(!(key in proof));
        await assert.rejects(recordRecovery({ ...config, actor: employee.id }, services).browse(), /DENIED_WITHOUT_DATA/);
        const restored = workspace({ ...config, enabled: false, payroll: false, payrollReversals: false, records: false }, services);
        await restored.start();
        assert.equal(restored.phase, 'recordPending');
        assert.ok(restored.isPayrollReversal());
        const { request_key, operation_ref, client_event_id, payload_digest, company_id } = receipt;
        for (const invalid of [reply(receipt), reply(receipt, 'reversed'), reply({ ...receipt, company_id: actor.id }, 'posted'),
            reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'),
            reply({ ...receipt, record: { ...record, number: '7' } }, 'posted'),
            ...[company, actor, source, employee, next.terms.account, next.terms.allocation].filter(Boolean)
                .map(({ id }) => reply({ ...receipt, record: { ...record, id } }, 'posted')),
            ...['unknown', 'in_progress', 'rejected'].map(state => reply({ ...version, kind: 'record_status', request_key,
                operation_ref, client_event_id, payload_digest, company_id, state, checked_at: time }))]) {
            status = invalid;
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending');
            assert.deepEqual(await payrollReversalStore.read(), proof);
        }
        status = reply(receipt, 'posted');
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved', restored.error);
        assert.ok(restored.receiptHasEffect);
        assert.equal(restored.recordStatus, 'posted');
        assert.equal(items.size, 0);
        assert.equal(confirms, 1);
    });
}

test('only a matching absence enables withdrawal and cancellation focuses the mounted heading', async () => {
    const card = await review(actions[0]);
    let saved, cancellation, match = false;
    const payrollReversalStore = {
        read: async () => saved,
        save: async proof => { saved = proof; },
        forget: async () => { saved = null; },
    };
    const ui = workspace(config, { store: empty, recordStore: empty, payrollReversalStore, elapsed: () => 0,
        send: async (path, body) => {
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'payroll_reversals/capabilities') return reply(capabilities);
            if (path === 'payroll_reversals/prepare') return reply(card);
            if (path === 'payroll_reversals/confirm') throw Error('UNAVAILABLE');
            if (path === 'payroll_reversals/status') {
                const { review_ref, revision, expires_at, review_digest, company_id } = saved;
                return reply({ ...body, kind: 'record_status', state: 'known_absent', checked_at: time, company_id,
                    review_ref, revision, expires_at, review_digest, lookup_id: match ? body.lookup_id : crypto.randomUUID() });
            }
            if (path === 'payroll_reversals/cancel') {
                const { request_key, ...parent } = body;
                cancellation = parent;
                return reply({ ...parent, kind: 'record_status', state: 'cancelled' });
            }
            throw Error('NOT_FOUND');
        } });
    await ui.start();
    ui.chooseRecord(card.action);
    Object.assign(ui.recordForm, form);
    await ui.prepareRecord();
    await ui.saveRecord(card.review_ref, click);
    await ui.checkRecord();
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordPending');
    assert.ok(saved);
    assert.equal(cancellation, undefined);
    match = true;
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordAbsent', ui.error);
    let focused;
    const heading = { closest() {}, scrollIntoView() {}, focus() { focused = ui.phase; } };
    ui.$el = { querySelector: selector => selector === '.aw-records h2' ? heading : null };
    ui.init();
    ui.$nextTick = callback => callback();
    await ui.cancelRecord();
    assert.deepEqual(cancellation, { ...version, operation_ref: card.operation_ref, review_ref: card.review_ref, revision: 1 });
    assert.equal(focused, 'recordCancelled');
    assert.equal(saved, null);
});

test('cancelling before review returns keyboard focus to the initiating reversal action', () => {
    const ui = recordControls(config, {}, assert.fail, () => true, Date.now, () => null);
    let focused;
    Object.assign(ui, { phase: 'recordEdit', recordAction: actions[1], recordActions: actions,
        $nextTick: callback => callback(), $root: { querySelectorAll: () => actions.map(recordAction => ({
            dataset: { recordAction }, focus() { focused = [recordAction, ui.phase]; },
        })) } });
    ui.cancelRecord();
    assert.deepEqual(focused, [actions[1], 'idle']);
});
