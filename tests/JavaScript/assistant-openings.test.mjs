import assert from 'node:assert/strict';
import test from 'node:test';
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { openingInput } from '../../resources/js/assistant/record-openings.js';
import { recordRecovery } from '../../resources/js/assistant/record-recovery.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { checkRecordReview, recordRequest } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const version = { protocol_version: 1, opening_version: 1 };
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, started: time, time, shopDate, recordStatus });
const { company, actor } = sale.enabled;
const config = { enabled: true, records: true, openings: true, locale: 'ar', company: company.id, actor: actor.id };
const customer = 'customer.opening', vendor = 'vendor.opening';
const capabilities = { ...version, kind: 'record_capabilities', company, actor, actions: [customer, vendor] };
const form = { party_code: '0012', opening_date: '2024-02-29', due_date: '2024-03-01',
    amount: '999999999999.99', original_reference: 'دفتر ٠٠٤' };
const party = { id: '01JSZX6QRP3T8X14AA00000101', code: form.party_code, label: 'مكتبة' };
const record = { id: '01JSZX6QRP3T8X14AA00000102', number: null };

async function review(action, changes = {}, previous) {
    const terms = { form, party, side: action === customer ? 'customer' : 'vendor',
        direction: action === customer ? 'receivable' : 'payable', currency: 'ILS', ...changes };
    return { ...version, action, company, actor, terms, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: previous?.operation_ref ?? crypto.randomUUID(), review_ref: crypto.randomUUID(),
        revision: previous ? 2 : 1, expires_at: '2026-12-30T09:05:00Z', action_ref: (previous ? 'b' : 'a').repeat(43),
        review_digest: await digest({ action, terms }) };
}

test('normalize the typed amount only, preserving Arabic references and leading zeros', () => {
    for (const value of ['١٢٥٫٥', '125.50', '۱۲۵٫۵']) {
        const draft = { ...form, party_code: '٠٠١', amount: value, due_date: '' };
        const wire = openingInput(draft);
        assert.deepEqual(wire, { ...draft, due_date: null, amount: '125.50' });
        assert.equal(draft.amount, value);
    }
    assert.throws(() => openingInput({ ...form, amount: '١٫٢٣٤' }), error => error.field === 'amount');
});

