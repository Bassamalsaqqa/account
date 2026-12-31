import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import updates from '../../contracts/assistant/updates/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-29T09:00:00Z';
const shopDate = time.slice(0, 10);
const card = (verb, i = 0) => structuredClone(examples[verb][i].response);
const response = data => Response.json(data, { headers: {
    'Cache-Control': 'no-store', 'X-Assistant-Started-At': time, 'X-Assistant-Time': time,
    'X-Assistant-Shop-Date': shopDate, 'X-Assistant-Record-Status': 'changed',
} });

test('only the matching verified result opens the existing shop detail route', async () => {
    const paths = ['customers', 'vendors', 'products', 'quotations', 'invoices'];
    for (const [i, path] of paths.entries()) {
        const { ui, config, revise } = fixture(i);
        const result = card('confirm', i);
        config.recordRoutes = { [result.action]: '/' + path + '/RECORD_ID' };
        await revise();
        assert.equal(ui.savedRecordUrl(), null);
        await ui.saveRecord(ui.recordCard.review_ref);
        assert.equal(ui.phase, 'recordSaved');
        assert.equal(ui.savedRecordUrl(), '/' + path + '/' + result.record.id);
        ui.recordCard.company_id = sale.enabled.actor.id;
        assert.equal(ui.savedRecordUrl(), null);
        ui.recordCard.company_id = config.company;
        ui.recordCard.record.id = sale.enabled.actor.id;
        assert.equal(ui.savedRecordUrl(), null);
        ui.recordCard.record.id = '../customers';
        assert.equal(ui.savedRecordUrl(), null);
    }
});

test('an interrupted save uses a separate encrypted records namespace after a reload', async () => {
    const storage = new Map();
    const browser = {
        get length() { return storage.size; },
        key: i => [...storage.keys()][i],
        getItem: k => storage.get(k) ?? null,
        setItem: (k, v) => storage.set(k, v),
        removeItem: k => storage.delete(k),
    };
    const secret = btoa('k'.repeat(32));
    const f = fixture();
    f.services.recordStore = recoveryStore(secret, browser, 'assistant.web.records.v1');
    f.replies['records/confirm'] = Error('UNAVAILABLE');
    await f.revise();
    await f.ui.saveRecord(f.ui.recordCard.review_ref);
    assert.equal(f.ui.phase, 'recordPending');
    assert.equal(storage.size, 1);
    assert.equal(await recoveryStore(secret, browser).read(), null);
    assert.equal(await recoveryStore(btoa('b'.repeat(32)), browser, 'assistant.web.records.v1').read(), null);
    const pending = await f.services.recordStore.read();
    for (const key of ['action', 'action_ref', 'terms', 'record', 'form', 'phone', 'name_en']) assert.ok(!(key in pending));
    f.config.enabled = f.config.records = false;
    f.services.recordStore = recoveryStore(secret, browser, 'assistant.web.records.v1');
    const restored = f.create();
    await restored.start();
    assert.equal(restored.phase, 'recordPending');
    f.replies['records/status'] = body => ({ ...card('confirm'), ...event(body) });
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordSaved');
    assert.equal(storage.size, 0);
    assert.equal(f.calls.filter(x => x.path === 'records/confirm').length, 1);
});

