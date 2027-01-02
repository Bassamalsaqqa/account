import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/purchases/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, started: time, time, shopDate, recordStatus });
const action = 'purchase.draft';
const config = { enabled: true, records: true, purchases: true, canChangePrice: false, locale: 'ar',
    actor: sale.enabled.actor.id, company: sale.enabled.company.id, recordRoutes: { [action]: '/purchases/RECORD_ID' } };
const empty = { read: async () => null };

test('only the closed purchase exchanges accept purchase evidence and require the shop date', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'changed' };
    for (const [verb, pairs] of Object.entries(examples)) {
        for (const { request, response } of pairs) {
            const result = await post('purchases/' + verb, request, 'csrf', async path => {
                assert.equal(path, '/api/assistant/v1/purchases/' + verb);
                return Response.json(response, { headers });
            });
            assert.deepEqual(result, reply(response, 'changed'));
        }
    }
    const { request, response } = examples.prepare[0];
    await assert.rejects(post('records/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('purchases/prepare', { ...request, record_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
    delete headers['X-Assistant-Shop-Date'];
    await assert.rejects(post('purchases/prepare', request, 'csrf', async () => Response.json(response, { headers })), /UNVERIFIED/);
});

test('purchase discovery requires both switches and its own grant, leaving sale price restrictions intact', async () => {
    for (const [enabled, purchases, granted] of [[false, true, true], [true, undefined, true], [true, false, true],
        [true, true, false], [true, true, true]]) {
        const calls = [];
        const ui = workspace({ ...config, records: enabled, purchases }, {
            store: empty, recordStore: empty, purchaseStore: empty,
            send: async path => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'records/capabilities') return reply(records.capabilities[0].response);
                if (path === 'purchases/capabilities') return reply({ ...examples.capabilities[0].response, actions: granted ? [action] : [] });
                throw Error('NOT_FOUND');
            },
        });
        await ui.start();
        assert.equal(calls.includes('purchases/capabilities'), enabled && purchases === true);
        assert.equal(ui.newRecordActions().includes(action), enabled && purchases === true && granted);
        if (!ui.newRecordActions().includes(action)) continue;
        ui.chooseRecord('sale.draft');
        ui.recordForm = structuredClone(records.prepare[4].request.form);
        ui.recordForm.lines[0].unit_price = '0.00';
        await ui.prepareRecord();
        assert.equal(ui.error, 'record_fields');
        assert.ok(!calls.includes('records/prepare'));
    }
});

test('required reference, positive quantity and explicit cost preserve zeroes and reject invalid precision', () => {
    const form = examples.prepare[0].request.form;
    assert.deepEqual(recordRequest(action, form, null, shopDate).form, form);
    for (const vendor_invoice_number of [null, '', '0', ' 01', '01 ', '0\u202e1', 'a'.repeat(129)]) {
        assert.throws(() => recordRequest(action, { ...form, vendor_invoice_number }, null, shopDate), /purchase_reference/);
    }
    for (const [field, values] of [['quantity', ['0', '0.0000001', '-1']], ['unit_cost', [null, '', '-1', '01', '1.005']]]) {
        for (const value of values) {
            const lines = [{ ...form.lines[0], [field]: value }];
            assert.throws(() => recordRequest(action, { ...form, lines }, null, shopDate), { field: '0-' + field });
        }
    }
    assert.throws(() => recordRequest(action, { ...form, due_date: '2026-12-29' }, null, shopDate), /record_date/);
});

test('round the purchase line to cents before applying tax, including a half-cent tie', async () => {
    const { request, response } = structuredClone(examples.prepare[0]);
    const { terms } = response;
    request.form.lines[0].quantity = terms.form.lines[0].quantity = '0.0005';
    Object.assign(terms.lines[0], { quantity: '0.0005', total: '0.01', tax_amount: '0.00' });
    Object.assign(terms, { subtotal: '24.01', tax_amount: '3.31', total: '24.01' });
    response.review_digest = await digest({ action, terms });
    await checkRecordReview(reply(response), config, request);
});

