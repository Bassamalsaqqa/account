import test from 'node:test';
import assert from 'node:assert/strict';
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const version = { protocol_version: 1, inventory_version: 1 };
const action = 'stock.transfer';
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, started: time, time, shopDate, recordStatus });
const { company, actor } = sale.enabled;
const config = { enabled: true, records: true, inventory: true, locale: 'ar', actor: actor.id, company: company.id };
const capabilities = { ...version, company, actor, kind: 'record_capabilities', actions: [action] };
const form = { product: 'SKU-1', source: 'WH-A', destination: 'WH-B', unit_code: 'BOX',
    quantity: '2.5', lot_number: 'A-001', reason: 'تزويد الفرع' };
const named = (n, label) => ({ id: '01JSZX6QRP3T8X14AA0000010' + n, label });
const terms = {
    form, movement_date: shopDate, product: named(1, 'أقلام'), source: named(2, 'الرئيسي'), destination: named(3, 'الفرع'),
    unit: named(4, 'علبة'), base_unit: named(5, 'قطعة'), conversion_to_base: '4.000000',
    quantity_base: '10.000000', source_after: '3.000000', destination_after: '12.000000',
    lot: { id: named(6).id, number: form.lot_number, expiry_date: '2027-01-01' },
};
const record = { id: named(7).id, incoming_id: named(8).id, number: null };
async function review(snapshot = terms, previous) {
    return { ...version, company, actor, action, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: previous?.operation_ref ?? crypto.randomUUID(), review_ref: crypto.randomUUID(),
        revision: previous ? 2 : 1, expires_at: '2026-12-30T09:05:00Z', action_ref: (previous ? 'b' : 'a').repeat(43),
        terms: snapshot, review_digest: await digest({ action, terms: snapshot }) };
}

test('inventory transport uses only its own closed contract and requires a shop date', async () => {
    const request = recordRequest(action, form, null, shopDate);
    const card = await review();
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate };
    const send = async path => {
        assert.equal(path, '/api/assistant/v1/inventory/prepare');
        return Response.json(card, { headers });
    };
    assert.deepEqual(await post('inventory/prepare', request, 'csrf', send), reply(card, null));
    await assert.rejects(post('records/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('inventory/prepare', { ...request, purchase_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
    delete headers['X-Assistant-Shop-Date'];
    await assert.rejects(post('inventory/prepare', request, 'csrf', send), /UNVERIFIED/);
});

test('exact selectors, explicit units, reasons and positive ASCII quantities only', () => {
    assert.deepEqual(recordRequest(action, form, null, shopDate).form, form);
    assert.equal(recordRequest(action, { ...form, lot_number: '' }, null, shopDate).form.lot_number, null);
    for (const [field, values] of [
        ['product', [1, null, '', ' A', 'A\u00a0', 'a'.repeat(101)]],
        ['source', ['a\u0085b', 'a\u202eb']], ['destination', [form.source, '']],
        ['unit_code', [null, '', 'a'.repeat(33)]], ['reason', ['', 'x\ny', 'a'.repeat(201)]],
        ['lot_number', [' ', ' LOT', 'a'.repeat(101)]],
        ['quantity', [2, '٢', '2 ', '0', '0.000000', '0.0000001', '01', '1e2', '-1', '100000000000000']],
    ]) {
        for (const value of values) assert.throws(() => recordRequest(action, { ...form, [field]: value }, null, shopDate), { field });
    }
    for (const [field, value] of [['source', 'Wh-Transit'], ['destination', 'WH-TRANSIT'],
        ['destination', form.source.toLowerCase()], ['reason', '\u200bRestock'], ['unit_code', 'b\u061cx'],
        ['reason', '\u{1d159}Restock'], ['unit_code', 'A\u{1d176}'], ['source', '\u{e0020}A']]) {
        assert.throws(() => recordRequest(action, { ...form, [field]: value }, null, shopDate), { field });
    }
    assert.throws(() => recordRequest(action, { ...form, cost: '0' }, null, shopDate));
});

test('fresh digests cannot excuse a different transfer, invalid lot, inexact conversion or impossible balance', async () => {
    const request = recordRequest(action, form, null, shopDate);
    await checkRecordReview(reply(await review()), config, request);
    const noLot = { ...terms, lot: null, form: { ...form, lot_number: null } };
    await checkRecordReview(reply(await review(noLot)), config, recordRequest(action, noLot.form, null, shopDate));
    for (const patch of [
        { movement_date: '2026-12-29' }, { destination: terms.source }, { product: named(1, '') },
        { form: { ...form, reason: 'Other' } }, { unit: terms.base_unit }, { lot: null },
        { lot: { ...terms.lot, number: 'B' } }, { lot: { ...terms.lot, expiry_date: '2026-12-29' } },
        { lot: { ...terms.lot, expiry_date: '2027-02-29' } }, { conversion_to_base: '4.000001' },
        { quantity_base: '10.000001' }, { quantity_base: '10' }, { source_after: '-1.000000' },
        { source_after: '99999999999999.999999' }, { destination_after: '9.999999' }, { value: '10.00' },
    ]) await assert.rejects(checkRecordReview(reply(await review({ ...terms, ...patch })), config, request));
    const fractional = { ...terms, form: { ...form, quantity: '0.000001' },
        conversion_to_base: '0.999999', quantity_base: '0.000001' };
    await assert.rejects(checkRecordReview(reply(await review(fractional)), config,
        recordRequest(action, fractional.form, null, shopDate)));
});

test('revision preserves physical balances and selected identities across a change of direction', async () => {
    const parent = await review();
    const reversed = { ...terms, form: { ...form, source: form.destination, destination: form.source, quantity: '0.5' },
        source: terms.destination, destination: terms.source, quantity_base: '2.000000',
        source_after: '0.000000', destination_after: '15.000000' };
    const request = recordRequest(action, reversed.form, parent, shopDate);
    await checkRecordReview(reply(await review(reversed, parent)), config, request, parent);
    for (const patch of [{ source: named(9, 'الفرع') }, { destination: named(9, 'الرئيسي') },
        { product: named(9, 'أقلام') }, { unit: named(9, 'علبة') }, { base_unit: named(9, 'قطعة') },
        { lot: { ...terms.lot, id: named(9).id } }, { lot: { ...terms.lot, expiry_date: '2028-01-01' } },
        { conversion_to_base: '2.000000', quantity_base: '1.000000', source_after: '1.000000', destination_after: '14.000000' },
        { source_after: '1.000000' }, { destination_after: '16.000000' }]) {
        await assert.rejects(checkRecordReview(reply(await review({ ...reversed, ...patch }, parent)), config, request, parent));
    }
});

const empty = { read: async () => null };
test('both switches and inventory discovery are required', async () => {
    for (const [records, inventory, granted] of [[false, true, true], [true, undefined, true], [true, false, true],
        [true, true, false], [true, true, true]]) {
        const calls = [];
        const ui = workspace({ ...config, records, inventory }, { store: empty, recordStore: empty, inventoryStore: empty,
            send: async path => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'inventory/capabilities') return reply({ ...capabilities, actions: granted ? [action] : [] });
                throw Error('NOT_FOUND');
            } });
        await ui.start();
        assert.equal(calls.includes('inventory/capabilities'), records && inventory === true);
        assert.equal(ui.newRecordActions().includes(action), records && inventory === true && granted);
    }
});