test('records wire accepts all pinned exchanges and empty grants, rejects additions and missing names', async () => {
    for (const [verb, cases] of Object.entries(examples)) {
        for (const { request, response: reply } of cases) {
            const path = 'records/' + verb;
            const result = await post(path, request, 'csrf', async (url, options) => {
                assert.equal(url, '/api/assistant/v1/' + path);
                assert.deepEqual(JSON.parse(options.body), request);
                return response(reply);
            });
            assert.deepEqual(result.card, reply);
            assert.equal(result.recordStatus, 'changed');
            await assert.rejects(post(path, { ...request, post: true }, 'csrf', assert.fail), /INVALID_REQUEST/);
            await assert.rejects(post(path, request, 'csrf', async () => response({ ...reply, extra: true })), /UNVERIFIED/);
        }
    }
    await post('records/capabilities', examples.capabilities[0].request, 'csrf',
        async () => response({ ...card('capabilities'), actions: [] }));
    const { request } = examples.prepare[0];
    await assert.rejects(post('records/prepare', { ...request, form: { ...request.form, name_en: null } }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

const event = ({ request_key, client_event_id, payload_digest, operation_ref }) =>
    ({ request_key, client_event_id, payload_digest, operation_ref });

function fixture(i = 0) {
    let proof, elapsed = 0;
    const calls = [];
    const config = { company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, records: true, canChangePrice: true };
    const replies = {
        capabilities: sale.enabled,
        'records/capabilities': card('capabilities'),
        'records/prepare': card('prepare', i),
        'records/revise': card('revise', i),
        'records/confirm': body => ({ ...card('confirm', i), ...event(body) }),
    };
    const services = {
        elapsed: () => elapsed,
        store: { read: async () => null },
        recordStore: {
            read: async () => proof,
            save: async data => { proof = structuredClone(data); },
            forget: async () => { proof = null; },
        },
        send: async (path, body) => {
            calls.push({ path, body });
            const reply = replies[path];
            if (reply instanceof Error) throw reply;
            return { started: '2026-12-29T09:02:00Z', time: '2026-12-29T09:02:00Z', shopDate: services.shopDate ?? shopDate,
                recordStatus: 'changed', card: typeof reply === 'function' ? reply(body) : structuredClone(reply) };
        },
    };
    const create = () => workspace(config, services);
    const ui = create();
    const prepare = async () => {
        await ui.start();
        ui.chooseRecord(examples.prepare[i].request.action);
        ui.recordForm = structuredClone(examples.prepare[i].request.form);
        await ui.prepareRecord();
    };
    const revise = async () => {
        await prepare();
        ui.editRecord();
        ui.recordForm = structuredClone(examples.revise[i].request.form);
        await ui.prepareRecord();
    };
    return { ui, prepare, revise, calls, replies, create, config, services, proof: () => proof, advance: ms => { elapsed += ms; } };
}

test('no discovery by default or when disabled, absent, unavailable or empty profile preserves primary actions', async () => {
    for (const records of [undefined, false, true]) {
        for (const reply of [Error('NOT_FOUND'), Error('UNAVAILABLE'), { ...card('capabilities'), actions: [] }]) {
            const { ui, config, calls, replies } = fixture();
            config.records = records;
            replies['records/capabilities'] = reply;
            await ui.start();
            ui.chooseRecord('sale.draft');
            assert.equal(ui.phase, 'idle');
            assert.equal(ui.canSend, true);
            assert.equal(ui.recordForm, null);
            assert.deepEqual(ui.recordActions, []);
            assert.equal(calls.length, records ? 2 : 1);
        }
    }
});

test('all bilingual reviews require explicit save of exact revised terms', async () => {
    for (const [i, example] of examples.revise.entries()) {
        const { ui, calls, revise, proof } = fixture(i);
        await revise();
        assert.equal(ui.phase, 'recordReview', ui.error);
        assert.deepEqual(calls.at(-1).body.form, example.request.form);
        await ui.saveRecord(card('prepare', i).review_ref);
        assert.equal(calls.length, 4);
        await ui.saveRecord(example.response.review_ref);
        assert.equal(ui.phase, 'recordSaved', ui.error);
        const { payload_digest, ...command } = calls.at(-1).body;
        assert.equal(payload_digest, await digest(command));
        assert.equal(ui.recordStatus, 'changed');
        assert.equal(proof(), null);
    }
});

test('record discovery checks actor and company, respects action grants and supports record-only access', async () => {
    for (const field of ['actor', 'company']) {
        const { ui, replies } = fixture();
        replies['records/capabilities'][field].id = card('prepare', 3).terms.customer.id;
        await ui.start();
        assert.equal(ui.phase, 'blocked');
        assert.deepEqual(ui.recordActions, []);
    }
    const { ui, replies } = fixture();
    replies.capabilities = Object.assign(Error('DENIED_WITHOUT_DATA'), { status: 403 });
    replies['records/capabilities'].actions = ['product.create'];
    await ui.start();
    ui.chooseRecord('sale.draft');
    assert.equal(ui.recordForm, null);
    ui.chooseRecord('product.create');
    assert.equal(ui.recordForm.barcode, '');
    assert.equal(ui.canSend, false);
});

test('complete editable forms preserve leading zeroes, normalize prices and codes and enforce line limits', async () => {
    const { ui, calls, config } = fixture(1);
    config.locale = 'ar';
    await ui.start();
    ui.chooseRecord('sale.draft');
    assert.equal(ui.recordForm.document_locale, 'ar');
    for (let i = 0; i < 13; i++) ui.changeRecordLine();
    assert.equal(ui.recordForm.lines.length, 12);
    for (let i = 0; i < 13; i++) ui.changeRecordLine(0);
    assert.equal(ui.recordForm.lines.length, 1);
    Object.assign(ui.recordForm.lines[0], { quantity: '٠٫١٢٣٤٥٦٧', product: ' دفاتر ', unit_price: '١٫٢' });
    ui.recordForm.customer = ' أمل ';
    await ui.prepareRecord();
    assert.equal(ui.error, 'quantity_error');
    assert.equal(calls.length, 2);
    ui.recordForm.lines[0].quantity = '۰٫۱۲۳۴۵۶';
    await ui.prepareRecord();
    assert.deepEqual(calls.at(-1).body.form.lines[0], {
        quantity: '0.123456', product: 'دفاتر', unit_price: '1.20', unit_code: null, tax_code: null,
    });
    ui.cancelRecord();
    ui.chooseRecord('product.create');
    Object.assign(ui.recordForm, { name_en: ' Toy ', sku: ' 000T ', barcode: ' 000987 ', unit_code: 'ea', sale_price: '0' });
    await ui.prepareRecord();
    assert.equal(calls.at(-1).body.form.sku, '000T');
    assert.equal(calls.at(-1).body.form.barcode, '000987');
    assert.equal(calls.at(-1).body.form.sale_price, '0.00');
    ui.cancelRecord();
    ui.chooseRecord('vendor.create');
    Object.assign(ui.recordForm, { ...examples.prepare[1].request.form, code: ' v-01 ' });
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordReview');
    assert.equal(calls.at(-1).body.form.code, 'V-01');
});

test('even a matching digest cannot authorize contradictory review terms', async () => {
    for (const [index, change] of [
        [0, t => t.code = null], [1, t => t.name_en = 'Other'], [2, t => t.barcode = '1234'],
        [3, t => t.issue_date = '2026-12-30'], [4, t => t.form.customer = 'Other'],
        [4, t => t.lines[0].basis = 'manual'], [4, t => t.lines[0].quantity = '3'],
        [4, t => t.lines.push(t.lines[0])], [8, t => t.tax_amount = '1.11'],
        [8, t => t.lines[0].tax.code = 'Other'], [8, t => t.lines[0].tax.calculation = 'exclusive'],
        [9, t => t.lines[0].tax_amount = '1.27'], [9, t => t.total = '8.00'], [9, t => t.subtotal = '8.01'],
    ]) {
        const { ui, replies, prepare } = fixture(index);
        const review = replies['records/prepare'];
        change(review.terms);
        review.review_digest = await digest({ action: review.action, terms: review.terms });
        await prepare();
        assert.equal(ui.phase, 'recordEdit');
        assert.equal(ui.error, 'UNVERIFIED');
    }
});

test('review parent, revision, digest, handle rotation, server clock and expiry gates survive delayed storage', async () => {
    for (const key of ['operation_ref', 'review_ref', 'revision', 'review_digest', 'action_ref']) {
        const { ui, replies, revise } = fixture();
        replies['records/revise'][key] = key === 'operation_ref' ? card('prepare', 2).operation_ref : card('prepare')[key];
        await revise();
        assert.equal(ui.phase, 'recordInterrupted', key);
        assert.equal(ui.recordCard, null);
        replies['records/revise'] = card('revise');
        await ui.retryRecord();
        assert.equal(ui.phase, 'recordReview');
        assert.equal(ui.recordCard.revision, 2);
    }
    const { ui, calls, revise, services, advance } = fixture();
    await revise();
    services.recordStore.save = async () => advance(300000);
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordStale');
    assert.equal(calls.length, 4);
});

const refs = ({ operation_ref, review_ref, revision }) => ({ operation_ref, review_ref, revision });
const observed = (proof, state) => ({
    protocol_version: 1, record_version: 1, kind: 'record_status', state, company_id: proof.company_id,
    checked_at: '2026-12-29T09:02:00Z', ...event(proof),
});
const absent = (proof, request) => ({
    ...observed(proof, 'known_absent'), ...refs(proof), review_digest: proof.review_digest,
    expires_at: proof.expires_at, lookup_id: request.lookup_id,
});

async function interrupted() {
    const f = fixture();
    f.replies['records/confirm'] = Error('UNAVAILABLE');
    await f.revise();
    await f.ui.saveRecord(f.ui.recordCard.review_ref);
    assert.equal(f.ui.phase, 'recordPending');
    return f;
}

test('paused recovery preserves only evidence, never replays and requires exact parent cancellation after absence', async () => {
    const { create, config, proof, calls, replies } = await interrupted();
    const original = proof();
    assert.deepEqual(Object.keys(original).sort(), ['action_digest', 'client_event_id', 'company_id', 'dispatched',
        'expires_at', 'operation_ref', 'payload_digest', 'protocol_version', 'record_version', 'request_key',
        'review_digest', 'review_ref', 'revision']);
    assert.equal(original.dispatched, '2026-12-29T09:02:00Z');
    config.enabled = config.records = false;
    const ui = create();
    await ui.start();
    assert.equal(calls.length, 5);
    assert.equal(ui.phase, 'recordPending');
    for (const reply of [Error('NOT_FOUND'), observed(original, 'unknown'), observed(original, 'rejected'),
        { ...observed(original, 'cancelled'), checked_at: time }, absent(original, { lookup_id: card('prepare', 3).review_ref })]) {
        replies['records/status'] = reply;
        await ui.checkRecord();
        assert.equal(ui.phase, 'recordPending');
        assert.equal(proof(), original);
    }
    replies['records/status'] = request => absent(original, request);
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordAbsent');
    await ui.saveRecord(original.review_ref);
    ui.chooseRecord('sale.draft');
    assert.equal(ui.phase, 'recordAbsent');
    replies['records/cancel'] = { ...card('cancel'), ...refs(original), revision: 1 };
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordPending');
    assert.equal(proof(), original);
    await ui.checkRecord();
    replies['records/cancel'] = { ...card('cancel'), ...refs(original) };
    await ui.cancelRecord();
    assert.deepEqual(refs(calls.at(-1).body), refs(original));
    assert.equal(ui.phase, 'recordCancelled');
    assert.equal(proof(), null);
    assert.equal(calls.filter(call => call.path === 'records/confirm').length, 1);
});

test('saved evidence binds exact operation, action and digests even when cancellation loses the race', async () => {
    const { ui, proof, replies } = await interrupted();
    const result = { ...card('confirm'), ...event(proof()) };
    for (const key of ['request_key', 'client_event_id', 'company_id', 'operation_ref', 'review_digest',
        'review_ref', 'payload_digest', 'revision', 'action', 'saved_at']) {
        replies['records/status'] = { ...result, [key]: key === 'saved_at' ? time : key === 'revision' ? 1
            : key === 'company_id' ? card('prepare').actor.id : card('confirm', 2)[key] };
        await ui.checkRecord();
        assert.equal(ui.phase, 'recordPending', key);
    }
    replies['records/status'] = request => absent(proof(), request);
    await ui.checkRecord();
    replies['records/cancel'] = result;
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordSaved');
    assert.equal(ui.recordStatus, 'changed');
    assert.equal(proof(), null);
});

test('missing or unsupported lifecycle never invents a current status', async () => {
    for (const recordStatus of [undefined, 'posted', 'unsupported']) {
        const { ui, services, proof, replies } = await interrupted();
        const send = services.send;
        replies['records/status'] = { ...card('confirm'), ...event(proof()) };
        // The workspace captures send at construction, so recover on a fresh instance.
        const recovered = workspace({ company: sale.enabled.company.id, actor: sale.enabled.actor.id }, {
            ...services, send: async (...args) => ({ ...await send(...args), recordStatus }),
        });
        await recovered.start();
        await recovered.checkRecord();
        assert.equal(recovered.phase, 'recordSaved');
        assert.equal(recovered.recordStatus, 'unverified');
        ui.invalidate();
    }
});

test('unresolved cash and record saves stay reachable together through either unreadable namespace during a pause', async () => {
    for (const damaged of [null, 'cash', 'record']) {
        const storage = new Map();
        const browser = {
            get length() { return storage.size; },
            key: i => [...storage.keys()][i],
            getItem: k => storage.get(k) ?? null,
            setItem: (k, v) => storage.set(k, v),
            removeItem: k => storage.delete(k),
        };
        const secret = btoa('k'.repeat(32));
        const f = await interrupted();
        const record = f.proof();
        const cash = { company_id: f.config.company, client_event_id: crypto.randomUUID() };
        const store = recoveryStore(secret, browser);
        const recordStore = recoveryStore(secret, browser, 'assistant.web.records.v1');
        await store.save(cash);
        await recordStore.save(record);
        if (damaged) storage.set([...storage.keys()][damaged === 'cash' ? 0 : 1], 'damaged');
        const ui = workspace({ ...f.config, records: false, enabled: false }, { ...f.services, store, recordStore });
        await ui.start();
        assert.equal(ui.phase, damaged === 'cash' ? 'unreadable' : 'pending');
        assert.equal(ui.attemptCount, 2);
        assert.equal(ui.attemptPosition, 1);
        await ui.moveAttempt(1);
        assert.equal(ui.attemptPosition, 2);
        assert.equal(ui.phase, damaged === 'record' ? 'recordUnreadable' : 'recordPending');
        await ui.moveAttempt(-1);
        assert.equal(ui.phase, damaged === 'cash' ? 'unreadable' : 'pending');
        await ui.moveAttempt(1);
        assert.equal(storage.size, 2);
        if (damaged !== 'record') {
            f.replies['records/status'] = { ...card('confirm'), ...event(record) };
            await ui.checkRecord();
            assert.equal(ui.phase, 'recordSaved');
            assert.equal(ui.attemptCount, 1);
            assert.equal(storage.size, 1);
            await ui.newConversation();
            assert.equal(ui.phase, damaged === 'cash' ? 'unreadable' : 'pending');
        }
        assert.equal(f.calls.filter(call => call.path === 'records/confirm').length, 1);
    }
});

test('closing a completed save purges its result before rediscovery with revoked grants', async () => {
    const { ui, revise, replies } = fixture();
    await revise();
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordSaved');
    ui.detach = () => {};
    ui.close();
    assert.equal(ui.recordCard, null);
    replies['records/capabilities'].actions = [];
    await ui.start();
    assert.equal(ui.phase, 'idle');
    assert.equal(ui.recordStatus, null);
});

test('unchanged selectors cannot move to a different record even under a new digest on revise', async () => {
    for (const [index, select] of [[2, t => t.unit], [3, t => t.customer], [4, t => t.warehouse],
        [4, t => t.lines[0].product], [3, t => t.lines[0].unit]]) {
        const { ui, replies, revise } = fixture(index);
        const rev = replies['records/revise'];
        select(rev.terms).id = card('prepare').actor.id;
        rev.review_digest = await digest({ action: rev.action, terms: rev.terms });
        await revise();
        assert.notEqual(ui.phase, 'recordReview');
        assert.equal(ui.error, 'UNVERIFIED');
    }
});

test('a lost revision must be recovered under its own key before another edit or cancellation', async () => {
    const { ui, calls, replies, revise } = fixture();
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    const sent = structuredClone(calls.at(-1).body);
    assert.equal(ui.phase, 'recordInterrupted');
    await ui.cancelRecord();
    assert.equal(calls.length, 4);
    replies['records/revise'] = card('revise');
    await ui.retryRecord();
    assert.deepEqual(calls.at(-1).body, sent);
    assert.equal(ui.phase, 'recordReview');
    replies['records/cancel'] = { ...card('cancel'), ...refs(ui.recordCard) };
    await ui.cancelRecord();
    assert.equal(calls.at(-1).body.revision, 2);
    assert.equal(ui.phase, 'recordCancelled');
});

test('stopped revisions keep cancellation but remove the ability to edit or save', async () => {
    const { ui, replies, revise, calls } = fixture();
    replies['records/revise'] = Error('STOPPED');
    await revise();
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordForm, null);
    assert.equal(ui.recordCard, null);
    await ui.editRecord();
    await ui.saveRecord(card('prepare').review_ref);
    assert.equal(calls.length, 4);
    replies['records/cancel'] = { ...card('cancel'), ...refs(card('prepare')) };
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled');
});

test('a late replay of an interrupted revision can only edit or cancel the expired successor', async () => {
    const { ui, replies, revise, calls, advance } = fixture();
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    advance(460000);
    const expired = card('revise');
    expired.expires_at = '2026-12-29T09:01:00Z';
    replies['records/revise'] = expired;
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordStale');
    assert.equal(ui.recordCard.revision, 2);
    await ui.saveRecord(expired.review_ref);
    ui.editRecord();
    assert.equal(ui.phase, 'recordEdit');
    assert.deepEqual(ui.recordForm, examples.revise[0].request.form);
    assert.equal(calls.filter(c => c.path === 'records/confirm').length, 0);
});

test('an undispatched cancellation race needs evidence of the reviewed confirmation digest', async () => {
    const { ui, replies, revise } = fixture();
    await revise();
    replies['records/cancel'] = { ...card('confirm'), payload_digest: card('confirm', 2).payload_digest };
    await ui.cancelRecord();
    assert.notEqual(ui.phase, 'recordSaved');
    assert.equal(ui.error, 'UNVERIFIED');
    replies['records/cancel'] = card('confirm');
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordSaved');
});

test('an exact revision replay from the previous business day is only editable or cancellable', async () => {
    const { ui, replies, revise, calls, services } = fixture(3);
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    assert.equal(ui.phase, 'recordInterrupted');
    replies['records/revise'] = card('revise', 3);
    services.shopDate = '2026-12-30';
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordStale');
    assert.equal(ui.recordCard.revision, 2);
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(calls.filter(c => c.path === 'records/confirm').length, 0);
    replies['records/cancel'] = { ...card('cancel', 3), ...refs(ui.recordCard) };
    await ui.cancelRecord();
    assert.equal(calls.at(-1).body.revision, 2);
    assert.equal(ui.phase, 'recordCancelled');
});

test('a new product needs a SKU before leaving the editable form', async () => {
    const { ui, calls } = fixture(2);
    await ui.start();
    ui.chooseRecord('product.create');
    ui.recordForm = { ...examples.prepare[2].request.form, sku: '   ' };
    await ui.prepareRecord();
    assert.equal(ui.phase, 'recordEdit');
    assert.ok(ui.error);
    assert.ok(!calls.some(c => c.path === 'records/prepare'));
});

test('a restricted manual price stays editable without submitting an unavailable override', async () => {
    for (const allowed of [false, undefined]) {
        const { ui, config, calls } = fixture(4);
        config.canChangePrice = allowed;
        await ui.start();
        ui.chooseRecord('sale.draft');
        ui.recordForm = structuredClone(examples.prepare[4].request.form);
        ui.recordForm.lines[0].unit_price = '1.00';
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordEdit');
        assert.equal(ui.recordForm.lines[0].unit_price, '1.00');
        assert.ok(!calls.some(c => c.path === 'records/prepare'));
        ui.recordForm.lines[0].unit_price = '';
        await ui.prepareRecord();
        assert.equal(calls.at(-1).body.form.lines[0].unit_price, null);
    }
});

test('vendor codes use the same ASCII uppercase transformation as the server', async () => {
    const { ui, calls } = fixture(1);
    await ui.start();
    ui.chooseRecord('vendor.create');
    ui.recordForm = { ...examples.prepare[1].request.form, code: ' árß-01 ' };
    await ui.prepareRecord();
    assert.equal(calls.at(-1).body.form.code, 'áRß-01');
});

test('a row 10 precision error targets its own input and keeps all twelve lines', async () => {
    const { ui, calls } = fixture(4);
    await ui.start();
    ui.chooseRecord('sale.draft');
    const form = structuredClone(examples.prepare[4].request.form);
    form.lines = Array.from({ length: 12 }, () => ({ ...form.lines[0] }));
    form.lines[9].quantity = '٢٫٠٠٠٠٠٠١';
    ui.recordForm = form;
    let target;
    ui.$nextTick = task => queueMicrotask(task);
    ui.$refs = { recordFields: { querySelector: selector => ({ focus: () => { target = selector; } }) } };
    await ui.prepareRecord();
    assert.equal(ui.error, 'quantity_error');
    assert.equal(ui.recordProblem, '9-quantity');
    assert.equal(target, '[data-record-field="9-quantity"]');
    assert.equal(ui.recordForm.lines.length, 12);
    assert.equal(calls.length, 2);
    form.lines[9].quantity = '٢';
    form.lines[10].unit_price = '٢٫٠٠١';
    await ui.prepareRecord();
    assert.equal(ui.error, 'amount_error');
    assert.equal(ui.recordProblem, '10-unit_price');
    assert.equal(target, '[data-record-field="10-unit_price"]');
    assert.equal(calls.length, 2);
});

test('record defaults use the enabled shop language and prevent stale document dates', async () => {
    const { ui, config, calls } = fixture(3);
    config.recordLocales = ['ar'];
    config.locale = 'en';
    await ui.start();
    ui.chooseRecord('customer.create');
    assert.equal(ui.recordForm.preferred_locale, 'ar');
    ui.cancelRecord();
    ui.chooseRecord('quotation.draft');
    assert.equal(ui.recordForm.document_locale, 'ar');
    ui.recordForm.customer = 'الندى';
    ui.recordForm.lines[0] = { ...examples.prepare[3].request.form.lines[0] };
    ui.recordForm.expiry_date = '2026-12-28';
    await ui.prepareRecord();
    assert.equal(ui.recordProblem, 'expiry_date');
    assert.equal(calls.length, 2);
});

test('reopening with inaccessible recovery storage removes an unverified product review', async () => {
    const { ui, prepare, services, replies } = fixture(2);
    await prepare();
    ui.detach = () => {};
    ui.close();
    services.store.read = async () => { throw new Error('storage'); };
    replies['records/capabilities'].actions = [];
    await ui.start();
    assert.equal(ui.storageReady, false);
    assert.equal(ui.recordCard, null);
    assert.equal(ui.recordForm, null);
    assert.deepEqual(ui.recordActions, []);
    assert.ok(!ui.inRecords);
});

test('after an interrupted edit, temporary errors cannot revive the superseded parent', async () => {
    const { ui, calls, replies, revise } = fixture(3);
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    const exact = structuredClone(calls.at(-1).body);
    for (const reason of ['RATE_LIMITED', 'STOPPED', 'UNAVAILABLE']) {
        replies['records/revise'] = Error(reason);
        await ui.retryRecord();
        assert.equal(ui.phase, 'recordInterrupted', reason);
        assert.equal(ui.recordCard, null);
        assert.equal(ui.recordForm, null);
        await ui.cancelRecord();
        assert.deepEqual(calls.at(-1).body, exact);
    }
    replies['records/revise'] = card('revise', 3);
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordReview');
    assert.equal(ui.recordCard.revision, 2);
    assert.deepEqual(calls.at(-1).body, exact);
    assert.equal(calls.filter(c => c.path === 'records/cancel').length, 0);
});

test('an interrupted revision reopens with an exact replay even after its input date passed', async () => {
    const { ui, calls, replies, services, prepare } = fixture(3);
    await prepare();
    ui.editRecord();
    ui.recordForm = structuredClone(examples.revise[3].request.form);
    ui.recordForm.expiry_date = shopDate;
    replies['records/revise'] = Error('UNAVAILABLE');
    await ui.prepareRecord();
    const exact = structuredClone(calls.at(-1).body);
    ui.detach = () => {};
    ui.close();
    services.shopDate = '2026-12-30';
    await ui.start();
    const next = card('revise', 3);
    next.terms.form.expiry_date = shopDate;
    next.review_digest = await digest({ action: next.action, terms: next.terms });
    replies['records/revise'] = next;
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordStale');
    assert.equal(ui.recordCard.revision, 2);
    assert.deepEqual(calls.at(-1).body, exact);
});

test('a verified service pause during closure leaves only cancellation against the exact review', async () => {
    const { ui, prepare, calls, replies } = fixture();
    await prepare();
    const parent = refs(ui.recordCard);
    ui.detach = () => {};
    ui.close();
    replies['records/capabilities'] = Object.assign(Error('STOPPED'), { status: 503 });
    await ui.start();
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordCard, null);
    assert.equal(ui.recordForm, null);
    replies['records/cancel'] = { ...card('cancel'), ...parent };
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled');
    assert.deepEqual(refs(calls.at(-1).body), parent);
});

for (const mode of ['recordReview', 'recordEdit', 'rejected edit', 'recordStale']) {
    test('a confirmed pause after a discovery outage permits only withdrawal of the retained ' + mode, async () => {
        const { ui, prepare, calls, replies } = fixture();
        await prepare();
        const parent = refs(ui.recordCard);
        if (mode === 'recordEdit') ui.editRecord();
        if (mode === 'recordStale') ui.phase = 'recordStale';
        if (mode === 'rejected edit') {
            ui.editRecord();
            ui.recordForm = structuredClone(examples.revise[0].request.form);
            replies['records/revise'] = Error('CONFLICT');
            await ui.prepareRecord();
            assert.equal(calls.at(-1).path, 'records/revise');
            assert.equal(ui.phase, 'recordEdit');
        } else assert.equal(ui.phase, mode);
        ui.detach = () => {};
        ui.close();
        replies['records/capabilities'] = Error('UNAVAILABLE');
        await ui.start();
        assert.equal(ui.phase, 'unavailable');
        assert.equal(ui.recordCard, null);
        replies['records/capabilities'] = Object.assign(Error('STOPPED'), { status: 503 });
        await ui.start();
        assert.equal(ui.phase, 'recordPaused');
        assert.equal(ui.recordCard, null);
        assert.equal(ui.recordForm, null);
        replies['records/cancel'] = { ...card('cancel'), ...parent };
        await ui.cancelRecord();
        assert.equal(ui.phase, 'recordCancelled');
        assert.deepEqual(refs(calls.at(-1).body), parent);
        assert.ok(!calls.some(call => call.path === 'records/confirm'));
    });
}

test('browser constraints show the localized inline message for the first failing input only', async () => {
    const { ui } = fixture(2);
    await ui.start();
    ui.chooseRecord('product.create');
    let focused = '';
    const first = { dataset: { recordField: 'sku' }, type: 'text', validity: { valueMissing: true },
        focus: () => { focused = 'sku'; } };
    const second = { dataset: { recordField: 'unit_code' }, type: 'text', validity: { valueMissing: true } };
    ui.$nextTick = task => task();
    ui.$refs = { recordFields: { querySelector: () => first } };
    ui.invalidRecordField(first);
    ui.invalidRecordField(second);
    assert.equal(ui.error, 'record_required');
    assert.equal(ui.recordProblem, 'sku');
    assert.equal(focused, 'sku');
    ui.clearRecordProblem('sku');
    assert.equal(ui.error, '');
    first.dataset.recordField = 'expiry_date';
    first.type = 'date';
    ui.invalidRecordField(first);
    assert.equal(ui.error, 'record_date');
});

test('an interrupted edit waits for renewed access when reopening during a pause', async () => {
    const { ui, replies, revise, calls } = fixture();
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    const original = structuredClone(calls.at(-1).body);
    ui.detach = () => {};
    ui.close();
    replies['records/capabilities'] = Object.assign(Error('STOPPED'), { status: 503 });
    await ui.start();
    assert.equal(ui.phase, 'recordInterrupted');
    replies['records/revise'] = card('revise');
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordInterrupted');
    assert.equal(calls.filter(c => c.path === 'records/revise').length, 1);
    replies['records/capabilities'] = card('capabilities');
    await ui.retryRecord();
    assert.deepEqual(calls.at(-1).body, original);
    assert.equal(ui.phase, 'recordReview');
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordSaved');
});

test('a review from yesterday is stale on reopen even within its five minute lifetime', async () => {
    const { ui, services, prepare, calls } = fixture(4);
    await prepare();
    ui.detach = () => {};
    ui.close();
    services.shopDate = '2026-12-30';
    await ui.start();
    assert.equal(ui.phase, 'recordStale');
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(calls.filter(c => c.path === 'records/confirm').length, 0);
});

test('unavailable storage on reopen keeps an opaque dispatched proof available for status only', async () => {
    const { ui, services, calls, replies, revise } = fixture();
    await revise();
    replies['records/confirm'] = Error('UNAVAILABLE');
    await ui.saveRecord(ui.recordCard.review_ref);
    const initial = calls.at(-1).body;
    ui.detach = () => {};
    ui.close();
    services.store.read = async () => { throw Error('storage'); };
    await ui.start();
    assert.equal(ui.phase, 'recordPending');
    assert.equal(ui.storageReady, false);
    assert.equal(ui.recordForm, null);
    assert.equal(ui.recordCard, null);
    assert.equal(ui.recordAction, '');
    replies['records/status'] = body => ({ ...card('confirm'), ...event(body) });
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordSaved');
    assert.deepEqual(event(calls.at(-1).body), event(initial));
    assert.equal(calls.filter(c => c.path === 'records/confirm').length, 1);
});

test('leave an unrecoverable edit locally without sending the old approval or a stale cancellation', async () => {
    const { ui, calls, replies, revise } = fixture();
    replies['records/revise'] = Error('UNAVAILABLE');
    await revise();
    replies['records/revise'] = Error('CANNOT_PREPARE');
    await ui.retryRecord();
    assert.equal(ui.phase, 'recordInterrupted');
    await ui.leaveRecordEdit();
    assert.equal(ui.phase, 'idle');
    assert.equal(ui.recordCard, null);
    assert.equal(ui.recordParent, false);
    await ui.retryRecord();
    await ui.cancelRecord();
    await ui.saveRecord(card('prepare').review_ref);
    assert.equal(calls.filter(c => ['records/confirm', 'records/cancel'].includes(c.path)).length, 0);
    assert.equal(calls.filter(c => c.path === 'records/revise').length, 2);
});

test('leaving an interrupted edit cannot erase an uncertain save', async () => {
    const { ui, replies, revise } = fixture();
    await revise();
    replies['records/confirm'] = Error('UNAVAILABLE');
    await ui.saveRecord(ui.recordCard.review_ref);
    await ui.leaveRecordEdit();
    assert.equal(ui.phase, 'recordPending');
});

test('review, edit and saved headings receive focus without first scrolling the page under fixed navigation', async () => {
    const { ui, revise } = fixture();
    const headings = [];
    const pane = { scrollTop: 120 };
    ui.$nextTick = fn => fn();
    ui.$refs = { recordTitle: {
        focus: options => headings.push([ui.phase, options]),
        closest: () => pane,
        scrollIntoView: options => assert.equal(options.block, 'nearest'),
    } };
    await revise();
    assert.equal(ui.phase, 'recordReview');
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordSaved');
    assert.deepEqual(headings.map(([step]) => step), ['recordEdit', 'recordReview', 'recordEdit', 'recordReview', 'recordSaved']);
    for (const [, options] of headings) assert.deepEqual(options, { preventScroll: true });
    assert.equal(pane.scrollTop, 0);
});

test('a record field correction is announced once, while a server error stays visible', async () => {
    const { ui } = fixture();
    await ui.start();
    ui.chooseRecord('customer.create');
    ui.recordForm.name_ar = ui.recordForm.name_en = '';
    await ui.prepareRecord();
    assert.equal(ui.recordProblem, 'name_ar');
    assert.equal(ui.error, 'record_name');
    assert.equal(ui.feedbackError, '');
    ui.clearRecordProblem('name_en');
    ui.error = 'CANNOT_PREPARE';
    assert.equal(ui.feedbackError, 'CANNOT_PREPARE');
});

test('leaving an interrupted edit returns focus only to a still authorized choice', async () => {
    for (const permitted of [true, false]) {
        const { ui, replies, revise } = fixture();
        replies['records/revise'] = Error('UNAVAILABLE');
        await revise();
        const focus = [];
        ui.$nextTick = fn => fn();
        ui.$refs = { composer: { focus: () => focus.push('composer') } };
        const opener = { dataset: { recordAction: 'customer.create' }, focus: () => focus.push('customer.create') };
        ui.$root = { querySelectorAll: () => [opener] };
        if (!permitted) replies['records/capabilities'] = { ...card('capabilities'), actions: [] };
        await ui.leaveRecordEdit();
        assert.equal(ui.phase, 'idle');
        assert.equal(focus.at(-1), permitted ? 'customer.create' : 'composer');
    }
});

function updateFixture(i = 0) {
    const f = fixture();
    f.config.updates = true;
    const answer = (verb, n = i) => structuredClone(updates[verb][n].response);
    f.replies['updates/capabilities'] = answer('capabilities', i < 3 ? 0 : 1);
    f.replies['updates/prepare'] = answer('prepare');
    f.replies['updates/revise'] = answer('revise');
    f.replies['updates/confirm'] = body => ({ ...answer('confirm'), ...event(body) });
    const edit = async verb => {
        const input = updates[verb][i].request;
        if (verb === 'prepare') {
            await f.ui.start();
            f.ui.chooseRecord(input.action);
        } else f.ui.editRecord();
        f.ui.recordForm = structuredClone(input.form);
        await f.ui.prepareRecord();
    };
    return { ...f, answer, edit };
}

test('updates use a separate closed profile and cannot borrow record approvals', async () => {
    for (const [verb, pairs] of Object.entries(updates)) {
        for (const { request, response: card } of pairs) {
            const path = 'updates/' + verb;
            const result = await post(path, request, 'csrf', async url => {
                assert.equal(url, '/api/assistant/v1/' + path);
                return response(card);
            });
            assert.deepEqual(result.card, card);
            assert.equal(result.recordStatus, 'changed');
            await assert.rejects(post('records/' + verb, request, 'csrf', assert.fail), /INVALID_REQUEST/);
            await assert.rejects(post(path, { ...request, record_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
        }
    }
    const { request } = updates.prepare[1];
    for (const changes of [{}, { phone: null }, { credit_limit: '1' }, { preferred_locale: 'es' }]) {
        await assert.rejects(post('updates/prepare', { ...request, form: { ...request.form, changes } }, 'csrf', assert.fail), /INVALID_REQUEST/);
    }
});

test('each reviewed update can be edited and recovered separately from new record creation during suspension', async () => {
    for (const i of updates.prepare.keys()) {
        const f = updateFixture(i);
        const { config, ui, edit, calls, replies, answer } = f;
        await edit('prepare');
        assert.equal(ui.phase, 'recordReview');
        await edit('revise');
        assert.equal(ui.phase, 'recordReview');
        const { action, review_ref, terms } = ui.recordCard;
        replies['updates/confirm'] = Error('UNAVAILABLE');
        await ui.saveRecord(review_ref);
        assert.equal(ui.phase, 'recordPending');
        const proof = f.proof();
        assert.equal(proof.update_version, 1);
        assert.match(proof.target_digest, /^sha256:[0-9a-f]{64}$/);
        for (const field of ['action_ref', 'action', 'terms', 'record', 'form', 'phone', 'name_en', 'record_version']) assert.ok(!(field in proof));
        assert.ok(!JSON.stringify(proof).includes((terms.source ?? terms.party).id));
        assert.equal(await digest({ action, terms }), proof.review_digest);
        config.enabled = config.records = config.updates = false;
        const restored = f.create();
        await restored.start();
        assert.equal(restored.phase, 'recordPending');
        const receipt = { ...answer('confirm'), ...event(proof) };
        replies['updates/status'] = { ...receipt, record: { ...receipt.record, id: terms.source?.id ?? config.actor } };
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordPending');
        assert.deepEqual(f.proof(), proof);
        replies['updates/status'] = receipt;
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved');
        assert.equal(restored.recordStatus, 'changed');
        assert.equal(calls.filter(x => x.path.endsWith('/confirm')).length, 1);
        assert.equal(f.proof(), null);
    }
});

test('a rehashed edit cannot substitute a party or amend an unrequested field or a quoted amount', async () => {
    for (const i of [0, 1, 2]) {
        const { ui, edit, replies } = updateFixture(i);
        await edit('prepare');
        assert.equal(ui.phase, 'recordReview');
        const revised = replies['updates/revise'];
        const { terms, action } = revised;
        if (i === 0) terms.lines[0].quantity = '3';
        if (i === 1) terms.after.preferred_locale = 'en';
        if (i === 2) terms.party.id = sale.enabled.actor.id;
        revised.review_digest = await digest({ action, terms });
        await edit('revise');
        assert.equal(ui.phase, 'recordInterrupted');
        assert.equal(ui.recordCard, null);
    }
});

test('unavailable updates leave established record creation available', async () => {
    const f = updateFixture();
    f.replies['updates/capabilities'] = Error('NOT_FOUND');
    await f.ui.start();
    assert.deepEqual(f.ui.recordActions, card('capabilities').actions);
    f.ui.chooseRecord('quotation.convert');
    assert.equal(f.ui.phase, 'idle');
    f.ui.chooseRecord('quotation.draft');
    assert.equal(f.ui.phase, 'recordEdit');
});

test('shop time keeps expiry seconds and applies language and shop offset instead of the device zone', () => {
    const { config, create } = fixture();
    const instant = '2026-12-29T23:05:04Z';
    config.timezone = 'Asia/Amman';
    for (const locale of ['en', 'ar']) {
        config.locale = locale;
        const ui = create();
        const label = ui.shopTime(instant);
        assert.match(label, /30/);
        assert.match(label, /02:05:04/);
        assert.match(label, locale === 'ar' ? /[\u0600-\u06ff]/u : /Dec/);
        assert.equal(ui.shopTime(undefined), '');
    }
    config.timezone = 'Invalid/Zone';
    config.locale = 'en';
    assert.match(create().shopTime(instant), /23:05:04.*UTC/);
});

test('terminal feedback scrolls the mounted result clear of the bottom bar after the review disappears', () => {
    for (const phase of ['cancelled', 'committed']) {
        const { ui } = fixture();
        const visits = [];
        let frame;
        const target = { isConnected: true, focus: options => visits.push(options), scrollIntoView: options => visits.push(options) };
        const doc = { defaultView: { requestAnimationFrame: callback => { frame = callback; } } };
        let live;
        ui.$el = { ownerDocument: doc, querySelector: selector => selector === '.aw-feedback' && live };
        ui.init();
        ui.$nextTick = callback => callback();
        ui.phase = phase;
        ui.focusResult();
        assert.deepEqual(visits, []);
        live = target;
        frame();
        assert.deepEqual(visits, [{ preventScroll: true }, { block: 'center', behavior: 'instant' }]);
        ui.focusResult();
        ui.invalidate();
        frame();
        assert.equal(visits.length, 2);
    }
});

test('record focus stays in the mounted workspace after form and review controls are removed', async () => {
    const { ui, revise } = fixture();
    const visits = [];
    const element = name => ({ isConnected: true, closest() {}, scrollIntoView() {},
        focus: () => visits.push(name === 'heading' ? ui.phase : name) });
    const input = element('invalid');
    const fields = { querySelector: () => input };
    ui.$el = { querySelector: selector => ({
        '.aw-records h2': element('heading'),
        '.aw-record-form': fields,
        '.aw-feedback': element('error'),
    })[selector] };
    ui.init();
    // Alpine resolves magic properties from the event source. Once x-if or
    // x-for has removed it, a fresh lookup no longer reaches the parent.
    ui.$nextTick = callback => {
        ui.$root = undefined;
        ui.$refs = {};
        callback();
    };
    await revise();
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.deepEqual(visits, ['recordEdit', 'recordReview', 'recordEdit', 'recordReview', 'recordSaved']);

    ui.phase = 'recordEdit';
    ui.recordProblem = 'name_ar';
    ui.focusRecordField();
    ui.focusResult();
    assert.deepEqual(visits.slice(-2), ['invalid', 'error']);
});

test('removing the last draft line focuses the remaining product even when its button detached', () => {
    const { ui } = fixture();
    const focused = [];
    const form = { querySelectorAll: selector => {
        assert.equal(selector, '.aw-row');
        return ui.recordForm.lines.map((_, i) => ({ querySelector: () => ({ focus: () => focused.push(i) }) }));
    } };
    ui.$el = { querySelector: selector => selector === '.aw-record-form' ? form : null };
    ui.init();
    ui.phase = 'recordEdit';
    ui.recordAction = 'purchase.draft';
    ui.recordForm = { lines: [{}] };
    ui.$nextTick = callback => {
        ui.$root = undefined;
        ui.$refs = {};
        callback();
    };
    ui.changeRecordLine();
    ui.changeRecordLine(1);
    assert.deepEqual(focused, [1, 0]);
});

test('focus resolves the current record heading when the old template has detached', async () => {
    const { ui } = fixture();
    await ui.start();
    const focus = [];
    const current = { isConnected: true, closest: () => null, scrollIntoView() {}, focus: () => focus.push('current') };
    ui.$nextTick = fn => fn();
    ui.$refs = { recordTitle: { isConnected: false, focus: () => focus.push('retired') } };
    ui.$root = { querySelector: () => current };
    ui.chooseRecord('customer.create');
    assert.deepEqual(focus, ['current']);
});

for (const action of ['sale.draft', 'quotation.draft']) {
    test(action + ' customer replacement clears every override before a fresh review', async () => {
        const index = examples.prepare.findIndex(({ request }) => request.action === action);
        const { ui, calls } = fixture(index);
        await ui.start();
        ui.chooseRecord(action);
        ui.recordForm = structuredClone(examples.prepare[index].request.form);
        const line = ui.recordForm.lines[0];
        line.unit_price = '0.00';
        ui.recordForm.lines.push({ ...line, unit_price: '21.25' });
        ui.recordForm.customer = 'New buyer';
        ui.customerChanged();
        assert.deepEqual(ui.recordForm.lines.map(row => row.unit_price), ['', '']);
        assert.ok(ui.buyerPricesCleared);
        assert.equal(ui.phase, 'recordEdit');
        assert.ok(!calls.some(c => c.path === 'records/confirm'));
        await ui.prepareRecord();
        assert.equal(calls.at(-1).body.form.customer, 'New buyer');
        assert.deepEqual(calls.at(-1).body.form.lines.map(row => row.unit_price), [null, null]);
    });
}
