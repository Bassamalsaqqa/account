import assert from 'node:assert/strict';
import test from 'node:test';
import examples from '../../contracts/assistant/payroll/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { payrollInput, payrollVersion } from '../../resources/js/assistant/record-payroll.js';
import { recordRecovery } from '../../resources/js/assistant/record-recovery.js';
import { checkRecordReview, recordRequest } from '../../resources/js/assistant/record-terms.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const { company, actor } = sale.enabled;
const config = { company: company.id, actor: actor.id, enabled: true, workflows: true, records: true, payroll: true, baseCurrency: 'ILS' };
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, started: time, time, shopDate, recordStatus });
const employee = { id: '01JSZX6QRP3T8X14AA00000101', code: '0012', label: 'سلمى' };
const account = { id: '01JSZX6QRP3T8X14AA00000102', label: 'صندوق المحل' };
const source = { id: '01JSZX6QRP3T8X14AA00000103', number: '0007', outstanding: '125.01', remaining: '25.00' };
const record = { id: '01JSZX6QRP3T8X14AA00000104', number: 'PAY-0008' };
const cash = { employee_code: employee.code, account: account.label, amount: '100.01' };
const salary = { employee_code: employee.code, period_start: '2026-12-01', period_end: shopDate,
    base_salary: '100.00', bonus: '0.02', deduction: '0.01', advance_number: source.number, advance_amount: '100.01' };
const forms = { 'employee.advance': cash, 'salary.entry': salary, 'salary.payment': { ...cash, salary_number: source.number } };
const capabilities = { ...payrollVersion, kind: 'record_capabilities', company, actor, actions: Object.keys(forms) };
const empty = { read: async () => null };

async function review(action, previous) {
    const entry = action === 'salary.entry';
    const form = { ...forms[action] };
    if (previous) form[entry ? 'advance_amount' : 'amount'] = '100.00';
    const allocation = { ...source, remaining: previous ? '25.01' : '25.00' };
    const terms = { form, employee, currency: 'ILS', date: shopDate, account: entry ? null : account,
        advance: entry ? allocation : null, salary: action === 'salary.payment' ? allocation : null,
        earned: entry ? '100.01' : null, net: entry ? (previous ? '0.01' : '0.00') : null };
    return { ...payrollVersion, action, company, actor, terms, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: previous?.operation_ref ?? crypto.randomUUID(), review_ref: crypto.randomUUID(),
        revision: previous ? 2 : 1, expires_at: '2026-12-30T09:05:00Z', action_ref: (previous ? 'b' : 'a').repeat(43),
        review_digest: await digest({ action, terms }) };
}

