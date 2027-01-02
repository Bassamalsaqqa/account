import test from 'node:test';
import assert from 'node:assert/strict';
import supplierFixtures from '../../contracts/assistant/returns/v1/purchase-examples.json' with { type: 'json' };
import fixtures from '../../contracts/assistant/returns/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { checkRecordReview, event, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const { actor, company } = sale.enabled;
const config = { enabled: true, workflows: true, records: true, returns: true,
    actor: actor.id, company: company.id, locale: 'ar' };
const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus) => ({ card, recordStatus, shopDate, time, started: time });
const action = 'sale.return';
const first = fixtures.prepare[0].response;
const next = fixtures.revise[0].response;
const purchase = 'purchase.return';
const purchaseConfig = { ...config, purchaseReturns: true };

async function purchaseReview(source, patch = {}) {
    const { invoice, customer, sold, form: { invoice_number, ...fields }, ...common } = source.terms;
    const form = { ...fields, purchase_number: invoice_number.replace('INV-', 'PUR-') };
    const terms = { ...common, form, purchase: { ...invoice, number: form.purchase_number },
        vendor: customer, purchased: sold, disposition: 'supplier_return', ...patch };
    return { ...source, action: purchase, terms, review_digest: await digest({ action: purchase, terms }) };
}

test('purchase returns need their own switch and grant in both discovery paths', async () => {
    const base = { ...records.capabilities[0].response, actor, company };
    for (const recordMenu of [true, false]) for (const purchaseReturns of [undefined, 1, true]) {
        for (const actions of [[purchase], [action, purchase], [action]]) {
            const cap = { ...fixtures.capabilities[0].response, actions };
            const ui = recordControls({ ...config, recordMenu, purchaseReturns }, {}, async (_, path) => {
                if (path === 'records/menu') return reply({ protocol_version: 1, record_version: 1,
                    menu_version: 1, kind: 'record_menu', cards: [base, cap] });
                if (path === 'returns/capabilities') return reply(cap);
                throw Error('NOT_FOUND');
            }, () => true);
            await ui.loadRecords(1);
            assert.deepEqual(ui.newRecordActions().filter(name => name.endsWith('.return')),
                actions.filter(name => name === action || purchaseReturns === true));
        }
    }
});

test('supplier reviews bind purchase identity, direction, date and economics across reason edits', async () => {
    const prior = await purchaseReview(fixtures.prepare[1].response);
    const revised = fixtures.revise[1].response;
    const current = await purchaseReview(revised);
    const request = recordRequest(purchase, prior.terms.form, null, shopDate);
    await checkRecordReview(reply(prior), purchaseConfig, request);
    await assert.rejects(checkRecordReview(reply(prior), config, request));
    await assert.rejects(checkRecordReview({ ...reply(prior), shopDate: '2026-12-31' }, purchaseConfig, request));
    assert.throws(() => recordRequest(purchase, first.terms.form, null, shopDate));
    assert.throws(() => recordRequest(action, prior.terms.form, null, shopDate));
    for (const patch of [{ purchase_number: 'OTHER' }, { sku: 'OTHER' }, { invoice_number: 'OTHER' }]) {
        assert.throws(() => recordRequest(purchase, { ...current.terms.form, ...patch }, prior, shopDate));
    }
    const revision = recordRequest(purchase, current.terms.form, prior, shopDate);
    await checkRecordReview(reply(current), purchaseConfig, revision, prior);
    for (const patch of [{ disposition: 'restock' }, { sold: current.terms.purchased },
        { purchased: '0.000000' }, { quantity_base: '9.000000' }, { subtotal: '16.00', discount: '1.00' },
        ...['purchase', 'vendor', 'warehouse'].map(key => ({
            [key]: { ...current.terms[key], id: fixtures.confirm[0].response.record.id },
        }))]) {
        const changed = await purchaseReview(revised, patch);
        await assert.rejects(checkRecordReview(reply(changed), purchaseConfig, revision, prior));
    }
});

test('the supplier fixtures bind the approved bill and the resulting payable reduction', async () => {
    for (const [i, { request, response }] of supplierFixtures.prepare.entries()) {
        await checkRecordReview(reply(response), purchaseConfig, request);
        const revised = supplierFixtures.revise[i];
        await checkRecordReview(reply(revised.response), purchaseConfig, revised.request, response);
        const receipt = supplierFixtures.confirm[i].response;
        for (const status of ['posted', 'void']) {
            assert.equal(await verifyResult(reply(receipt, status), revised.response), status);
        }
    }
});

