import test from 'node:test';
import assert from 'node:assert/strict';
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import { correctionInput } from '../../resources/js/assistant/record-corrections.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, recordRequest, targetProof, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const version = { protocol_version: 1, correction_version: 1 };
const action = 'stock.damage';
const priced = 'stock.increase_priced';
const ordinary = ['stock.increase', 'stock.decrease', action, 'stock.dispose'];
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, started: time, time, shopDate, recordStatus });
const { company, actor } = sale.enabled;
const config = { enabled: true, records: true, inventory: true, corrections: true, locale: 'ar', actor: actor.id, company: company.id };
const capabilities = { ...version, company, actor, kind: 'record_capabilities', actions: ordinary };
const form = { product: 'SKU-1', warehouse: 'WH-A', expiry_date: null, unit_cost_base: null, unit_code: 'BOX',
    quantity: '2.5', lot_number: 'A-001', reason: 'علبة تالفة' };
const named = (n, label) => ({ id: '01JSZX6QRP3T8X14AA0000010' + n, label });
const terms = {
    form, movement_date: shopDate, product: named(1, 'أقلام'), warehouse: named(2, 'الرئيسي'), currency: 'ILS',
    unit: named(4, 'علبة'), base_unit: named(5, 'قطعة'), conversion_to_base: '4.000000',
    quantity_base: '10.000000', lot_after: '3.000000', warehouse_after: '12.000000',
    lot: { id: named(6).id, number: form.lot_number, expiry_date: '2027-01-01' },
};
const record = { id: named(7).id, number: null };
async function review(snapshot = terms, previous, action = 'stock.damage') {
    return { ...version, company, actor, action, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: previous?.operation_ref ?? crypto.randomUUID(), review_ref: crypto.randomUUID(),
        revision: previous ? 2 : 1, expires_at: '2026-12-30T09:05:00Z', action_ref: (previous ? 'b' : 'a').repeat(43),
        terms: snapshot, review_digest: await digest({ action, terms: snapshot }) };
}