test('both movement identities must differ from every entity even when a late cancel returns the result', async () => {
    const parent = await review();
    const request = { ...version, operation_ref: parent.operation_ref, review_ref: parent.review_ref,
        revision: parent.revision, review_digest: parent.review_digest, request_key: crypto.randomUUID(),
        client_event_id: crypto.randomUUID(), action_ref: parent.action_ref };
    const { action_ref, ...event } = request;
    const result = { ...event, payload_digest: await digest(request), kind: 'record_result', state: 'saved',
        action, company_id: company.id, record, saved_at: time };
    assert.equal(await verifyResult(reply(result, 'posted'), parent), 'posted');
    for (const entity of [company, actor, terms.product, terms.source, terms.destination, terms.unit, terms.base_unit, terms.lot]) {
        for (const key of ['id', 'incoming_id']) {
            await assert.rejects(verifyResult(reply({ ...result, record: { ...record, [key]: entity.id } }, 'posted'), parent));
        }
    }
});

test('one deliberate transfer survives a lost reply and paused recovery until both movements are verified', async () => {
    const items = new Map();
    const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
        getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
    const inventoryStore = recoveryStore(btoa('i'.repeat(32)), storage, 'assistant.web.inventory.v1');
    const calls = [];
    let receipt, status;
    const first = await review();
    const next = await review({ ...terms, form: { ...form, reason: 'طلب الفرع' } }, first);
    const services = { store: empty, recordStore: empty, inventoryStore, elapsed: () => 0,
        send: async (path, body) => {
            calls.push(path);
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'inventory/capabilities') return reply(capabilities);
            if (path === 'inventory/prepare') return reply(first);
            if (path === 'inventory/revise') return reply(next);
            if (path === 'inventory/confirm') {
                const { action_ref, ...proof } = body;
                receipt = { ...proof, kind: 'record_result', state: 'saved', action, company_id: company.id, record, saved_at: time };
                throw Error('UNAVAILABLE');
            }
            if (path === 'inventory/status') return status;
            throw Error('NOT_FOUND');
        } };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord(action);
    Object.assign(ui.recordForm, form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    ui.editRecord();
    ui.recordForm.reason = next.terms.form.reason;
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    await ui.saveRecord(first.review_ref);
    assert.equal(items.size, 0);
    await ui.saveRecord(next.review_ref);
    assert.equal(ui.phase, 'recordPending', ui.error);
    assert.equal(ui.recordForm, null);
    assert.deepEqual(Object.keys(await inventoryStore.read()).sort(), ['action_digest', 'client_event_id', 'company_id',
        'dispatched', 'entity_digests', 'expires_at', 'inventory_version', 'operation_ref', 'payload_digest', 'protocol_version',
        'request_key', 'review_digest', 'review_ref', 'revision']);
    const retained = await inventoryStore.read();
    assert.equal(retained.entity_digests.length, 8);
    assert.ok(retained.entity_digests.every(hash => /^sha256:[a-f0-9]{64}$/.test(hash)));
    assert.ok(!JSON.stringify(retained).includes(terms.lot.id));
    const restored = workspace({ ...config, enabled: false, records: false, inventory: false }, services);
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    for (const invalid of [reply(receipt), reply(receipt, 'draft'), reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'),
        reply({ ...receipt, company_id: actor.id }, 'posted'), ...[{ id: record.id, number: null },
            { ...record, incoming_id: record.id }, { ...record, incoming_id: '123' }, { ...record, number: '1' },
            { ...record, id: terms.product.id }, { ...record, incoming_id: terms.lot.id },
            { ...record, cost: '0' }].map(record => reply({ ...receipt, record }, 'posted'))]) {
        status = invalid;
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordPending');
        assert.equal(items.size, 1);
        await restored.saveRecord(next.review_ref);
    }
    status = reply(receipt, 'posted');
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordSaved', restored.error);
    assert.deepEqual(restored.recordCard.record, record);
    assert.equal(restored.recordStatus, 'posted');
    assert.equal(restored.reopenAction(), '');
    assert.equal(items.size, 0);
    assert.equal(calls.filter(path => path === 'inventory/confirm').length, 1);
});