test('only the six return routes accept the pinned return examples', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'posted' };
    for (const [verb, examples] of [...Object.entries(fixtures), ...Object.entries(supplierFixtures)]) {
        for (const { request, response } of examples) {
            const result = await post('returns/' + verb, request, 'csrf', async path => {
                assert.equal(path, '/api/assistant/v1/returns/' + verb);
                return Response.json(response, { headers });
            });
            assert.deepEqual(result.card, response);
            if (request.action) {
                const swapped = { ...request, action: request.action === purchase ? action : purchase };
                await assert.rejects(post('returns/' + verb, swapped, 'csrf', assert.fail), /INVALID_REQUEST/);
            }
            await assert.rejects(post('corrections/' + verb, request, 'csrf', assert.fail), /INVALID_REQUEST/);
        }
    }
    for (const name of ['X-Assistant-Shop-Date', 'X-Assistant-Started-At', 'X-Assistant-Time']) {
        const incomplete = { ...headers };
        delete incomplete[name];
        await assert.rejects(post('returns/prepare', fixtures.prepare[0].request, 'csrf',
            async () => Response.json(first, { headers: incomplete })), /UNVERIFIED/);
    }
    await assert.rejects(post('returns/open', fixtures.prepare[0].request, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('return discovery requires every independent switch and a scoped grant, including in the menu', async () => {
    const cap = fixtures.capabilities[0].response;
    for (const key of ['enabled', 'workflows', 'records', 'returns', null]) {
        const paths = [];
        const ui = recordControls(key ? { ...config, [key]: 1 } : config, {}, async (_, path) => {
            paths.push(path);
            if (path === 'returns/capabilities') return reply(cap);
            throw Error('NOT_FOUND');
        }, () => true);
        await ui.loadRecords(1);
        assert.equal(paths.includes('returns/capabilities'), !key);
        assert.equal(paths.includes('corrections/capabilities'), false);
        assert.deepEqual(ui.recordActions, key ? [] : [action]);
    }
    const base = { ...records.capabilities[0].response, actor, company };
    for (const actions of [[], [action], ['stock.increase_priced']]) {
        const ui = recordControls({ ...config, recordMenu: true, receiving: true }, {}, async (_, path, request) => {
            assert.equal(path, 'records/menu');
            assert.deepEqual(request.profiles, ['records', 'returns']);
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: [base, { ...cap, actions }] });
        }, () => true);
        if (actions.includes('stock.increase_priced')) await assert.rejects(ui.loadRecords(1));
        else {
            await ui.loadRecords(1);
            assert.deepEqual(ui.recordActions, [...base.actions, ...actions]);
            assert.equal(ui.newRecordActions().includes(action), actions.includes(action));
            assert.equal(ui.isReceiving(), false);
        }
    }
});

test('review and correction bind the exact invoice line, customer, stock destination and original unit', async () => {
    for (const [i, { request, response }] of fixtures.prepare.entries()) {
        const enabled = request.action === purchase ? purchaseConfig : config;
        await checkRecordReview(reply(response), enabled, request);
        const revised = fixtures.revise[i];
        await checkRecordReview(reply(revised.response), enabled, revised.request, response);
        const receipt = fixtures.confirm[i].response;
        for (const status of ['posted', 'void']) {
            assert.equal(await verifyResult(reply(receipt, status), revised.response), status);
        }
        for (const status of [null, 'draft', 'reversed', 'posted, void']) {
            await assert.rejects(verifyResult(reply(receipt, status), revised.response));
        }
    }
    const { form } = first.terms;
    for (const patch of [{ invoice_number: ' A' }, { sku: 'X\u202e' }, { reason: 'a\nb' }, { reason: 'e\u0301' }, { reason: 'x'.repeat(201) },
        { sku: 'x'.repeat(101) }, { refund: false }, ...['00.1', '0', ' 1', '1e1', '1.0000001', '100000000000000', 1]
            .map(quantity => ({ quantity }))]) {
        assert.throws(() => recordRequest(action, { ...form, ...patch }, null, shopDate));
    }
    for (const key of ['sku', 'invoice_number']) {
        assert.throws(() => recordRequest(action, { ...form, [key]: 'OTHER' }, first, shopDate));
    }
    for (const patch of [{ unit_label: 'Other unit' }, { outstanding_before: '156.60', outstanding_after: '0.00' }, { line_id: fixtures.confirm[0].response.record.id },
        ...['customer', 'product', 'warehouse', 'invoice'].map(key => ({
            [key]: { ...next.terms[key], id: fixtures.confirm[0].response.record.id },
        }))]) {
        const terms = { ...next.terms, ...patch };
        const changed = { ...next, terms, review_digest: await digest({ action, terms }) };
        await assert.rejects(checkRecordReview(reply(changed), config, fixtures.revise[0].request, first));
    }
});