test('correction transport uses only its own closed contract and requires a shop date', async () => {
    const request = recordRequest(action, form, null, shopDate);
    const card = await review();
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate };
    const send = async path => {
        assert.equal(path, '/api/assistant/v1/corrections/prepare');
        return Response.json(card, { headers });
    };
    assert.deepEqual(await post('corrections/prepare', request, 'csrf', send), reply(card, null));
    await assert.rejects(post('records/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('corrections/prepare', { ...request, purchase_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
    delete headers['X-Assistant-Shop-Date'];
    await assert.rejects(post('corrections/prepare', request, 'csrf', send), /UNVERIFIED/);
});

const empty = { read: async () => null };

test('a lost correction reply survives a pause and requires the original posted movement', async () => {
    const items = new Map();
    const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
        getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
    const correctionStore = recoveryStore(btoa('i'.repeat(32)), storage, 'assistant.web.corrections.v1');
    const calls = [];
    let receipt, status;
    const first = await review();
    const next = await review({ ...terms, form: { ...form, reason: 'تلف أثناء النقل' } }, first);
    const services = { store: empty, recordStore: empty, correctionStore, elapsed: () => 0,
        send: async (path, body) => {
            calls.push(path);
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'corrections/capabilities') return reply(capabilities);
            if (path === 'corrections/prepare') return reply(first);
            if (path === 'corrections/revise') return reply(next);
            if (path === 'corrections/confirm') {
                const { action_ref, ...proof } = body;
                receipt = { ...proof, kind: 'record_result', state: 'saved', action, company_id: company.id, record, saved_at: time };
                throw Error('UNAVAILABLE');
            }
            if (path === 'corrections/status') return status;
            throw Error('NOT_FOUND');
        } };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord(priced);
    assert.equal(ui.phase, 'idle');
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
    assert.deepEqual(Object.keys(await correctionStore.read()).sort(), ['action_digest', 'client_event_id', 'company_id', 'correction_version',
        'dispatched', 'entity_digests', 'expires_at', 'operation_ref', 'payload_digest', 'protocol_version',
        'request_key', 'review_digest', 'review_ref', 'revision']);
    const retained = await correctionStore.read();
    assert.equal(retained.entity_digests.length, 7);
    assert.ok(retained.entity_digests.every(hash => /^sha256:[a-f0-9]{64}$/.test(hash)));
    assert.ok(!JSON.stringify(retained).includes(terms.lot.id));
    const restored = workspace({ ...config, enabled: false, records: false, inventory: false, corrections: false }, services);
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    for (const invalid of [reply(receipt), reply(receipt, 'draft'), reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'),
        reply({ ...receipt, company_id: actor.id }, 'posted'), reply({ ...receipt, action: priced }, 'posted'),
        ...[company, actor, terms.product, terms.warehouse, terms.unit, terms.base_unit, terms.lot].map(({ id }) =>
            reply({ ...receipt, record: { id, number: null } }, 'posted')),
        ...[
            { ...record, incoming_id: record.id }, { ...record, incoming_id: '123' }, { ...record, number: '1' },
            { ...record, batch_id: named(8).id },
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
    assert.equal(calls.filter(path => path === 'corrections/confirm').length, 1);
});

test('older hosts keep their grants and grouped discovery cannot reorder or expand corrections', async () => {
    const base = { ...records.capabilities[0].response, company, actor };
    const transfer = { protocol_version: 1, inventory_version: 1, kind: 'record_capabilities', company, actor, actions: ['stock.transfer'] };
    for (const options of [{ corrections: undefined }, { inventory: false }, { records: false }, {}]) {
        const paths = [];
        const ui = recordControls({ ...config, ...options }, {}, async (_, path) => {
            paths.push(path);
            if (path === 'records/capabilities') return reply(base);
            if (path === 'inventory/capabilities') return reply(transfer);
            throw Error('NOT_FOUND');
        }, () => true);
        await ui.loadRecords(1);
        assert.equal(paths.includes('corrections/capabilities'), !Object.keys(options).length);
        assert.deepEqual(ui.recordActions, options.inventory === false || options.records === false
            ? base.actions : [...base.actions, 'stock.transfer']);
    }
    const menu = { protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu' };
    for (const actions of [ordinary, [...ordinary].reverse(), [...ordinary, 'stock.transfer']]) {
        const ui = recordControls({ ...config, recordMenu: true }, {}, async (_, path, body) => {
            assert.equal(path, 'records/menu');
            assert.deepEqual(body.profiles, ['records', 'inventory', 'corrections']);
            return reply({ ...menu, cards: [base, transfer, { ...capabilities, actions }] });
        }, () => true);
        if (actions === ordinary) {
            await ui.loadRecords(1);
            assert.deepEqual(ui.recordActions, [...base.actions, 'stock.transfer', ...ordinary]);
        } else {
            await assert.rejects(ui.loadRecords(1));
            assert.deepEqual(ui.recordActions, []);
        }
    }
});

test('cost, expiry and exact quantities belong only to their permitted actions', async () => {
    const localized = correctionInput(priced, { ...form, quantity: '٢٫٥', unit_cost_base: '٠' });
    assert.deepEqual(localized, { ...form, unit_cost_base: '0.00' });
    assert.throws(() => correctionInput(priced, { ...form, unit_cost_base: '1.001' }), { field: 'unit_cost_base' });
    for (const [name, patch] of [
        [priced, {}], [priced, { unit_cost_base: '0' }], [priced, { unit_cost_base: '1.001' }],
        [priced, { unit_cost_base: '-1.00' }], [action, { unit_cost_base: '0.00' }],
        [action, { expiry_date: shopDate }], [action, { warehouse: 'WH-Transit' }],
        [action, { quantity: '0.0000001' }], [action, { quantity: '100000000000000' }],
        [action, { reason: ' ' }], [action, { source: 'WH-A' }], ['stock.dispose', { lot_number: null }],
        ['stock.increase', { expiry_date: shopDate, lot_number: null }], ['stock.increase', { expiry_date: '2026-12-29' }],
    ]) assert.throws(() => recordRequest(name, { ...form, ...patch }, null, shopDate));
    const newLot = { ...terms, form: { ...form, expiry_date: shopDate }, lot: { ...terms.lot, id: null, expiry_date: shopDate },
        lot_after: terms.quantity_base };
    for (const [name, snapshot] of [
        ['stock.decrease', { ...terms, form: { ...form, lot_number: null }, lot: null, lot_after: null }],
        ['stock.dispose', { ...terms, lot: { ...terms.lot, expiry_date: '2026-12-29' } }],
        ['stock.increase', newLot],
        // Company stock may be in a different warehouse.
        ['stock.increase', { ...newLot, warehouse_after: terms.quantity_base }],
        [priced, { ...newLot, warehouse_after: terms.quantity_base, form: { ...newLot.form, unit_cost_base: '0.00' } }],
    ]) {
        const request = recordRequest(name, snapshot.form, null, shopDate);
        await checkRecordReview(reply(await review(snapshot, null, name)), config, request);
    }
    for (const patch of [{ lot_after: '11.000000' }, { warehouse_after: '9.999999' },
        { lot: { ...newLot.lot, id: terms.lot.id } }, { lot: { ...newLot.lot, expiry_date: '2027-01-01' } }]) {
        await assert.rejects(checkRecordReview(reply(await review({ ...newLot, ...patch }, null, 'stock.increase')), config,
            recordRequest('stock.increase', newLot.form, null, shopDate)));
    }
    await assert.rejects(checkRecordReview(reply(await review(terms, null, 'stock.dispose')), config,
        recordRequest('stock.dispose', form, null, shopDate)));
});

test('a recomputed digest cannot excuse altered terms, stale identities or swapped selections', async () => {
    const parent = await review();
    assert.throws(() => recordRequest('stock.decrease', form, parent, shopDate));
    const request = recordRequest(action, form, parent, shopDate);
    const reordered = Object.fromEntries(Object.entries(terms).reverse());
    await checkRecordReview(reply(await review(reordered, parent)), config, request, parent);
    for (const patch of [
        { product: terms.warehouse, warehouse: terms.product }, { warehouse: actor }, { unit: company },
        { lot: { ...terms.lot, id: terms.product.id } }, { lot: { ...terms.lot, expiry_date: '2026-12-29' } },
        { lot: null }, { lot_after: null }, { lot_after: '13.000000' }, { lot_after: '2.000000' },
        { warehouse_after: '12.000001' }, { conversion_to_base: '4.000001' }, { quantity_base: '10' },
        { currency: 'USD' }, { form: { ...form, reason: 'Other' } }, { movement_date: '2026-12-29' },
        { cost: '1.00' }, { form: { ...form, unit_cost_base: '1.00' } },
    ]) await assert.rejects(checkRecordReview(reply(await review({ ...terms, ...patch }, parent)), config, request, parent));
});

test('a late cancellation receipt requires posted evidence and a distinct movement', async () => {
    const parent = await review();
    const command = { ...version, operation_ref: parent.operation_ref, review_ref: parent.review_ref,
        revision: parent.revision, review_digest: parent.review_digest, request_key: crypto.randomUUID(),
        client_event_id: crypto.randomUUID(), action_ref: parent.action_ref };
    const { action_ref, ...event } = command;
    const result = { ...event, payload_digest: await digest(command), kind: 'record_result', state: 'saved',
        action, company_id: company.id, record, saved_at: time };
    await assert.rejects(verifyResult(reply(result), parent));
    await assert.rejects(verifyResult(reply({ ...result, record: { ...record, id: terms.unit.id } }, 'posted'), parent));
    assert.equal(await verifyResult(reply(result, 'posted'), parent), 'posted');
    const paused = { ...version, ...await targetProof(parent), company: { id: company.id }, action,
        action_ref, operation_ref: parent.operation_ref, review_ref: parent.review_ref,
        review_digest: parent.review_digest, revision: parent.revision };
    await assert.rejects(verifyResult(reply({ ...result, record: { ...record, id: terms.lot.id } }, 'posted'), paused));
    assert.equal(await verifyResult(reply(result, 'posted'), paused), 'posted');
});
