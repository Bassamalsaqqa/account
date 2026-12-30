import test from 'node:test';
import assert from 'node:assert/strict';
import edits from '../../contracts/assistant/amendments/v1/examples.json' with { type: 'json' };
import purchases from '../../contracts/assistant/purchases/v1/examples.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { actionDigest, checkRecordReview, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const shopDate = time.slice(0, 10);
const reply = (card, recordStatus = 'draft') => ({ card, recordStatus, time, started: time, shopDate });
const { company, actor } = edits.capabilities[0].response;
const config = { company: company.id, actor: actor.id, enabled: true, records: true, purchases: true,
    amendments: true, canChangePrice: false, recordRoutes: { 'purchase.edit': '/purchases/RECORD_ID' } };

test('amendments use only the versioned POST exchanges and separate source IDs', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'draft' };
    for (const [verb, pairs] of Object.entries(edits)) {
        for (const { request, response } of pairs) {
            assert.deepEqual(await post('amendments/' + verb, request, 'csrf', async () =>
                Response.json(response, { headers })), reply(response));
        }
    }
    const { request } = edits.prepare[0];
    await assert.rejects(post('drafts/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('amendments/prepare', { ...request, request_key: request.form.source }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

for (const [i, { request, response }] of edits.prepare.entries()) {
    test('exact amendment terms and target in ' + request.form.proposed.document_locale, async () => {
        const opened = edits.open[i].response;
        const check = card => checkRecordReview(reply(card), config, request, null, false, opened);
        assert.deepEqual(recordRequest(request.action, request.form.proposed, null, shopDate, request.form.source).form, request.form);
        await check(response);
        for (const change of [
            t => { t.source.operation_ref = response.operation_ref; },
            t => { t.before.form.vendor_invoice_number = '1'; },
            t => { t.after.vendor.id = actor.id; },
            t => { t.after.purchase_date = '2026-12-29'; },
            t => { t.after.lines[0].unit_cost = '9.99'; },
            t => { t.after.total = '0.00'; },
        ]) {
            const card = structuredClone(response);
            change(card.terms);
            card.review_digest = await digest({ action: card.action, terms: card.terms });
            await assert.rejects(check(card));
        }
        const revised = edits.revise[i];
        await checkRecordReview(reply(revised.response), config, revised.request, response, false, opened);
        const receipt = edits.confirm[i].response;
        assert.equal(await verifyResult(reply(receipt, 'changed'), revised.response), 'changed');
        assert.equal(await verifyResult(reply(receipt, 'converted'), revised.response), 'unverified');
        await assert.rejects(verifyResult(reply({ ...receipt, record: { id: actor.id, number: null } }), revised.response));
    });
}

test('clearing a warehouse must preserve its identity and change something else', async () => {
    const opened = edits.open[1].response;
    for (const [changed, remapped] of [[true, false], [false, false], [true, true]]) {
        const { request, response } = structuredClone(edits.prepare[1]);
        const { terms, action } = response;
        if (!changed) terms.after = structuredClone(terms.before);
        terms.after.form.warehouse = null;
        if (remapped) terms.after.warehouse.id = actor.id;
        request.form.proposed = terms.after.form;
        response.review_digest = await digest({ action, terms });
        const verification = checkRecordReview(reply(response), config, request, null, false, opened);
        if (changed && !remapped) await verification;
        else await assert.rejects(verification);
    }
    // The opened draft used Main, but the first review explicitly selected Branch.
    const { request, response } = structuredClone(edits.revise[0]);
    const { terms, action } = response;
    request.form.proposed.warehouse = terms.after.form.warehouse = null;
    terms.after.warehouse = terms.before.warehouse;
    response.review_digest = await digest({ action, terms });
    await assert.rejects(checkRecordReview(reply(response), config, request, edits.prepare[0].response,
        false, edits.open[0].response));
});

test('recovered purchase opens the latest edit, retries only a revision and checks a lost save while paused', async () => {
    const opened = structuredClone(edits.open[0].response);
    const original = { ...purchases.confirm[0].response, operation_ref: opened.source.operation_ref,
        record: { id: opened.source.id, number: null } };
    let initial = { ...original, dispatched: time, action_digest: await actionDigest(original) };
    let pending, receipt, second, failure = true, denied = false;
    const calls = [];
    const services = {
        elapsed: () => 0, store: { read: async () => null },
        purchaseStore: { read: async () => initial, forget: async () => { initial = null; } },
        amendmentStore: { read: async () => pending, save: async data => { pending = data; }, forget: async () => { pending = null; } },
        send: async (path, body) => {
            calls.push({ path, body });
            if (path === 'purchases/status') return reply(original);
            if (path === 'amendments/status') return reply(receipt);
            if (path === 'amendments/open') return reply(structuredClone(opened));
            if (denied) throw Error('DENIED_WITHOUT_DATA');
            if (path === 'amendments/prepare' && receipt) {
                second = structuredClone(edits.prepare[0].response);
                second.operation_ref = crypto.randomUUID();
                second.review_ref = crypto.randomUUID();
                second.terms = { source: opened.source, before: opened.terms,
                    after: { ...opened.terms, form: body.form.proposed } };
                second.review_digest = await digest({ action: second.action, terms: second.terms });
                return reply(second);
            }
            if (path === 'amendments/revise' && failure) {
                failure = false;
                throw Error('UNAVAILABLE');
            }
            if (path === 'amendments/confirm') {
                const { request_key, client_event_id, payload_digest } = body;
                if (second) return reply({ ...receipt, request_key, client_event_id, payload_digest,
                    operation_ref: body.operation_ref, review_ref: body.review_ref, revision: body.revision,
                    review_digest: body.review_digest });
                receipt = { ...edits.confirm[0].response, request_key, client_event_id, payload_digest };
                throw Error('UNAVAILABLE');
            }
            return reply(edits[path.split('/')[1]][0].response);
        },
    };
    const ui = workspace(config, services);
    await ui.start();
    await ui.checkRecord();
    assert.equal(ui.reopenAction(), 'purchase.edit');
    assert.ok(!ui.newRecordActions().includes('purchase.edit'));
    await ui.openDraft();
    assert.deepEqual(ui.recordForm, opened.terms.form);
    ui.changeRecordLine();
    assert.equal(ui.recordForm.lines.at(-1).unit_cost, '');
    ui.recordForm = structuredClone(edits.prepare[0].request.form.proposed);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview', ui.error);
    ui.editRecord();
    ui.recordForm = structuredClone(edits.revise[0].request.form.proposed);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordInterrupted');
    assert.equal(ui.recordForm, null);
    await ui.retryRecord();
    assert.deepEqual(calls.at(-1), calls.at(-2));
    assert.equal(ui.phase, 'recordReview', ui.error);
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordPending');
    assert.deepEqual(Object.keys(pending).sort(), ['action_digest', 'amendment_version', 'client_event_id', 'company_id',
        'dispatched', 'expires_at', 'operation_ref', 'payload_digest', 'protocol_version', 'request_key',
        'review_digest', 'review_ref', 'revision', 'source_ref', 'target_digest']);
    const paused = workspace({ ...config, enabled: false, records: false, amendments: false, purchases: false }, services);
    await paused.start();
    assert.equal(paused.phase, 'recordPending');
    opened.source.operation_ref = receipt.operation_ref;
    opened.terms = edits.revise[0].response.terms.after;
    const recovered = workspace(config, services);
    await recovered.start();
    await recovered.checkRecord();
    assert.equal(recovered.savedRecordUrl(), '/purchases/' + receipt.record.id);
    await recovered.openDraft();
    assert.equal(calls.at(-1).body.source, receipt.operation_ref);
    assert.deepEqual(recovered.recordForm, opened.terms.form);
    await paused.checkRecord();
    assert.equal(paused.phase, 'recordSaved');
    assert.equal(paused.reopenAction(), '');
    assert.equal(calls.filter(c => c.path.endsWith('/confirm')).length, 1);
    recovered.recordForm.vendor_invoice_number = '0043';
    await recovered.prepareRecord();
    assert.equal(recovered.phase, 'recordReview', recovered.error);
    assert.equal(calls.at(-1).body.form.source, receipt.operation_ref);
    await recovered.saveRecord(second.review_ref);
    assert.equal(recovered.phase, 'recordSaved', recovered.error);
    assert.equal(recovered.recordCard.operation_ref, second.operation_ref);
    assert.equal(recovered.recordCard.record.id, original.record.id);
    opened.source = { ...opened.source, operation_ref: second.operation_ref };
    opened.terms = second.terms.after;
    await recovered.openDraft();
    assert.equal(recovered.recordForm.vendor_invoice_number, '0043');
    denied = true;
    recovered.recordForm.vendor_invoice_number = '0044';
    await recovered.prepareRecord();
    assert.equal(recovered.phase, 'blocked');
    assert.equal(recovered.recordForm, null);
    assert.equal(recovered.recordCard, null);
});

test('Back after a superseded purchase preparation keeps the receipt without restoring edit eligibility', async () => {
    const opened = edits.open[0].response;
    const original = { ...purchases.confirm[0].response, operation_ref: opened.source.operation_ref,
        record: { id: opened.source.id, number: null } };
    let pending = { ...original, dispatched: time, action_digest: await actionDigest(original) };
    const calls = [];
    const ui = workspace({ ...config, recordRoutes: { 'purchase.draft': '/purchases/RECORD_ID' } }, {
        elapsed: () => 0, store: { read: async () => null },
        purchaseStore: { read: async () => pending, forget: async () => { pending = null; } },
        send: async path => {
            calls.push(path);
            if (path === 'purchases/status') return reply(original);
            if (path === 'amendments/capabilities') return reply(edits.capabilities[0].response);
            if (path === 'amendments/open') return reply(opened);
            throw Object.assign(Error('STALE_REVIEW'), { status: 409 });
        },
    });
    await ui.start();
    await ui.checkRecord();
    await ui.openDraft();
    ui.recordForm = structuredClone(edits.prepare[0].request.form.proposed);
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordStale');
    assert.equal(ui.canEditRecord(), false);
    ui.editRecord();
    await ui.prepareRecord();
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordSaved');
    assert.equal(ui.recordStatus, 'unverified');
    assert.equal(ui.savedRecordUrl(), '/purchases/' + original.record.id);
    assert.equal(ui.reopenAction(), '');
    await ui.openDraft();
    assert.deepEqual(calls, ['purchases/status', 'amendments/capabilities', 'amendments/open', 'amendments/prepare']);
});