test('editing only the reason cannot change the source day, base quantity or balanced amounts', async () => {
    const previous = fixtures.prepare[1].response;
    const { response, request } = fixtures.revise[1];
    assert.equal(response.terms.form.quantity, previous.terms.form.quantity);
    assert.notEqual(response.terms.form.reason, previous.terms.form.reason);
    for (const patch of [{ quantity_base: '9.000000' }, { return_date: '2026-12-29' },
        { subtotal: '30.00', tax: '4.80', total: '34.80', outstanding_after: '52.20' },
        { subtotal: '16.00', discount: '1.00' }]) {
        const terms = { ...response.terms, ...patch };
        const changed = { ...response, terms, review_digest: await digest({ action, terms }) };
        await assert.rejects(checkRecordReview(reply(changed), config, request, previous));
    }
});

test('a valid digest cannot mask a one-millionth or one-cent discrepancy beyond Number precision', async () => {
    const form = { ...first.terms.form, quantity: '0.000001' };
    const request = recordRequest(action, form, null, shopDate);
    const base = { ...first.terms, form, sold: '99999999999999.999999', returned: '0.000000',
        remaining: '99999999999999.999998', quantity_base: '0.000001', subtotal: '0.03', discount: '0.02',
        tax: '0.01', total: '0.02', outstanding_before: '99999999999999.99', outstanding_after: '99999999999999.97' };
    async function validate(patch) {
        const terms = { ...base, ...patch };
        return checkRecordReview(reply({ ...first, terms, review_digest: await digest({ action, terms }) }), config, request);
    }
    await validate({});
    for (const patch of [{ remaining: base.sold }, { quantity_base: '0.000000' }, { outstanding_after: '99999999999999.98' },
        { tax: '0.02' }, { discount: '0.04', tax: '0.03' }, { total: '0.00', discount: '0.04', outstanding_after: base.outstanding_before },
        { currency: 'USD' }, { disposition: 'refund' }, { return_date: '2026-12-29' }, { line_id: actor.id },
        { invoice: { ...base.invoice, number: 'WRONG' } }, { product: { ...base.product, label: 'x\u2066' } }]) {
        await assert.rejects(validate(patch));
    }
});

