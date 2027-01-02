import test from 'node:test';
import assert from 'node:assert/strict';
import fixtures from '../../contracts/assistant/stock_openings/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { correctionInput, stockOpeningPosts } from '../../resources/js/assistant/record-corrections.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { checkRecordReview, event, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const { actor, company } = sale.enabled;
const config = { enabled: true, workflows: true, records: true, inventory: true, stockOpenings: true,
    corrections: false, actor: actor.id, company: company.id, locale: 'ar' };
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, recordStatus, shopDate, time, started: time });
const action = 'stock.opening';
const first = fixtures.prepare[0].response;
const next = fixtures.revise[0].response;

test('only the six opening routes accept the pinned opening examples', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'posted' };
    for (const [verb, examples] of Object.entries(fixtures)) {
        for (const { request, response } of examples) {
            const result = await post('stock_openings/' + verb, request, 'csrf', async path => {
                assert.equal(path, '/api/assistant/v1/stock_openings/' + verb);
                return Response.json(response, { headers });
            });
            assert.deepEqual(result.card, response);
            await assert.rejects(post('corrections/' + verb, request, 'csrf', assert.fail), /INVALID_REQUEST/);
        }
    }
    await assert.rejects(post('stock_openings/open', fixtures.prepare[0].request, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('opening discovery requires every independent switch and a scoped grant, including in the menu', async () => {
    const cap = fixtures.capabilities[0].response;
    for (const key of ['enabled', 'workflows', 'records', 'inventory', 'stockOpenings', null]) {
        const paths = [];
        const ui = recordControls(key ? { ...config, [key]: 1 } : config, {}, async (_, path) => {
            paths.push(path);
            if (path === 'stock_openings/capabilities') return reply(cap);
            throw Error('NOT_FOUND');
        }, () => true);
        await ui.loadRecords(1);
        assert.equal(paths.includes('stock_openings/capabilities'), !key);
        assert.equal(paths.includes('corrections/capabilities'), false);
        assert.deepEqual(ui.recordActions, key ? [] : [action]);
    }
    const base = { ...records.capabilities[0].response, actor, company };
    const inventory = { protocol_version: 1, inventory_version: 1, kind: cap.kind, actor, company, actions: ['stock.transfer'] };
    for (const actions of [[], [action], ['stock.increase_priced']]) {
        const ui = recordControls({ ...config, recordMenu: true }, {}, async (_, path, request) => {
            assert.equal(path, 'records/menu');
            assert.deepEqual(request.profiles, ['records', 'inventory', 'stock_openings']);
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: [base, inventory, { ...cap, actions }] });
        }, () => true);
        if (actions.includes('stock.increase_priced')) await assert.rejects(ui.loadRecords(1));
        else {
            await ui.loadRecords(1);
            assert.deepEqual(ui.recordActions, [...base.actions, ...inventory.actions, ...actions]);
        }
    }
});

test('exact first balances, new dated lots and explicitly entered cost survive review and revision', async () => {
    for (const [index, { request, response }] of fixtures.prepare.entries()) {
        await checkRecordReview(reply(response), config, request);
        const revised = fixtures.revise[index];
        await checkRecordReview(reply(revised.response), config, revised.request, response);
        const receipt = fixtures.confirm[index].response;
        assert.equal(await verifyResult(reply(receipt, 'posted'), revised.response), 'posted');
        await assert.rejects(verifyResult(reply(receipt), revised.response));
        await assert.rejects(verifyResult(reply({ ...receipt, record: { id: actor.id, number: null } }, 'posted'), revised.response));
    }
    const { form, lot } = first.terms;
    assert.equal(correctionInput(action, { ...form, unit_cost_base: '٠' }).unit_cost_base, '0.00');
    assert.throws(() => correctionInput(action, { ...form, unit_cost_base: '' }), { field: 'unit_cost_base' });
    for (const patch of [{ lot_number: null }, { expiry_date: null }, { expiry_date: '2026-12-29' },
        { warehouse: 'WH-Transit' }, { unit_cost_base: null }, { reason: ' ' }, { unit_cost_base: '1.001' }]) {
        assert.throws(() => recordRequest(action, { ...form, ...patch }, null, shopDate));
    }
    for (const patch of [{ warehouse_after: '99999.000000' }, { lot_after: '99999.000000' },
        { lot: { ...lot, id: actor.id } }, { movement_date: '2026-12-29' }, { conversion_to_base: '0.000001' }]) {
        const terms = { ...first.terms, ...patch };
        const card = { ...first, terms, review_digest: await digest({ action, terms }) };
        await assert.rejects(checkRecordReview(reply(card), config, fixtures.prepare[0].request));
    }
});