test('all six payroll operations use the pinned closed wire profile', async () => {
    for (const verb of ['capabilities', 'prepare', 'revise', 'confirm', 'status', 'cancel']) {
        assert.ok(examples[verb].length);
        for (const { request, response } of examples[verb]) {
            const result = await post('payroll/' + verb, request, 'csrf', async path => {
                assert.equal(path, '/api/assistant/v1/payroll/' + verb);
                return Response.json(response, { headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time,
                    'X-Assistant-Started-At': time, 'X-Assistant-Shop-Date': shopDate,
                    ...(response.kind === 'record_result' ? { 'X-Assistant-Record-Status': 'posted' } : {}) } });
            });
            assert.deepEqual(result, reply(response, response.kind === 'record_result' ? 'posted' : null));
        }
    }
    await assert.rejects(post('staff/prepare', examples.prepare[0].request, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('a browser must not silently join payroll codes, labels or amounts across pasted lines', () => {
    const ui = recordControls(config, {}, assert.fail, () => true);
    for (const [field, value] of [['employee_code', '0\n01'], ['account', 'Box\r\n1'], ['amount', '١٢\n٣٤'],
        ['salary_number', 'S\r12'], ['base_salary', '12\n34'], ['advance_amount', '10\u202800']]) {
        let blocked = false;
        const target = { dataset: { recordField: field }, value: 'prior' };
        ui.guardRecordPaste({ target, clipboardData: { getData: () => value }, preventDefault() { blocked = true; } });
        assert.equal(blocked, true);
        assert.equal(target.value, 'prior');
        assert.equal(ui.recordProblem, field);
        assert.equal(ui.error, 'record_single_line');
        ui.guardRecordPaste({ target, clipboardData: { getData: () => '0012' }, preventDefault: assert.fail });
    }
});

test('combined menu requires explicit payroll opt-in and exact grants', async () => {
    for (const override of [{ payroll: 1 }, { payroll: 'true' }, { payroll: undefined }, { workflows: false },
        { records: false }, { enabled: false }, { baseCurrency: 'USD' }, {}]) {
        const enabled = !Object.keys(override).length;
        const base = { ...records.capabilities[0].response, company, actor };
        const ui = recordControls({ ...config, ...override, recordMenu: true }, {}, async (_, path, request) => {
            if (!enabled) return reply(base);
            assert.equal(path, 'records/menu');
            assert.deepEqual(request.profiles, ['records', 'payroll']);
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: [base, { ...capabilities, actions: ['employee.advance'] }] });
        }, () => true);
        await ui.loadRecords(1);
        assert.deepEqual(ui.recordActions, enabled ? [...base.actions, 'employee.advance'] : base.actions);
    }
});

test('local typing is exact, wire money is canonical and an offset is explicit', () => {
    const prepare = changes => recordRequest('salary.entry', { ...salary, ...changes }, null, shopDate).form;
    assert.equal(payrollInput({ amount: '١٠٠٫٠١' }).amount, '100.01');
    assert.throws(() => payrollInput({ amount: '١٫٠٠١' }));
    assert.throws(() => payrollInput({ amount: ' 10' }));
    assert.deepEqual(prepare({}), salary);
    assert.equal(prepare({ advance_number: null, advance_amount: null }).advance_amount, null);
    for (const changes of [{ employee_code: ' 0012' }, { employee_code: 'a\u202eb' }, { period_start: '2025-02-29' },
        { period_end: '2026-11-30' }, { period_end: '2026-12-31' }, { advance_number: null }, { advance_amount: null },
        { advance_amount: '100.02' }, { base_salary: '999999999999.99' }, { deduction: '100.02' }, { notes: '' }]) {
        assert.throws(() => prepare(changes));
    }
    for (const amount of [1, '0.00', '1.0', '01.00', '1e2', '1.001', '-1.00', '1000000000000.00']) {
        assert.throws(() => recordRequest('employee.advance', { ...cash, amount }, null, shopDate));
    }
});

for (const [action, form] of Object.entries(forms)) {
    test(action + ' checks revised identities and reconciles the full economic effect', async () => {
        const first = await review(action);
        const next = await review(action, first);
        const request = recordRequest(action, next.terms.form, first, shopDate);
        await checkRecordReview(reply(next), config, request, first);
        assert.throws(() => recordRequest(action, { ...form, employee_code: '12' }, first, shopDate));
        const changes = [
            terms => { terms.employee.id = record.id; },
            terms => { terms.employee.id = company.id; },
            terms => { terms.form.employee_code = terms.employee.code = '12'; },
            terms => { terms.date = '2026-12-29'; },
            terms => { terms.currency = 'USD'; },
            terms => { terms.earned = '101.01'; },
            terms => { terms.net = '0.00'; },
        ];
        if (next.terms.account) changes.push(terms => { terms.account.id = record.id; }, terms => { terms.account.label = 'Other'; });
        if (next.terms.salary || next.terms.advance) changes.push(
            terms => { (terms.salary ?? terms.advance).remaining = '25.02'; },
            terms => { (terms.salary ?? terms.advance).id = record.id; },
            terms => { Object.assign(terms.salary ?? terms.advance, { outstanding: '200.00', remaining: '100.00' }); });
        for (const mutate of changes) {
            const card = structuredClone(next);
            mutate(card.terms);
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, request, first));
        }
    });

    test(action + ' requires a deliberate current confirmation and recovers without resubmission', async () => {
        const first = await review(action);
        const next = await review(action, first);
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const payrollStore = recoveryStore(btoa('p'.repeat(32)), storage, 'assistant.web.payroll.v1');
        let receipt, status, confirms = 0;
        const services = { store: empty, recordStore: empty, payrollStore, elapsed: () => 0,
            send: async (path, body) => {
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'payroll/capabilities') return reply({ ...capabilities, actions: [action] });
                if (path === 'payroll/prepare') return reply(first);
                if (path === 'payroll/revise') return reply(next);
                if (path === 'payroll/confirm') {
                    confirms++;
                    const { action_ref, ...proof } = body;
                    receipt = { ...proof, kind: 'record_result', state: 'saved', action, company_id: company.id, record, saved_at: time };
                    throw Error('UNAVAILABLE');
                }
                if (path === 'payroll/status') return status;
                throw Error('NOT_FOUND');
            } };
        const ui = workspace(config, services);
        await ui.start();
        ui.chooseRecord(action);
        Object.assign(ui.recordForm, form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        ui.editRecord();
        Object.assign(ui.recordForm, next.terms.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        const click = { type: 'click', isTrusted: true };
        await ui.saveRecord(first.review_ref, click);
        await ui.saveRecord(next.review_ref, { type: 'click', isTrusted: false });
        await ui.saveRecord(next.review_ref, { type: 'keydown', isTrusted: true });
        assert.equal(confirms, 0);
        await ui.saveRecord(next.review_ref, click);
        assert.equal(ui.phase, 'recordPending', ui.error);
        assert.equal(ui.recordForm, null);
        const proof = await payrollStore.read();
        assert.deepEqual(Object.keys(proof).sort(), ['action_digest', 'client_event_id', 'company_id', 'dispatched',
            'entity_digests', 'expires_at', 'operation_ref', 'payload_digest', 'payroll_version', 'protocol_version',
            'request_key', 'review_digest', 'review_ref', 'revision', 'target_digest']);
        await assert.rejects(recordRecovery({ ...config, actor: employee.id }, services).browse(), /DENIED_WITHOUT_DATA/);
        const restored = workspace({ ...config, enabled: false, payroll: false, records: false, workflows: false }, services);
        await restored.start();
        assert.equal(restored.phase, 'recordPending');
        for (const invalid of [reply(receipt), reply(receipt, 'changed'), reply({ ...receipt, company_id: actor.id }, 'posted'),
            reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'),
            reply({ ...receipt, record: { ...record, number: '' } }, 'posted'),
            ...[company, actor, employee, next.terms.account, next.terms.salary, next.terms.advance].filter(Boolean)
                .map(({ id }) => reply({ ...receipt, record: { ...record, id } }, 'posted'))]) {
            status = invalid;
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending');
            assert.equal(items.size, 1);
        }
        const { request_key, operation_ref, client_event_id, payload_digest, company_id } = receipt;
        for (const state of ['unknown', 'in_progress', 'rejected']) {
            status = reply({ ...payrollVersion, kind: 'record_status', request_key, operation_ref,
                client_event_id, payload_digest, company_id, state, checked_at: time }, null);
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending', state);
            assert.equal(restored.error, '');
            assert.deepEqual(await payrollStore.read(), proof);
        }
        status = reply(receipt, action === 'salary.payment' ? 'reversed' : 'posted');
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved', restored.error);
        assert.equal(restored.recordStatus, status.recordStatus);
        assert.equal(items.size, 0);
        assert.equal(confirms, 1);
    });
}

test('stopping payroll strips the review and allows targeted cancellation', async () => {
    const card = await review('employee.advance');
    const flags = { ...config };
    const paths = [];
    const ui = workspace(flags, { store: empty, recordStore: empty, payrollStore: empty, elapsed: () => 0,
        send: async (path, body) => {
            if (path === 'capabilities') return reply(sale.enabled);
            if (!path.startsWith('payroll/')) throw Error('NOT_FOUND');
            paths.push(path);
            if (path === 'payroll/capabilities') return reply(capabilities);
            if (path === 'payroll/prepare') return reply(card);
            const { request_key, ...parent } = body;
            return reply({ ...parent, kind: 'record_status', state: 'cancelled' });
        } });
    await ui.start();
    ui.chooseRecord(card.action);
    Object.assign(ui.recordForm, cash);
    await ui.prepareRecord();
    flags.payroll = false;
    await ui.saveRecord(card.review_ref, { type: 'click', isTrusted: true });
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordCard, null);
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled', ui.error);
    assert.deepEqual(paths, ['payroll/capabilities', 'payroll/prepare', 'payroll/cancel']);
});