const outcomes = ['cancel', 'direct', 'posted', 'void', 'absent'];
for (const branch of [action, purchase]) for (const outcome of outcomes) test(branch + ' explicit decision and encrypted recovery for ' + outcome, async () => {
    const supplier = branch === purchase;
    const initial = supplier ? await purchaseReview(first) : first;
    const revised = supplier ? await purchaseReview(next) : next;
    const items = new Map();
    const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
        getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
    const returnStore = recoveryStore(btoa('r'.repeat(32)), storage, 'assistant.web.returns.v1');
    const empty = { read: async () => null };
    let receipt, status, confirmations = 0;
    const services = { store: empty, recordStore: empty, returnStore, elapsed: () => 0,
        send: async (path, body) => {
            if (path === 'capabilities') return reply(sale.enabled);
            if (path === 'returns/capabilities') return reply({ ...fixtures.capabilities[0].response, actions: [branch] });
            if (path === 'returns/prepare') return reply(initial);
            if (path === 'returns/revise') return reply(revised);
            if (path === 'returns/cancel') {
                const { request_key, ...parent } = body;
                return reply({ ...parent, kind: 'record_status', state: 'cancelled' });
            }
            if (path === 'returns/confirm') {
                confirmations++;
                receipt = { ...fixtures.confirm[0].response, ...event(body) };
                if (supplier) receipt = { ...receipt, action: branch, review_digest: body.review_digest,
                    record: { ...receipt.record, number: 'PR-2026-0001' } };
                if (outcome === 'direct') return reply(receipt, 'posted');
                if (outcome === 'void') return reply(receipt, 'void');
                throw Error('UNAVAILABLE');
            }
            if (path === 'returns/status') {
                if (outcome !== 'absent') return status;
                return reply({ ...body, kind: 'record_status', company_id: company.id, state: 'known_absent',
                    checked_at: time, review_ref: revised.review_ref, revision: revised.revision,
                    review_digest: revised.review_digest, expires_at: revised.expires_at });
            }
            throw Error('NOT_FOUND');
        } };
    const ui = workspace(supplier ? purchaseConfig : config, services);
    await ui.start();
    ui.chooseRecord(branch);
    assert.equal(ui.isPurchaseReturn(), supplier);
    assert.deepEqual(Object.keys(ui.recordForm).sort(), Object.keys(initial.terms.form).sort());
    Object.assign(ui.recordForm, initial.terms.form);
    ui.recordForm.quantity = ui.recordForm.quantity.replace(/[0-9]/g, n => '٠١٢٣٤٥٦٧٨٩'[n]).replace('.', '٫');
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    if (outcome === 'cancel') {
        await ui.cancelRecord();
        assert.equal(ui.phase, 'recordCancelled');
        assert.equal(confirmations, 0);
        return;
    }
    ui.editRecord();
    Object.assign(ui.recordForm, revised.terms.form);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    const click = { type: 'click', isTrusted: true };
    await ui.saveRecord(initial.review_ref, click);
    await ui.saveRecord(revised.review_ref);
    ui.recordActions = [];
    await ui.saveRecord(revised.review_ref, click);
    assert.equal(confirmations, 0);
    ui.recordActions = [branch];
    await ui.saveRecord(revised.review_ref, click);
    if (outcome === 'direct') {
        assert.equal(ui.phase, 'recordSaved', ui.error);
        assert.equal(ui.recordStatus, 'posted');
        assert.equal(ui.recordCard.record.number, receipt.record.number);
        assert.equal(ui.isReceiving(), false);
        assert.equal(items.size, 0);
        assert.equal(confirmations, 1);
        return;
    }
    assert.equal(ui.phase, 'recordPending', ui.error);
    assert.equal(ui.recordForm, null);
    const proof = await returnStore.read();
    assert.equal(proof.entity_digests.length, 7);
    assert.equal(Object.keys(proof).length, 14);
    const halted = { ...config, enabled: false, returns: false, records: false, workflows: false };
    const other = workspace({ ...halted, actor: company.id }, services);
    await other.start();
    assert.notEqual(other.phase, 'recordPending');
    const restored = workspace(halted, services);
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    assert.equal(restored.isReturn(), true);
    assert.equal(restored.isReceiving(), false);
    if (outcome === 'absent') {
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordAbsent', restored.error);
        assert.equal(items.size, 1);
        await restored.cancelRecord();
        assert.equal(restored.phase, 'recordCancelled', restored.error);
        assert.equal(items.size, 0);
        assert.equal(confirmations, 1);
        return;
    }
    for (const state of ['unknown', 'in_progress', 'rejected']) {
        const example = fixtures.status.find(item => item.response.state === state);
        status = reply({ ...example.response, ...event(receipt), company_id: company.id, checked_at: time });
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordPending');
        assert.equal(items.size, 1);
    }
    for (const invalid of [{ ...reply(receipt, 'posted'), started: '2026-12-30T09:01:59Z' }, reply({ ...receipt, action: supplier ? action : purchase }, 'posted'),
        reply(receipt), reply(receipt, 'draft'), reply({ ...receipt, request_key: crypto.randomUUID() }, 'posted'),
        ...[{ number: null }, { number: ' R' }, { number: 'R\uE000' }, { number: 'R\u2800' }, { number: 'x'.repeat(101) }, { id: initial.terms.line_id }]
            .map(patch => reply({ ...receipt, record: { ...receipt.record, ...patch } }, 'posted'))]) {
        status = invalid;
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordPending');
        assert.equal(items.size, 1);
    }
    status = reply(receipt, outcome);
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordSaved', restored.error);
    assert.equal(restored.recordStatus, outcome);
    assert.equal(restored.isPurchaseReturn(), supplier);
    restored.labels = { returns: { recordSaved: 'sale posted', void: 'sale void' },
        purchaseReturns: { recordSaved: 'purchase posted', void: 'purchase void' } };
    assert.equal(restored.receiptHasEffect, true);
    assert.equal(restored.stockLabel('recordSaved'), (supplier ? 'purchase ' : 'sale ') + outcome);
    assert.equal(restored.savedRecordUrl(), null);
    assert.equal(items.size, 0);
    assert.equal(confirmations, 1);
});