for (const outcome of ['saved', 'cancelled', 'rejected']) test('lost reply during halt resolves only by original proof: ' + outcome, async () => {
    const items = new Map();
    const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
        getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
    const stockOpeningStore = recoveryStore(btoa('o'.repeat(32)), storage, 'assistant.web.stock_openings.v1');
    const empty = { read: async () => null };
    let command, state = 'unknown', confirmations = 0, cancellation;
    const lookups = [];
    const services = { store: empty, recordStore: empty, stockOpeningStore, elapsed: () => 0,
        send: async (path, body) => {
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'stock_openings/capabilities') return reply(fixtures.capabilities[0].response);
            if (path === 'stock_openings/prepare') return reply(first);
            if (path === 'stock_openings/revise') return reply(next);
            if (path === 'stock_openings/confirm') {
                confirmations++;
                command = body;
                throw Error('UNAVAILABLE');
            }
            if (path === 'stock_openings/status') {
                lookups.push(body);
                const card = { ...fixtures.capabilities[0].request, ...event(command), kind: 'record_status',
                    company_id: company.id, state, checked_at: time };
                return reply(state !== 'known_absent' ? card : { ...card, lookup_id: body.lookup_id,
                    review_ref: next.review_ref, revision: next.revision, expires_at: next.expires_at, review_digest: next.review_digest });
            }
            if (path === 'stock_openings/cancel') {
                cancellation = body;
                if (outcome === 'saved') return reply({ ...fixtures.confirm[0].response, ...event(command) }, 'posted');
                return reply({ ...fixtures.cancel[0].response, review_ref: next.review_ref, revision: next.revision });
            }
            throw Error('NOT_FOUND');
        } };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord(action);
    assert.equal(ui.recordForm.unit_cost_base, null);
    Object.assign(ui.recordForm, first.terms.form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    ui.editRecord();
    Object.assign(ui.recordForm, next.terms.form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    const click = { isTrusted: true, type: 'click' };
    await ui.saveRecord(first.review_ref, click);
    await ui.saveRecord(next.review_ref);
    assert.equal(confirmations, 0);
    await ui.saveRecord(next.review_ref, click);
    assert.equal(ui.phase, 'recordPending', ui.error);
    assert.equal(ui.recordForm, null);
    const proof = await stockOpeningStore.read();
    assert.equal(proof.entity_digests.length, 7);
    assert.equal(Object.keys(proof).length, 14);
    for (const key of ['action_ref', 'form', 'terms', 'actor']) assert.ok(!Object.hasOwn(proof, key));
    const halted = { ...config, enabled: false, workflows: false, records: false, inventory: false, stockOpenings: false };
    const other = workspace({ ...halted, actor: company.id }, services);
    await other.start();
    assert.notEqual(other.phase, 'recordPending');
    const restored = workspace(halted, services);
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordPending');
    assert.equal(items.size, 1);
    state = outcome === 'rejected' ? 'rejected' : 'known_absent';
    await restored.checkRecord();
    assert.notEqual(lookups[0].lookup_id, lookups[1].lookup_id);
    assert.deepEqual(event(lookups[1]), event(command));
    if (outcome !== 'rejected') {
        assert.equal(restored.phase, 'recordAbsent', restored.error);
        await restored.cancelRecord();
        assert.equal(cancellation.review_ref, next.review_ref);
        assert.equal(cancellation.operation_ref, next.operation_ref);
    }
    assert.equal(restored.phase, { saved: 'recordSaved', cancelled: 'recordCancelled', rejected: 'recordRejected' }[outcome], restored.error);
    assert.equal(confirmations, 1);
    assert.equal(items.size, 0);
});

test('a paused opening review can only be withdrawn and no longer displays costs', async () => {
    const options = { ...config };
    const empty = { read: async () => null };
    const calls = [];
    const ui = workspace(options, { store: empty, recordStore: empty, elapsed: () => 0, send: async path => {
        calls.push(path);
        if (path === 'capabilities') return reply(sale.enabled);
        if (path === 'stock_openings/capabilities') return reply(fixtures.capabilities[0].response);
        if (path === 'stock_openings/prepare') return reply(first);
        if (path === 'stock_openings/cancel') return reply(fixtures.cancel[0].response);
        throw Error('NOT_FOUND');
    } });
    await ui.start();
    ui.chooseRecord(action);
    Object.assign(ui.recordForm, first.terms.form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    options.stockOpenings = false;
    await ui.start();
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordCard, null);
    assert.equal(ui.recordForm, null);
    await ui.saveRecord(first.review_ref, { isTrusted: true, type: 'click' });
    assert.ok(!calls.includes('stock_openings/confirm'));
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled', ui.error);
});

test('opening stock previews the journal only from half a millionth of value', () => {
    const preview = (quantity_base, unit_cost_base) => stockOpeningPosts({ quantity_base, form: { unit_cost_base } });
    assert.equal(preview('0.000001', '0.49'), false);
    assert.equal(preview('0.000001', '0.50'), true);
    assert.equal(preview('0.000003', '0.17'), true);
    assert.equal(preview('0.000007', '0.07'), false);
    assert.equal(preview('99999999999999.999999', '0.00'), false);
    assert.equal(preview('99999999999999.999999', '0.01'), true);
});
