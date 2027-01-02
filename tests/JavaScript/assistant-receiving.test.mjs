import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/receiving/v1/examples.json' with { type: 'json' };
import posting from '../../contracts/assistant/posting/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import purchases from '../../contracts/assistant/purchases/v1/examples.json' with { type: 'json' };
import amendments from '../../contracts/assistant/amendments/v1/examples.json' with { type: 'json' };
import { digest, post, validRecord } from '../../resources/js/assistant/protocol.js';
import { actionDigest, checkRecordReview, endpoint, event, profile, targetProof } from '../../resources/js/assistant/record-terms.js';
import { references } from '../../resources/js/assistant/sale.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const reply = (card, recordStatus) => ({ card, recordStatus, time, started: time, shopDate: time.slice(0, 10) });
const click = () => ({ isTrusted: true, type: 'click' });
const memory = pending => ({
    pending, read() { return this.pending; }, save(data) { this.pending = structuredClone(data); },
    forget() { this.pending = null; return 0; },
});

test('all pinned web exchanges use the receiving profile and closed wire shapes', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': time.slice(0, 10), 'X-Assistant-Record-Status': 'posted' };
    for (const [verb, pairs] of Object.entries(examples)) {
        for (const { request, response } of pairs) {
            assert.deepEqual(await post('receiving/' + verb, request, 'csrf', async () =>
                Response.json(response, { headers })), reply(response, 'posted'));
        }
    }
    const { request } = examples.prepare[0];
    await assert.rejects(post('receiving/prepare', { ...request, request_key: request.form.source }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

async function fixture(index = 0, { credit, legacy, denied, reopen, status = 'draft' } = {}) {
    const edit = index % 2 === 1;
    const contracts = credit ? posting : examples;
    const { response: review, request } = contracts.prepare[index];
    const { company, actor, terms: { source, invoice } } = review;
    const config = { enabled: true, workflows: true, records: true, purchases: true, amendments: true,
        receiving: true, drafts: true, posting: true, canChangePrice: true, company: company.id, actor: actor.id };
    const drafts = credit ? records : edit ? amendments : purchases;
    const i = credit ? records.confirm.findIndex(pair => pair.response.action === 'sale.draft') : 0;
    const original = structuredClone(drafts.revise[i].response);
    if (edit) {
        original.terms.after = invoice;
        original.terms.source.id = source.id;
    } else original.terms = invoice;
    original.review_digest = await digest({ action: original.action, terms: original.terms });
    const receipt = { ...drafts.confirm[i].response, saved_at: time, operation_ref: source.operation_ref,
        record: { id: source.id, number: null }, review_digest: original.review_digest };
    const proof = { ...profile(original), ...await targetProof(original, true), ...references(receipt), ...event(receipt),
        company_id: company.id, action_digest: await actionDigest(receipt), review_digest: receipt.review_digest,
        dispatched: time, expires_at: review.expires_at };
    if (legacy) delete proof.invoice_digest;
    const calls = [];
    const services = {
        elapsed: () => 0, store: memory(), receivingStore: memory(),
        [credit ? 'recordStore' : edit ? 'amendmentStore' : 'purchaseStore']: memory(proof),
        async send(path, body) {
            calls.push([path, body]);
            if (path === (credit ? 'records/status' : edit ? 'amendments/status' : 'purchases/status')) return reply(receipt, status);
            if (path === 'amendments/capabilities') return reply(amendments.capabilities[0].response);
            if (path === 'amendments/open') {
                const card = { ...amendments.open[0].response, company_id: company.id, source, terms: structuredClone(invoice) };
                reopen?.(card);
                return reply(card);
            }
            const family = credit ? 'posting/' : 'receiving/';
            if (path === family + 'prepare' && services.reject) throw services.reject;
            if (path === family + 'capabilities') return reply(contracts.capabilities[denied ? 1 : 0].response);
            if (path === family + 'prepare' && services.losePrepare) {
                services.losePrepare = false;
                throw Error('UNAVAILABLE');
            }
            if (path === family + 'prepare') return { ...reply(review), ...services.clock };
            if (path === family + 'cancel') return services.cancel ?? {
                ...reply({ ...profile(review), ...references(review), kind: 'record_status', state: 'cancelled' }), ...services.clock,
            };
            if (path === 'receiving/status' && services.absent) {
                return reply({ ...examples.status.at(-1).response, ...event(body), checked_at: time, lookup_id: body.lookup_id });
            }
            if (path === 'receiving/status') return services.observation;
            throw Error('UNAVAILABLE');
        },
    };
    const ui = workspace(config, services);
    await ui.start();
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordSaved');
    return { ui, config, calls, review, request, services, receipt, invoiceDigest: proof.invoice_digest ?? receipt.review_digest };
}

for (const [i, { response }] of examples.prepare.entries()) {
    test('explicit receipt then separate approval or withdrawal ' + response.terms.invoice.form.document_locale + ' ' + i, async () => {
        const { ui, calls, review, receipt } = await fixture(i);
        assert.ok(ui.canReceive());
        assert.equal(ui.receiptWarehouse, review.terms.invoice.warehouse.label);
        assert.equal(calls.find(([name]) => name === 'amendments/open')[1].source, receipt.operation_ref);
        assert.ok(!calls.some(([name]) => name === 'receiving/prepare'));
        ui.receiptWarehouse = 'Another warehouse';
        assert.equal(ui.canReceive(), false);
        ui.receiptWarehouse = review.terms.invoice.warehouse.label;
        assert.ok(!ui.newRecordActions().includes(review.action));
        const count = calls.length;
        await ui.receiveGoods();
        await ui.receiveGoods({ ...click(), isTrusted: false });
        ui.recordCard = { ...receipt, operation_ref: crypto.randomUUID() };
        await ui.receiveGoods(click());
        assert.equal(calls.length, count);
        ui.recordCard = receipt;
        const acknowledgement = click();
        await ui.receiveGoods(acknowledgement);
        await ui.saveRecord(review.review_ref, acknowledgement);
        assert.equal(ui.phase, 'recordReview');
        assert.deepEqual(calls.at(-1)[1].form, { source: receipt.operation_ref, received_in_full: true });
        ui.editRecord();
        await ui.saveRecord(review.review_ref);
        await ui.saveRecord(review.review_ref, { ...click(), isTrusted: false });
        await ui.saveRecord(crypto.randomUUID(), click());
        assert.equal(calls.length, count + 1);
        await ui.cancelRecord();
        assert.equal(calls.at(-1)[0], 'receiving/cancel');
        assert.deepEqual(ui.recordCard, receipt);
        assert.equal(ui.reopenAction(), 'purchase.edit');
        assert.ok(ui.canReceive());
    });
}

for (const credit of [false, true]) {
    test('expired prepare refused by the server blocks any subsequent approval ' + (credit ? 'credit' : 'receiving'), async () => {
        const { ui, services, review, calls, receipt } = await fixture(0, { credit });
        const prepare = () => credit ? ui.reviewCredit() : ui.receiveGoods(click());
        services.losePrepare = true;
        await prepare();
        const original = structuredClone(calls.at(-1));
        services.reject = Object.assign(Error('STALE_REVIEW'), { status: 409 });
        await prepare();
        assert.deepEqual(calls.at(-1), original);
        assert.deepEqual(ui.recordCard, receipt);
        assert.equal(ui.recordStatus, 'unverified');
        assert.equal(ui.error, 'record_draft_unavailable');
        assert.equal(ui.reopenAction(), '');
        const count = calls.length;
        await prepare();
        await ui.saveRecord(review.review_ref, click());
        assert.equal(calls.length, count);
    });

    test('lost prepare replays exactly and expired withdrawal cannot revive ' + (credit ? 'credit' : 'receiving'), async () => {
        const { ui, services, review, calls, receipt } = await fixture(0, { credit });
        const prepare = () => credit ? ui.reviewCredit() : ui.receiveGoods(click());
        services.losePrepare = true;
        await prepare();
        assert.equal(ui.phase, 'recordSaved');
        const original = structuredClone(calls.at(-1));
        services.clock = { started: review.expires_at, time: review.expires_at };
        await prepare();
        assert.deepEqual(calls.at(-1), original);
        assert.equal(ui.phase, 'recordStale');
        const count = calls.length;
        await ui.saveRecord(review.review_ref, click());
        assert.equal(calls.length, count);
        await ui.cancelRecord();
        assert.equal(ui.phase, 'recordSaved');
        assert.deepEqual(ui.recordCard, receipt);
        assert.equal(ui.recordStatus, 'unverified');
        assert.equal(ui.reopenAction(), '');
        assert.equal(ui.canReceive(), false);
        assert.equal(ui.canReviewCredit(), false);
    });
}

test('a late withdrawal can prove the original purchase was posted', async () => {
    const { ui, services } = await fixture();
    await ui.receiveGoods(click());
    services.cancel = reply(examples.cancel[1].response, 'posted');
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordSaved');
    assert.equal(ui.recordStatus, 'posted');
    assert.deepEqual(ui.recordCard, examples.cancel[1].response);
    assert.equal(ui.canReceive(), false);
});

test('legacy edits, changed drafts and missing capability give no receiving authority', async () => {
    for (const options of [{ legacy: true }, { denied: true }, { status: 'changed' }]) {
        const { ui } = await fixture(1, options);
        assert.equal(ui.canReceive(), false);
        if (options.legacy) assert.equal(ui.reopenAction(), 'purchase.edit');
    }
});

test('a changed or inaccessible purchase never invites a delivery acknowledgement after recovery', async () => {
    for (const reopen of [
        card => { card.terms.warehouse.label = 'Another warehouse'; },
        card => { card.source = { ...card.source, operation_ref: crypto.randomUUID() }; },
        () => { throw Object.assign(Error('DENIED_WITHOUT_DATA'), { status: 403 }); },
        () => { throw Error('UNAVAILABLE'); },
    ]) {
        const { ui, calls } = await fixture(1, { reopen });
        assert.equal(ui.recordStatus, 'draft');
        assert.equal(ui.receiptWarehouse, '');
        assert.equal(ui.canReceive(), false);
        await ui.receiveGoods(click());
        assert.ok(!calls.some(([name]) => name === 'receiving/prepare'));
    }
});

test('a refused delivery review preserves the saved draft and explains eligibility', async () => {
    const { ui, services } = await fixture();
    services.reject = Object.assign(Error('CANNOT_PREPARE'), { status: 422 });
    await ui.receiveGoods(click());
    assert.equal(ui.error, 'receiving_unavailable');
    assert.equal(ui.recordStatus, 'draft');
});

test('closed terms and saved invoice must agree even with a new digest', async () => {
    const { request, review, config, receipt, invoiceDigest } = await fixture();
    const verify = (card, scope = config, body = request) =>
        checkRecordReview(reply(card), scope, body, null, false, { receipt, invoiceDigest });
    await verify(review);
    for (const key of ['enabled', 'records', 'purchases', 'amendments', 'workflows', 'receiving']) {
        await assert.rejects(verify(review, { ...config, [key]: false }));
    }
    await assert.rejects(verify(review, config, { ...request, form: { ...request.form, received_in_full: false } }));
    for (const change of [
        c => c.terms.received_in_full = false, c => c.terms.paid = '1.00', c => c.terms.settlement = 'cash',
        c => c.terms.amount_due = '0.00', c => c.terms.invoice.lines[0].total = '0.01',
        c => c.terms.invoice.vendor.id = config.actor, c => c.terms.invoice.warehouse.id = config.actor,
        c => c.terms.invoice.form.vendor_invoice_number = '0', c => c.terms.warnings = [],
        c => c.operation_ref = c.terms.source.operation_ref, c => c.review_ref = request.request_key,
        c => c.terms.source.id = config.actor, c => c.terms.source.operation_ref = crypto.randomUUID(),
        c => c.actor.id = config.company, c => c.revision = 2,
    ]) {
        const card = structuredClone(review);
        change(card);
        card.review_digest = await digest({ action: card.action, terms: card.terms });
        await assert.rejects(verify(card));
    }
    for (const verb of ['open', 'revise']) assert.throws(() => endpoint(review, verb));
});

test('lost grant or substituted review removes all costs without sending approval', async () => {
    for (const change of [ui => ui.recordActions = [], ui => ui.recordCard = structuredClone(ui.recordCard)]) {
        const { ui, review, calls } = await fixture();
        await ui.receiveGoods(click());
        change(ui);
        await ui.saveRecord(review.review_ref, click());
        assert.equal(ui.recordCard, null);
        assert.equal(ui.phase, 'recordPaused');
        assert.equal(calls.at(-1)[0], 'receiving/prepare');
    }
});

test('a stopped review drops costs and can only be withdrawn', async () => {
    const { ui, config, review } = await fixture();
    await ui.receiveGoods(click());
    config.receiving = false;
    await ui.start();
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordCard, null);
    await ui.saveRecord(review.review_ref, click());
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled');
});

for (const lifecycle of ['posted', 'void']) test(lifecycle + ' — lost approval recovers only the original posted purchase, even during a stop', async () => {
    const { ui, review, services, calls, config } = await fixture(1);
    await ui.receiveGoods(click());
    await ui.saveRecord(review.review_ref, click());
    assert.equal(ui.phase, 'recordPending');
    const [path, body] = calls.at(-1);
    assert.equal(path, 'receiving/confirm');
    assert.ok(validRecord(body, 'ConfirmRequest'));
    const proof = services.receivingStore.pending;
    assert.ok(!('terms' in proof || 'action_ref' in proof));
    const next = workspace({ ...config, enabled: false, receiving: false }, services);
    await next.start();
    const result = { ...examples.confirm[1].response, ...event(body) };
    for (const observation of [reply(result), reply(result, 'draft'),
        reply({ ...result, record: { ...result.record, id: config.actor } }, 'posted'),
        reply({ ...result, record: { ...result.record, number: null } }, 'posted')]) {
        services.observation = observation;
        await next.checkRecord();
        assert.equal(next.phase, 'recordPending');
        assert.equal(services.receivingStore.pending, proof);
    }
    services.observation = reply(result, lifecycle);
    await next.checkRecord();
    assert.equal(next.phase, 'recordSaved');
    assert.equal(next.recordStatus, lifecycle);
    assert.equal(services.receivingStore.pending, null);
    assert.equal(calls.filter(([path]) => path === 'receiving/confirm').length, 1);
});

test('known absence permits only cancellation of the exact parent', async () => {
    const { ui, review, services, calls } = await fixture();
    await ui.receiveGoods(click());
    await ui.saveRecord(review.review_ref, click());
    services.absent = true;
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordAbsent');
    assert.ok(services.receivingStore.pending);
    await ui.saveRecord(review.review_ref, click());
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled');
    assert.equal(services.receivingStore.pending, null);
    assert.equal(calls.at(-1)[0], 'receiving/cancel');
    assert.deepEqual(references(calls.at(-1)[1]), references(review));
    assert.equal(calls.filter(([path]) => path === 'receiving/confirm').length, 1);
});

test('void receipt recovery requires the lifecycle opt-in and response echo', async () => {
    const { request, response } = examples.confirm[0];
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': time.slice(0, 10), 'X-Assistant-Record-Status': 'void' };
    const exchange = () => post('receiving/confirm', request, 'csrf', async (_, init) => {
        assert.equal(init.headers['X-Assistant-Receipt-Lifecycle'], '1');
        return Response.json(response, { headers });
    });
    await assert.rejects(exchange());
    headers['X-Assistant-Receipt-Lifecycle'] = '1';
    assert.deepEqual(await exchange(), reply(response, 'void'));
    headers['X-Assistant-Record-Status'] = 'removed';
    await assert.rejects(exchange());
});

test('a deleted purchase draft clears recovery without reopening, receiving or recreating it', async () => {
    const { ui, calls, services, receipt } = await fixture(0, { status: 'removed' });
    assert.equal(ui.recordStatus, 'removed');
    assert.deepEqual(ui.recordCard, receipt);
    assert.equal(services.purchaseStore.pending, null);
    assert.ok(!ui.reopenAction() && !ui.canReceive() && !ui.savedRecordUrl());
    await ui.openDraft();
    await ui.receiveGoods(click());
    assert.deepEqual(calls.map(([path]) => path), ['purchases/status']);
});