test('even freshly digested revisions must match the selected supplier, items, costs and exact tax', async () => {
    const first = examples.prepare[0];
    const { request, response } = examples.revise[0];
    await checkRecordReview(reply(first.response), config, first.request);
    await checkRecordReview(reply(response), config, request, first.response);
    for (const change of [
        card => { card.company.id = config.actor; },
        card => { card.actor.id = config.company; },
        card => { card.terms.vendor.id = config.actor; },
        card => { card.terms.form.vendor_invoice_number = '42'; },
        card => { card.terms.purchase_date = '2026-12-29'; },
        card => { card.terms.lines[0].product.id = config.actor; },
        card => { card.terms.lines[0].unit.id = config.actor; },
        card => { card.terms.lines[0].quantity = '1'; },
        card => { card.terms.lines[0].unit_cost = '0.00'; },
        card => { card.terms.lines[1].tax_amount = '3.30'; },
        card => { card.terms.lines[2].basis = 'manual'; },
        card => { card.terms.total = '0.00'; },
    ]) {
        const card = structuredClone(response);
        change(card);
        card.review_digest = await digest({ action, terms: card.terms });
        await assert.rejects(checkRecordReview(reply(card), config, request, first.response));
    }
    const receipt = examples.confirm[0].response;
    for (const state of ['draft', 'posted', 'changed', 'cancelled']) {
        assert.equal(await verifyResult(reply(receipt, state), response), state);
    }
    for (const state of ['converted', 'active', 'sent', undefined]) {
        assert.equal(await verifyResult(reply(receipt, state), response), 'unverified');
    }
    for (const patch of [{ record: { ...receipt.record, number: '001' } }, { review_ref: first.response.review_ref },
        { client_event_id: receipt.request_key }, { company_id: config.actor }]) {
        await assert.rejects(verifyResult(reply({ ...receipt, ...patch }), response));
    }
});

test('Arabic corrections require fresh approval and recover a lost save while paused using only encrypted proof', async () => {
    const items = new Map();
    const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
        getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
    const purchaseStore = recoveryStore(btoa('p'.repeat(32)), storage, 'assistant.web.purchases.v1');
    const calls = [];
    let result;
    const services = { store: empty, recordStore: empty, purchaseStore, elapsed: () => 0,
        send: async (path, body) => {
            calls.push({ path, body });
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'records/capabilities') throw Error('NOT_FOUND');
            if (path === 'purchases/confirm') {
                const { request_key, client_event_id, payload_digest } = body;
                result = { ...examples.confirm[1].response, request_key, client_event_id, payload_digest };
                throw Error('UNAVAILABLE');
            }
            if (path === 'purchases/status') return reply(result, 'draft');
            return reply(examples[path.split('/')[1]][1].response);
        } };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord(action);
    assert.equal(ui.recordForm.document_locale, 'ar');
    Object.assign(ui.recordForm, structuredClone(examples.prepare[1].request.form));
    ui.recordForm.lines[0].unit_cost = '٤٫٠';
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    const first = ui.recordCard.review_ref;
    ui.editRecord();
    assert.equal(ui.recordForm.vendor_invoice_number, '000128-ب');
    ui.recordForm.vendor_invoice_number = '000128-أ';
    ui.recordForm.warehouse = ui.recordForm.due_date = '';
    ui.recordForm.lines[1].quantity = '٢';
    ui.changeRecordLine();
    assert.equal(ui.recordForm.lines[2].unit_cost, '');
    Object.assign(ui.recordForm.lines[2], { product: 'عينة مجانية', unit_code: 'قطعة', quantity: '١', unit_cost: '٠' });
    await ui.prepareRecord();
    assert.deepEqual(calls.at(-1).body.form, examples.revise[1].request.form);
    assert.equal(ui.phase, 'recordReview', ui.error);
    await ui.saveRecord(first);
    assert.equal(items.size, 0);
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordPending', ui.error);
    assert.equal(ui.recordForm, null);
    const proof = await purchaseStore.read();
    assert.equal(proof.purchase_version, 1);
    assert.deepEqual(Object.keys(proof).sort(), ['action_digest', 'client_event_id', 'company_id', 'dispatched',
        'expires_at', 'operation_ref', 'payload_digest', 'protocol_version', 'purchase_version', 'request_key',
        'review_digest', 'review_ref', 'revision']);
    const restored = workspace({ ...config, enabled: false, records: false, purchases: false }, services);
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    const original = result;
    result = { ...original, request_key: crypto.randomUUID() };
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordPending');
    assert.equal(items.size, 1);
    result = original;
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordSaved', restored.error);
    assert.equal(restored.savedRecordUrl(), '/purchases/' + result.record.id);
    assert.equal(restored.reopenAction(), '');
    assert.equal(items.size, 0);
    assert.equal(calls.filter(c => c.path === 'purchases/confirm').length, 1);
});

test('only saved purchase results can acknowledge subsequent removal with a v2 echo', async () => {
    for (const [verb, pairs] of Object.entries(examples)) {
        const version = ['confirm', 'cancel', 'status'].includes(verb) ? '2' : undefined;
        for (const { request, response } of pairs) {
            const exchange = echo => post('purchases/' + verb, request, 'csrf', async (_, init) => {
                assert.equal(init.headers['X-Assistant-Receipt-Lifecycle'], version);
                return Response.json(response, { headers: {
                    'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
                    'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'removed',
                    ...(echo && { 'X-Assistant-Receipt-Lifecycle': echo }),
                } });
            });
            for (const echo of [undefined, '1', '2']) {
                if (version && echo === version && response.kind === 'record_result') {
                    assert.deepEqual(await exchange(echo), reply(response, 'removed'));
                } else await assert.rejects(exchange(echo));
            }
        }
    }
});