test('exact opening fields and closed transport preserve codes, dates and decimal strings', async () => {
    for (const party_code of ['0012', 'س-٠١', 'أ\u0640م\u064eل،١', 'A'.repeat(64)]) {
        const fields = { ...form, party_code, amount: '0.01', due_date: null, original_reference: null };
        assert.deepEqual(recordRequest(customer, fields, null, shopDate).form, fields);
    }
    for (const [key, values] of Object.entries({
        party_code: [12, '', ' A', 'A ', 'A'.repeat(65), 'A\u202eB', 'A\u200bB', '<A>', 'a\ufb50'],
        opening_date: ['2026-12-31', '2025-02-29', '2024-2-9', '0099-02-28'], due_date: ['2025-04-31', '', '0001-01-01'],
        amount: [1, '0.00', '00.01', '12', '12.0', '1.001', '1000000000000.00', '-1.00', '1e1', ' 1.00'],
        original_reference: ['e\u0301', 'a\nb', 'a\u2066', 'a'.repeat(101), '<a>', ' 01', '01 ', '\u2800'], extra: [null],
    })) {
        for (const value of values) assert.throws(() => recordRequest(customer, { ...form, [key]: value }, null, shopDate));
    }
    const body = recordRequest(vendor, form, null, shopDate);
    const card = await review(vendor);
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate };
    const send = async path => {
        assert.equal(path, '/api/assistant/v1/openings/prepare');
        return Response.json(card, { headers });
    };
    assert.deepEqual(await post('openings/prepare', body, 'csrf', send), reply(card, null));
    await assert.rejects(post('records/prepare', body, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('openings/prepare', { ...body, correction_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
    delete headers['X-Assistant-Shop-Date'];
    await assert.rejects(post('openings/prepare', body, 'csrf', send), /UNVERIFIED/);
});

test('a matching digest alone cannot authorize a different debt or revised party', async () => {
    const body = recordRequest(customer, form, null, shopDate);
    const card = await review(customer);
    await checkRecordReview(reply(card), config, body);
    for (const change of [{ side: 'vendor' }, { direction: 'payable' }, { currency: 'USD' },
        { party: { ...party, code: '12' } }, { party: { ...party, label: 'A\u202eB' } },
        ...[{ amount: '3.00' }, { opening_date: shopDate }, { due_date: null }, { original_reference: null }]
            .map(delta => ({ form: { ...form, ...delta } }))]) {
        await assert.rejects(checkRecordReview(reply(await review(customer, change)), config, body));
    }
    for (const override of [{ actor: party.id }, { company: party.id }, { openings: false }, { records: false }]) {
        await assert.rejects(checkRecordReview(reply(card), { ...config, ...override }, body));
    }
    const revised = recordRequest(customer, form, card, shopDate);
    const changed = await review(customer, { party: { ...party, id: record.id } }, card);
    await assert.rejects(checkRecordReview(reply(changed), config, revised, card));
    assert.throws(() => recordRequest(vendor, form, card, shopDate));
    assert.throws(() => recordRequest(customer, { ...form, party_code: '12' }, card, shopDate));
});

test('openings require explicit opt-in and ordered grants, independently of inventory', async () => {
    const base = { ...records.capabilities[0].response, company, actor };
    for (const override of [{ openings: undefined }, { openings: 1 }, { records: false }, { enabled: false }]) {
        const ui = recordControls({ ...config, ...override }, {}, async (_, path) => {
            assert.equal(path, 'records/capabilities');
            return reply(base);
        }, () => true);
        await ui.loadRecords(1);
        assert.deepEqual(ui.recordActions, base.actions);
    }
    for (const actions of [[], [vendor], [customer], [customer, vendor], [vendor, customer], [vendor, vendor], ['stock.transfer']]) {
        const ui = recordControls({ ...config, recordMenu: true }, {}, async (_, path, body) => {
            assert.equal(path, 'records/menu');
            assert.deepEqual(body.profiles, ['records', 'openings']);
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: [base, { ...capabilities, actions }] });
        }, () => true);
        if (actions[0] === 'stock.transfer' || (actions.length === 2 && actions[0] !== customer)) {
            await assert.rejects(ui.loadRecords(1));
            assert.deepEqual(ui.recordActions, []);
        } else {
            await ui.loadRecords(1);
            assert.deepEqual(ui.recordActions, [...base.actions, ...actions]);
        }
    }
});

for (const finalStatus of ['posted', 'reversed']) {
    test('a lost supplier confirmation stays pending until the exact ' + finalStatus + ' result is verified', async () => {
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const openingStore = recoveryStore(btoa('o'.repeat(32)), storage, 'assistant.web.openings.v1');
        const empty = { read: async () => null };
        const first = await review(vendor);
        const next = await review(vendor, { form: { ...form, amount: '12.34', due_date: null, original_reference: null } }, first);
        let receipt, status, confirmations = 0;
        const services = { store: empty, recordStore: empty, openingStore, elapsed: () => 0,
            send: async (path, body) => {
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'openings/capabilities') return reply({ ...capabilities, actions: [vendor] });
                if (path === 'openings/prepare') return reply(first);
                if (path === 'openings/revise') return reply(next);
                if (path === 'openings/confirm') {
                    confirmations++;
                    const { action_ref, ...proof } = body;
                    receipt = { ...proof, kind: 'record_result', state: 'saved', action: vendor, company_id: company.id, record, saved_at: time };
                    if (finalStatus === 'reversed') return reply(receipt, 'reversed');
                    throw Error('UNAVAILABLE');
                }
                if (path === 'openings/status') return status;
                throw Error('NOT_FOUND');
            } };
        const ui = workspace(config, services);
        await ui.start();
        ui.chooseRecord(customer);
        assert.equal(ui.phase, 'idle');
        ui.chooseRecord(vendor);
        Object.assign(ui.recordForm, form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        ui.editRecord();
        Object.assign(ui.recordForm, { amount: '12.34', due_date: '', original_reference: '' });
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        await ui.saveRecord(first.review_ref);
        assert.equal(confirmations, 0);
        ui.recordActions = [];
        await ui.saveRecord(next.review_ref);
        assert.equal(confirmations, 0);
        ui.recordActions = [vendor];
        await ui.saveRecord(next.review_ref);
        assert.equal(ui.phase, 'recordPending', ui.error);
        assert.equal(ui.recordForm, null);
        const proof = await openingStore.read();
        assert.equal(proof.entity_digests.length, 3);
        assert.deepEqual(Object.keys(proof).sort(), ['action_digest', 'client_event_id', 'company_id', 'dispatched',
            'entity_digests', 'expires_at', 'opening_version', 'operation_ref', 'payload_digest', 'protocol_version',
            'request_key', 'review_digest', 'review_ref', 'revision']);
        await assert.rejects(recordRecovery({ ...config, actor: party.id }, services).browse(), /DENIED_WITHOUT_DATA/);
        const restored = workspace({ ...config, enabled: false, records: false, openings: false }, services);
        await restored.start();
        assert.equal(restored.phase, 'recordPending');
        for (const invalid of [reply(receipt), reply(receipt, 'draft'), reply({ ...receipt, action: customer }, 'posted'),
            reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'), reply({ ...receipt, company_id: actor.id }, 'posted'),
            reply({ ...receipt, record: { ...record, number: '1' } }, 'posted'),
            ...[company, actor, party].map(({ id }) => reply({ ...receipt, record: { id, number: null } }, 'posted'))]) {
            status = invalid;
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending');
            assert.equal(items.size, 1);
        }
        status = reply(receipt, finalStatus);
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved', restored.error);
        assert.equal(restored.recordStatus, finalStatus);
        assert.equal(items.size, 0);
        assert.equal(confirmations, 1);
    });
}

test('a customer proposal can be cancelled without confirming or reversing anything', async () => {
    const card = await review(customer);
    const paths = [];
    const empty = { read: async () => null };
    const ui = workspace({ ...config, locale: 'en' }, { store: empty, recordStore: empty, openingStore: empty,
        elapsed: () => 0, send: async (path, body) => {
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'records/capabilities') return reply({ ...records.capabilities[0].response, company, actor });
            paths.push(path);
            if (path === 'openings/capabilities') return reply(capabilities);
            if (path === 'openings/prepare') return reply(card);
            const { request_key, ...parent } = body;
            return reply({ ...parent, kind: 'record_status', state: 'cancelled' });
        } });
    await ui.start();
    ui.chooseRecord(customer);
    Object.assign(ui.recordForm, form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled', ui.error);
    assert.deepEqual(paths, ['openings/capabilities', 'openings/prepare', 'openings/cancel']);
});
