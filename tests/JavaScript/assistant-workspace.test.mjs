import assert from 'node:assert/strict';
import test from 'node:test';
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import other from '../../contracts/assistant/v1/examples/other.json' with { type: 'json' };
import workflows from '../../contracts/assistant/workflows/v1/examples.json' with { type: 'json' };
import negative from '../../contracts/assistant/v1/fixtures/negative.json' with { type: 'json' };
import { post, parseWire } from '../../resources/js/assistant/protocol.js';

const now = '2026-12-29T08:02:06Z';

function response(body, status = 200, headers = {}) {
    return new Response(typeof body === 'string' ? body : JSON.stringify(body), {
        status, headers: { 'Content-Type': 'application/json', 'Cache-Control': 'private, no-store',
            'X-Assistant-Time': now, 'X-Assistant-Started-At': started, ...headers },
    });
}

test('uses web session with CSRF and a closed capability response', async () => {
    const result = await post('capabilities', sale.capabilities, 'csrf', async (path, options) => {
        assert.equal(path, '/api/assistant/v1/capabilities');
        assert.equal(options.method, 'POST');
        assert.equal(options.mode, 'same-origin');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.cache, 'no-store');
        assert.equal(options.redirect, 'error');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
        assert.equal(options.headers.Accept, 'application/json');
        assert.deepEqual(JSON.parse(options.body), sale.capabilities);
        return response(sale.enabled);
    });
    assert.deepEqual(result, { card: sale.enabled, started, time: now });
    for (const unexpected of [other.balance, { ...sale.enabled, html: '<button>Approve</button>' },
        { ...sale.enabled, actions: ['transfer'] }, { ...sale.enabled, card_version: 2 }]) {
        await assert.rejects(post('capabilities', sale.capabilities, 'csrf', async () => response(unexpected)));
    }
});

test('rejects ambiguous JSON before parsing responses and requires no-store and a server timestamp', async () => {
    for (const { name, wire } of negative.raw) assert.throws(() => parseWire(wire), name);
    for (const headers of [{ 'Cache-Control': 'public' }, { 'X-Assistant-Time': 'invalid' }, { 'Content-Type': 'text/html' }]) {
        await assert.rejects(post('capabilities', sale.capabilities, 'csrf', async () => response(sale.enabled, 200, headers)));
    }
});

import inconsistent from '../../contracts/assistant/v1/fixtures/inconsistent.json' with { type: 'json' };
import { digest, valid } from '../../resources/js/assistant/protocol.js';
import { checkCard, decimalInput, confirmation, references } from '../../resources/js/assistant/sale.js';

const scope = { company: sale.enabled.company.id, actor: sale.enabled.actor.id };
const actions = sale.enabled.actions;
function mutated(value, { field, value: replacement }) {
    const result = structuredClone(value);
    const keys = field.split('.');
    const key = keys.pop();
    keys.reduce((target, key) => target[key], result)[key] = replacement;
    return result;
}

test('rejects every malformed message in the pinned schema corpus', () => {
    const schemas = { confirm: 'ConfirmRequest', turn: 'TurnRequest', edit: 'ReviseRequest', media_turn: 'TurnRequest',
        prepare: 'PrepareMediaRequest', cancel: 'CancelRequest', lookup: 'StatusRequest', prior: 'Review', receipt: 'Receipt',
        pending: 'Status', unknown: 'Status', absent: 'ProvenAbsence', denied: 'Error403', stale: 'Error409',
        balance: 'Answer', permit: 'MediaPermit' };
    for (const entry of negative.changes) {
        const value = sale[entry.example] ?? other[entry.example];
        assert.equal(valid(value, schemas[entry.example]), true, entry.example);
        assert.equal(valid(mutated(value, entry), schemas[entry.example]), false, entry.field);
    }
});

test('binds an explicit prior price choice to the exact reviewed sale and original identity', async () => {
    assert.equal(await digest(sale.prior.terms), sale.prior.review_digest);
    await checkCard(sale.prior, scope, actions);
    await checkCard(sale.revised, scope, actions, sale.prior, sale.edit.change);
    const ids = [sale.confirm.request_key, sale.confirm.client_event_id];
    assert.deepEqual(await confirmation(sale.revised, () => ids.shift()), sale.confirm);
    for (const entry of inconsistent.filter(row => ['prior', 'revised', 'both_reviews'].includes(row.example))) {
        const initial = entry.example === 'prior';
        const card = mutated(initial ? sale.prior : sale.revised, entry);
        card.review_digest = await digest(card.terms);
        await assert.rejects(checkCard(card, scope, actions, initial ? null : sale.prior, sale.edit.change), entry.field);
    }
    await assert.rejects(checkCard(sale.prior, { ...scope, actor: scope.company }, actions));
    await assert.rejects(checkCard(sale.prior, scope, ['record.balance']));
    await assert.rejects(checkCard(other.balance, scope, ['sale.cash.partial']));
    await assert.rejects(checkCard({ ...sale.prior, review_digest: sale.revised.review_digest }, scope, actions));
});

test('accepts both Arabic digit sets and exact decimal edits without rounding', () => {
    assert.equal(decimalInput('١٢٫٥', 'unit_price'), '12.50');
    assert.equal(decimalInput('۱۲٫۰۰۰۰۰۱', 'quantity'), '12.000001');
    assert.equal(decimalInput('99999999999999.98', 'cash_received'), '99999999999999.98');
    assert.equal(decimalInput('٠', 'unit_price'), '0.00');
    for (const value of ['1.001', '-2', '2e3', '١٬٠٠٠', '1,000', '']) {
        assert.throws(() => decimalInput(value, 'unit_price'));
    }
    assert.throws(() => decimalInput('0', 'quantity'));
    for (const field of ['sale_price', 'unit_cost', 'unit_price', 'cash_received']) {
        assert.throws(() => decimalInput('12345678901234.123', field), /amount_error/);
        assert.throws(() => decimalInput('١٢٣٤٥٦٧٨٩٠١٢٣٤٫١٢٣', field), /amount_error/);
    }
    assert.throws(() => decimalInput('12345678901234.1234567', 'quantity'), /quantity_error/);
});

import recovery from '../../contracts/assistant/v1/fixtures/recovery.json' with { type: 'json' };
import { evidence, observe, recoveryStore, lookup } from '../../resources/js/assistant/recovery.js';

const dispatch = '2026-12-29T08:01:59Z';
const started = '2026-12-29T08:02:03Z';

test('payment status is optional and separate from a validated sale receipt', async () => {
    const read = (card, status) => post('status', sale.lookup, 'csrf', async () =>
        response(card, 200, status ? { 'X-Assistant-Document-Status': status } : {}));
    const original = { card: sale.receipt, started, time: now };
    assert.deepEqual(await read(sale.receipt), original);
    for (const documentStatus of ['posted', 'reversed']) {
        assert.deepEqual(await read(sale.receipt, documentStatus), { ...original, documentStatus });
    }
    assert.deepEqual(await read(sale.unknown, 'reversed'), { card: sale.unknown, started, time: now });
    await assert.rejects(read(sale.receipt, 'void'), /UNVERIFIED/);
    await assert.rejects(read({ ...sale.receipt, document_status: 'reversed' }), /UNVERIFIED/);
});

test('checks original receipt, observation window and absence against all pinned outcomes', () => {
    const saved = evidence(sale.confirm, sale.revised, dispatch);
    assert.deepEqual(lookup(saved, () => sale.lookup.lookup_id), sale.lookup);
    for (const row of recovery) {
        const body = row.field ? mutated(sale[row.body], row) : sale[row.body];
        const result = observe(saved, body, {
            authorized: ![row.authorized, row.scope_current, row.binding_current].includes(false),
            status: row.http ?? 200,
            requested: row.requested_at ?? started, time: row.now ?? now,
            active: row.current_lookup === false ? 'older' : sale.lookup.lookup_id,
            request: sale.lookup,
            terminal: row.previous_terminal,
            mayApprove: ![row.enabled, row.can_commit, row.review_current].includes(false),
            retained: row.request_retained !== false,
        });
        assert.equal(result, row.outcome, row.name);
    }
});

function browserStorage() {
    const data = new Map();
    const browser = { get length() { return data.size; }, key: i => [...data.keys()][i],
        getItem: key => data.get(key), setItem: (key, value) => data.set(key, value), removeItem: key => data.delete(key) };
    return { data, browser };
}

test('only encrypted scoped recovery evidence survives a restart, never the approval or text', async () => {
    const { data, browser } = browserStorage();
    const key = btoa('a'.repeat(32));
    const saved = evidence(sale.confirm, sale.revised, dispatch);
    assert.equal(Object.hasOwn(saved, 'action_ref'), false);
    assert.equal(Object.hasOwn(saved, 'terms'), false);
    await recoveryStore(key, browser).save(saved);
    assert.deepEqual(await recoveryStore(key, browser).read(), saved);
    assert.equal(await recoveryStore(btoa('b'.repeat(32)), browser).read(), null);
    for (const secret of [sale.confirm.operation_ref, sale.confirm.action_ref, sale.confirm.payload_digest,
        sale.revised.terms.customer.label, sale.revised.terms.total, key]) {
        assert.equal(JSON.stringify([...data]).includes(secret), false);
    }
    await recoveryStore(key, browser).forget(saved);
    assert.equal(data.size, 0);
});

import { workspace } from '../../resources/js/assistant/workspace.js';

function harness(steps, overrides = {}, storage) {
    const calls = [];
    let retained = null;
    const store = storage ?? {
        async save(item) { retained = item; },
        async read() { return retained; },
        async forget() { retained = null; },
    };
    function create(options = {}) {
        return workspace({ ...scope, enabled: true, canChangePrice: true, ...overrides, ...options }, {
            store, send: async (action, body) => {
                calls.push({ action, body });
                const step = steps.shift();
                if (!step) throw Error('unexpected request');
                if (step instanceof Error) throw step;
                const card = typeof step === 'function' ? await step(body) : step;
                if (card instanceof Response) return post(action, body, 'csrf', async () => card);
                return { card, started: now, time: now };
            },
            // A new workspace always uses an authenticated clock, even after a restart.
            elapsed: () => 0,
        });
    }
    return { create, calls, store };
}
const resultFor = body => ({
    ...sale.receipt,
    request_key: body.request_key, client_event_id: body.client_event_id, payload_digest: body.payload_digest,
    posted_at: now,
});
const absenceFor = body => ({
    ...sale.absent, ...body, checked_at: now,
});
const reversedPayment = card => response(card, 200, { 'X-Assistant-Started-At': now, 'X-Assistant-Document-Status': 'reversed' });

test('text cannot approve, revising supersedes the old button, double tap dispatches once', async () => {
    const { create, calls, store } = harness([sale.enabled, sale.prior, sale.revised, resultFor]);
    const ui = create({ context: { ref: other.balance_request.context_ref } });
    await ui.start();
    ui.message = 'نعم approve';
    await ui.sendMessage();
    assert.equal(calls.at(-1).body.context_ref, other.balance_request.context_ref);
    assert.equal(ui.phase, 'review');
    ui.message = 'نعم';
    await ui.sendMessage();
    assert.equal(calls.length, 2);
    const old = ui.card;
    await ui.revise(sale.edit.change);
    assert.equal(ui.card.terms.due, '68.00');
    await ui.approve(old.review_ref);
    assert.equal(calls.length, 3);
    await Promise.all([ui.approve(ui.card.review_ref), ui.approve(ui.card.review_ref)]);
    assert.deepEqual(calls.map(call => call.action), ['capabilities', 'turn', 'revise', 'confirm']);
    assert.equal(ui.phase, 'committed');
    assert.equal(ui.card.invoice_number, sale.receipt.invoice_number);
    assert.equal(await store.read(), null);
    assert.equal(calls.at(-1).body.action_ref, sale.confirm.action_ref);
});

test('loss preserves original identity, 404 and stale status cannot authorize retry, only fresh absence can', async () => {
    const { create, calls } = harness([sale.enabled, sale.prior, sale.revised, Error('lost'), Error('NOT_FOUND'),
        body => ({ ...absenceFor(body), checked_at: dispatch }), absenceFor, sale.enabled, body => reversedPayment(resultFor(body))]);
    const ui = create();
    await ui.start();
    ui.message = 'partial sale';
    await ui.sendMessage();
    await ui.revise(sale.edit.change);
    await ui.approve(ui.card.review_ref);
    assert.equal(ui.phase, 'pending');
    const original = calls.at(-1).body;
    for (let i = 0; i < 2; i++) {
        await ui.checkStatus();
        await ui.approve(sale.revised.review_ref);
        assert.equal(ui.phase, 'pending');
    }
    await ui.checkStatus();
    assert.equal(ui.phase, 'retry');
    assert.equal(new Set(calls.filter(call => call.action === 'status').map(call => call.body.lookup_id)).size, 3);
    await ui.approve(sale.revised.review_ref);
    assert.deepEqual(calls.at(-1).body, original);
    assert.equal(ui.phase, 'committed');
    assert.equal(ui.paymentReversed, true);
    assert.deepEqual(ui.card, resultFor(original));
    assert.equal(ui.ready, false);
});

test('a reversed payment is shown only with a matching recovered receipt and clears on a new conversation', async () => {
    const { create, calls, store } = harness([
        reversedPayment({ ...sale.receipt, due: '69.00' }), reversedPayment(sale.receipt), sale.enabled,
    ]);
    await store.save(evidence(sale.confirm, sale.revised, dispatch));
    const ui = create();
    await ui.start();
    await ui.checkStatus();
    assert.equal(ui.phase, 'pending');
    assert.equal(ui.documentStatus, null);
    assert.equal(ui.card, null);
    await ui.checkStatus();
    assert.equal(ui.phase, 'committed');
    assert.equal(ui.documentStatus, 'reversed');
    assert.equal(ui.paymentReversed, true);
    assert.deepEqual(ui.card, sale.receipt);
    assert.equal(await store.read(), null);
    await ui.approve(sale.revised.review_ref);
    await ui.newConversation();
    assert.deepEqual(calls.map(call => call.action), ['status', 'status', 'capabilities']);
    assert.equal(ui.phase, 'idle');
    assert.equal(ui.documentStatus, null);
    assert.equal(ui.paymentReversed, false);
});

test('cancellation after a concurrent sale shows the original receipt and the later payment reversal', async () => {
    const { create } = harness([sale.enabled, sale.prior, sale.revised, reversedPayment(sale.receipt)]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    await ui.revise(sale.edit.change);
    await ui.cancel();
    assert.equal(ui.phase, 'committed');
    assert.deepEqual(ui.card, sale.receipt);
    assert.equal(ui.paymentReversed, true);
    ui.invalidate();
    assert.equal(ui.documentStatus, null);
    assert.equal(ui.paymentReversed, false);
});

test('after restart a stopped service still permits original status, without dispatching a new command', async () => {
    const { create, calls } = harness([sale.enabled, sale.prior, sale.revised, Error('lost'), resultFor]);
    const before = create();
    await before.start();
    before.message = 'sale';
    await before.sendMessage();
    await before.revise(sale.edit.change);
    await before.approve(before.card.review_ref);
    const after = create({ enabled: false });
    await after.start();
    assert.equal(after.phase, 'pending');
    assert.equal(after.card, null);
    await after.checkStatus();
    assert.equal(after.phase, 'committed');
    assert.deepEqual(calls.map(call => call.action), ['capabilities', 'turn', 'revise', 'confirm', 'status']);
});

test('two tabs lose replies, sign in during a stop, check the second sale and return to the first', async () => {
    const { browser, data } = browserStorage();
    const key = btoa('a'.repeat(32));
    const foreign = recoveryStore(btoa('b'.repeat(32)), browser);
    const unrelated = evidence(sale.confirm, sale.revised, dispatch);
    await foreign.save(unrelated);
    const second = { ...sale.prior, operation_ref: crypto.randomUUID(), review_ref: crypto.randomUUID(),
        action_ref: sale.revised.action_ref };
    const original = harness([sale.enabled, sale.enabled, sale.prior, second, Error('lost'), Error('lost')],
        {}, recoveryStore(key, browser));
    const tabs = [original.create(), original.create()];
    for (const tab of tabs) await tab.start();
    for (const tab of tabs) {
        tab.message = 'private sale';
        await tab.sendMessage();
    }
    await Promise.all(tabs.map(tab => tab.approve(tab.card.review_ref)));
    for (const tab of tabs) {
        assert.equal(tab.phase, 'pending');
        tab.invalidate();
    }
    const entries = [...data];
    assert.equal(entries.length, 3);
    const store = recoveryStore(key, browser);
    const first = await store.read();
    const otherCommand = original.calls.find(({ action, body }) =>
        action === 'confirm' && body.client_event_id !== first.client_event_id).body;
    const receipt = { ...resultFor(otherCommand), operation_ref: otherCommand.operation_ref,
        review_digest: otherCommand.review_digest, total: sale.prior.terms.total, due: sale.prior.terms.due };
    const absent = body => ({ ...absenceFor(body), ...references(first), review_digest: first.review_digest,
        expires_at: first.expires_at });
    const { create, calls } = harness([absent, reversedPayment(receipt), absent], { enabled: false }, store);
    const ui = create();
    let reads = 0;
    browser.getItem = name => { reads++; return data.get(name); };
    await ui.start();
    assert.equal(reads, 1);
    assert.equal(calls.length, 0);
    assert.equal(ui.attemptCount, 2);
    assert.equal(ui.attemptPosition, 1);
    await ui.checkStatus();
    assert.equal(ui.phase, 'pending');
    assert.equal(ui.canCancel, false);
    await ui.cancel();
    await ui.moveAttempt(-1);
    assert.equal(ui.attemptPosition, 1);
    await Promise.all([ui.moveAttempt(1), ui.moveAttempt(1)]);
    assert.equal(reads, 2);
    assert.equal(ui.attemptPosition, 2);
    assert.equal(ui.phase, 'pending');
    assert.equal(ui.card, null);
    assert.deepEqual(ui.lines, []);
    assert.doesNotMatch(JSON.stringify(ui), /private sale|operation_ref|action_ref|review_digest|172\.00/);
    assert.deepEqual([...data], entries);
    assert.deepEqual(calls.map(call => call.action), ['status']);
    await ui.checkStatus();
    assert.equal(ui.phase, 'committed', ui.error);
    assert.equal(ui.paymentReversed, true);
    assert.deepEqual(ui.card, receipt);
    assert.equal(ui.attemptCount, 1);
    assert.equal(data.size, 2);
    assert.deepEqual(await store.read(), first);
    assert.deepEqual(await foreign.read(), unrelated);
    await ui.newConversation();
    assert.equal(ui.phase, 'pending');
    assert.equal(ui.attemptPosition, 1);
    assert.equal(ui.card, null);
    assert.equal(ui.paymentReversed, false);
    await ui.checkStatus();
    assert.deepEqual(calls.map(call => call.action), ['status', 'status', 'status']);
    assert.deepEqual(calls.map(({ body }) => body.client_event_id),
        [first.client_event_id, otherCommand.client_event_id, first.client_event_id]);
    assert.notEqual(calls[0].body.lookup_id, calls[2].body.lookup_id);
    assert.deepEqual(await store.read(), first);
});

test('switching after an active lookup failure hides the last proposal and routes only the selected attempt', async () => {
    const { browser } = browserStorage();
    const store = recoveryStore(btoa('a'.repeat(32)), browser);
    const saleProof = evidence(sale.confirm, sale.revised, dispatch);
    const work = workflows.confirm[0];
    await store.save(saleProof);
    await store.save(evidence(work.request, workflows.revise[0].response, dispatch));
    const towardWork = (await store.read()).workflow_version ? -1 : 1;
    const { create, calls } = harness([absenceFor, sale.enabled, Error('lost'), response(work.response),
        response(sale.denied, 403)], { workflows: true }, store);
    const ui = create();
    await ui.start();
    if (towardWork === -1) await ui.moveAttempt(1);
    assert.equal(ui.absentSale, null);
    await ui.checkStatus();
    assert.equal(ui.absentSale.total, saleProof.total);
    assert.equal(ui.canCancel, true);
    await ui.moveAttempt(towardWork);
    assert.equal(ui.absentSale, null);
    assert.equal(ui.workAction, '');
    assert.equal(ui.useTransactionLabels, true);
    assert.deepEqual(ui.actions, []);
    await ui.checkStatus();
    assert.equal(ui.error, 'UNAVAILABLE');
    await ui.moveAttempt(-towardWork);
    assert.equal(ui.error, '');
    assert.equal(ui.canCancel, false);
    assert.equal(ui.absentSale, null);
    await ui.cancel();
    await ui.moveAttempt(towardWork);
    await ui.checkStatus();
    assert.equal(ui.phase, 'committed', ui.error);
    assert.equal(ui.workAction, work.response.action);
    assert.deepEqual(ui.card, work.response);
    await ui.newConversation();
    await ui.checkStatus();
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.attemptCount, 0);
    assert.equal(ui.card, null);
    assert.equal(ui.absentSale, null);
    assert.deepEqual(await store.read(), saleProof);
    assert.deepEqual(calls.map(call => call.action), ['status', 'capabilities', 'workflows/status', 'workflows/status', 'status']);
});

test('expired sale cannot refresh after sign-in and can cancel only its exact proposal', async () => {
    for (const failure of [response(sale.stale, 409), response({ ...sale.stale, code: 'CANNOT_PREPARE' }, 422)]) {
        const { browser, data } = browserStorage();
        const store = recoveryStore(btoa('a'.repeat(32)), browser);
        const expired = evidence(sale.confirm, { ...sale.revised, expires_at: now }, dispatch);
        const otherReview = { ...sale.prior, operation_ref: crypto.randomUUID() };
        const untouched = evidence(await confirmation(otherReview), otherReview, dispatch);
        await store.save(expired);
        await store.save(untouched);
        const { create, calls } = harness([body => ({ ...absenceFor(body), expires_at: expired.expires_at }),
            sale.enabled, failure, response(sale.cancelled)], {}, store);
        const ui = create();
        await ui.start();
        if ((await store.read()).client_event_id !== expired.client_event_id) await ui.moveAttempt(1);
        await ui.cancel();
        assert.equal(calls.length, 0);
        await ui.checkStatus();
        assert.equal(ui.phase, 'refresh');
        assert.equal(ui.card, null);
        assert.equal(ui.canCancel, true);
        await ui.revise({ kind: 'refresh' });
        assert.equal(ui.error, failure.status === 409 ? 'STALE_REVIEW' : 'CANNOT_PREPARE');
        assert.equal(ui.canCancel, true);
        assert.equal(ui.ready, false);
        assert.equal(data.size, 2);
        await ui.approve(expired.review_ref);
        await Promise.all([ui.cancel(), ui.cancel(), ui.moveAttempt(1)]);
        assert.equal(ui.phase, 'cancelled', ui.error);
        assert.equal(ui.card, null);
        assert.equal(data.size, 1);
        assert.deepEqual(await store.read(), untouched);
        assert.deepEqual(calls.map(call => call.action), ['status', 'capabilities', 'revise', 'cancel']);
        const request = calls.at(-1).body;
        assert.notEqual(request.request_key, expired.request_key);
        assert.deepEqual(request, { protocol_version: 1, request_key: request.request_key, ...references(expired) });
    }
});

test('a late winning sale on recovered cancellation must match the whole original decision', async () => {
    const proof = evidence(sale.confirm, sale.revised, dispatch);
    for (const change of [{ request_key: crypto.randomUUID() }, { client_event_id: crypto.randomUUID() },
        { payload_digest: sale.stale_confirm.payload_digest }, { review_digest: sale.prior.review_digest },
        { company_id: scope.actor }, { operation_ref: crypto.randomUUID() }, { due: '68.01' },
        { posted_at: '2026-12-29T08:01:58Z' }, { posted_at: '2026-12-29T08:02:07Z' }, {}]) {
        const { create, calls, store } = harness([absenceFor, sale.enabled, reversedPayment({ ...sale.receipt, ...change })]);
        await store.save(proof);
        const ui = create();
        await ui.start();
        await ui.checkStatus();
        await ui.cancel();
        assert.deepEqual(calls.map(call => call.action), ['status', 'capabilities', 'cancel']);
        const match = !Object.keys(change).length;
        assert.equal(ui.phase, match ? 'committed' : 'pending', JSON.stringify(change));
        assert.equal(ui.ready, false);
        assert.equal(ui.paymentReversed, match);
        assert.deepEqual(ui.card, match ? sale.receipt : null);
        assert.deepEqual(await store.read(), match ? null : proof);
    }
});

test('lost refresh or cancellation and a stale reply keep evidence until a new lookup', async () => {
    const proof = evidence(sale.confirm, sale.revised, dispatch);
    for (const failure of [Error('lost'), response(sale.stale, 409),
        response({ ...sale.cancelled, review_ref: sale.prior.review_ref })]) {
        const { create, calls, store } = harness([absenceFor, sale.enabled, Error('lost'), absenceFor, sale.enabled, failure]);
        await store.save(proof);
        const ui = create();
        await ui.start();
        await ui.checkStatus();
        await ui.revise({ kind: 'refresh' });
        await ui.cancel();
        assert.equal(ui.phase, 'pending');
        assert.equal(calls.length, 3);
        await ui.checkStatus();
        await ui.cancel();
        assert.equal(ui.phase, 'pending');
        assert.equal(ui.canCancel, false);
        assert.equal(ui.ready, false);
        assert.deepEqual(await store.read(), proof);
        assert.deepEqual(calls.map(call => call.action), ['status', 'capabilities', 'revise', 'status', 'capabilities', 'cancel']);
    }
});

test('manual retry can be cancelled, but a reply after invalidation cannot show a receipt or erase evidence', async () => {
    let resolve;
    const late = new Promise(done => { resolve = done; });
    const { create, calls, store } = harness([sale.enabled, sale.prior, sale.revised, Error('lost'),
        absenceFor, sale.enabled, () => late]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    await ui.revise(sale.edit.change);
    await ui.approve(ui.card.review_ref);
    const pending = await store.read();
    await ui.checkStatus();
    assert.equal(ui.phase, 'retry');
    assert.equal(ui.canCancel, true);
    const cancelling = ui.cancel();
    assert.equal(ui.busy, 'cancel');
    await ui.approve(sale.revised.review_ref);
    ui.invalidate();
    resolve(reversedPayment(resultFor(pending)));
    await cancelling;
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.attemptCount, 0);
    assert.equal(ui.card, null);
    assert.equal(ui.paymentReversed, false);
    assert.deepEqual(await store.read(), pending);
    assert.equal(calls.filter(call => call.action === 'confirm').length, 1);
});

import { readFileSync } from 'node:fs';
const source = name => readFileSync(new URL('../../' + name, import.meta.url), 'utf8');

test('ordinary disabled pages preserve the legacy entry and load no workspace assets', () => {
    const layout = source('resources/views/layouts/app.blade.php');
    assert.match(layout, /config\('assistant_platform\.enabled', false\) === true/);
    assert.match(layout, /@if\s*\(\$assistantWorkspace\)\s*@vite\(['"]resources\/js\/assistant\/workspace.js/);
    assert.match(layout, /@elseif\s*\(!\s*\$assistantRollout\)[\s\S]*<livewire:ai.assistant-entry/);
    assert.doesNotMatch(source('resources/js/app.js'), /assistant\/workspace/);
    assert.match(layout, /route\('assistant.workspace'\)/);
    const operator = source('resources/views/layouts/platform.blade.php');
    assert.match(operator, /in_array\('assistant.manage', \$platformPermissions, true\)/);
    assert.equal(operator.match(/route\('platform.assistant.index'\)/g).length, 2);
});

test('one responsive renderer keeps message submission separate from the deliberate approval button', () => {
    const view = source('resources/views/assistant/entry.blade.php');
    const renderer = source('resources/views/assistant/conversation.blade.php');
    const review = source('resources/views/assistant/review.blade.php');
    assert.match(view, /x-dialog-shell/);
    assert.match(view, /assistantWorkspace/);
    assert.match(renderer, /@submit.prevent="sendMessage\(\)"/);
    assert.match(renderer, /isComposing/);
    assert.doesNotMatch(renderer + review, /x-html|wire:submit|@submit[^>]*approve/);
    assert.match(review, /:key="reviewRef"/);
    assert.match(review, /type="button"[^>]*@click="approve\(reviewRef\)"/);
    assert.match(review, /@keydown.enter.prevent/);
    assert.match(review, /<bdi dir="ltr"/);
    assert.match(review, /@can\('money.receipt.view'\)/);
    assert.match(review, /@can\('sales.invoice.view'\)/);
    assert.match(renderer, /:aria-describedby="paymentReversed \? 'aw-payment-reversed' : null"/);
    assert.match(review, /id="aw-payment-reversed" x-show="paymentReversed".*assistant_workspace\.payment_reversed/);
});

test('recovery navigation has localized keyboard controls, a live position and a route back during a stop', () => {
    const view = source('resources/views/assistant/conversation.blade.php');
    const css = source('resources/css/assistant-workspace.css');
    const feedback = view.slice(view.indexOf('x-ref="result"'), view.indexOf('class="aw-recovery"'));
    assert.match(feedback, /role="status" aria-live="polite" aria-atomic="true"/);
    assert.match(feedback, /<bdi dir="ltr" x-text="attemptPosition"/);
    assert.match(feedback, /<bdi dir="ltr" x-text="attemptCount"/);
    for (const direction of [-1, 1]) {
        const button = view.match(/<[^>]+@click="moveAttempt\(-?1\)"[^>]*>/g)
            ?.find(tag => tag.includes(`moveAttempt(${direction})`));
        assert.match(button, /type="button"/);
        assert.match(button, /disabled="!!busy/);
    }
    assert.match(view, /x-show="terminal && attemptCount"[^>]*@click="newConversation\(\)"/);
    assert.match(view, /x-show="!workAction && canCancel && !canReview[^"]*"[^>]*@click="cancel\(\)"/);
    assert.match(css, /\.aw-work :is\(button, a\)[^{]*\{[^}]*min-inline-size: 44px;[^}]*min-block-size: 44px;/);
    assert.match(css, /\.aw-root :is\(button, a, \[tabindex\]\):focus-visible/);
    for (const locale of ['ar', 'en']) {
        const labels = source(`resources/lang/${locale}/assistant_workspace.php`);
        for (const key of ['attempt', 'of', 'attempted_at', 'previous_attempt', 'next_attempt', 'back_to_pending', 'cancel_proposal']) {
            assert.ok(view.includes(`assistant_workspace.${key}'`));
            const text = labels.match(new RegExp(`'${key}' => '([^']+)'`))?.[1];
            assert.match(text, locale === 'ar' ? /[\u0600-\u06ff]/ : /[A-Za-z]/);
        }
    }
});

import { transfer } from '../../resources/js/assistant/protocol.js';
import { mediaInput } from '../../resources/js/assistant/media.js';

test('private transfer only sends the prepared bytes with bound headers and verifies scoped response', async () => {
    const file = new Blob(['abc'], { type: 'image/jpeg' });
    const permit = { ...other.permit, byte_limit: 3, expires_at: '2026-12-29T08:03:00Z' };
    const reply = { protocol_version: 1, operation_ref: permit.operation_ref,
        media_ref: other.media_turn.input.media_ref, expires_at: permit.expires_at };
    const result = await transfer(file, permit, 'csrf', async (path, options) => {
        assert.equal(path, '/api/assistant/v1/media/transfer');
        assert.equal(options.mode, 'same-origin');
        assert.equal(options.body, file);
        assert.equal(options.headers['Content-Type'], 'image/jpeg');
        assert.equal(options.headers['X-Assistant-Operation'], permit.operation_ref);
        assert.equal(options.headers['X-Assistant-Upload'], permit.upload_ref);
        assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
        return response(reply);
    });
    assert.deepEqual(result, other.media_turn.input);
    for (const changes of [{ operation_ref: sale.lookup.lookup_id }, { media_ref: 'bad' }, { url: '/foo' }, { expires_at: now }]) {
        await assert.rejects(transfer(file, permit, 'csrf', async () => response({ ...reply, ...changes })));
    }
    await assert.rejects(transfer(file, { ...permit, byte_limit: 2 }, 'csrf', async () => response(reply)));
});

// Minimal headers for the pre-decode guard. Pixel decoding is injected below.
function camera(width, height, bytes = 0) {
    return new Blob([Uint8Array.of(255, 216, 255, 225, 0, 4, 0, 0, 255, 192, 0, 8, 8,
        height >> 8, height, width >> 8, width, 1, 255, 218, 0, 2), new Uint8Array(bytes)], { type: 'image/jpeg' });
}

function cameraInput(width, height, encode) {
    const draws = [];
    const canvas = {
        getContext: () => ({ fillRect() {}, drawImage: () => draws.push([canvas.width, canvas.height]) }),
        toBlob: encode,
    };
    const media = mediaInput({
        browser: { document: { createElement: () => canvas } },
        image: async (_, options) => {
            assert.equal(options.imageOrientation, 'from-image');
            if (width * height > 8000000 || Math.max(width, height) > 4096) {
                assert.equal(options.resizeQuality, 'high');
                assert.ok(options.resizeWidth * options.resizeHeight <= 8000000);
                return { width: options.resizeWidth, height: options.resizeHeight, close() {} };
            }
            return { width, height, close() {} };
        },
    });
    return { media, draws, canvas };
}

test('media rejects malformed, unsupported and excessive files before decoding', async () => {
    let decoded = false;
    const media = mediaInput({ image: () => { decoded = true; } });
    for (const file of [new Blob(['x'], { type: 'image/svg+xml' }), new Blob([], { type: 'image/png' }),
        new Blob([new Uint8Array(2097153)], { type: 'image/jpeg' })]) {
        await media.select(file);
        assert.equal(media.file, null);
        assert.equal(media.error, 'photo_invalid');
    }
    for (const file of [camera(10001, 50), camera(9000, 6000), camera(100, 100, 16 * 1024 * 1024)]) {
        await media.select(file);
        assert.equal(media.error, 'photo_large');
    }
    assert.equal(decoded, false);
});

test('in-budget PNG stays byte-identical and removal revokes the preview', async () => {
    const good = new Blob([Uint8Array.of(137, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 13,
        73, 72, 68, 82, 0, 0, 4, 176, 0, 0, 3, 132), new Uint8Array(13),
        Uint8Array.of(73, 68, 65, 84, 0, 0, 0, 0)], { type: 'image/png' });
    const { media } = cameraInput(1200, 900, done => done(camera(1200, 900)));
    await media.select(good);
    assert.equal(media.file, good);
    assert.equal(media.prepared, false);
    const url = media.url;
    media.clear();
    assert.equal(media.file, null);
    await assert.rejects(fetch(url));

    const output = camera(1200, 900);
    let trial = 0;
    const dense = cameraInput(1200, 900, done => done(++trial === 1 ? camera(1200, 900, 2097152) : output));
    await dense.media.select(good);
    assert.equal(dense.media.file, output);
    assert.equal(dense.media.prepared, true);
    dense.media.clear();
    await dense.media.select(new Blob([good.slice(0, 37), 'acTL', good.slice(41)], { type: 'image/png' }));
    assert.equal(dense.media.error, 'photo_invalid');
    assert.equal(trial, 2);
});

test('small mirrored JPEGs are sent as upright pixels without unsupported orientation tags', async () => {
    for (const orientation of [2, 4, 5, 7]) {
        const jpeg = camera(640, 480);
        const exif = Uint8Array.of(255, 225, 0, 34, 69, 120, 105, 102, 0, 0, 73, 73, 42, 0, 8, 0, 0, 0,
            1, 0, 18, 1, 3, 0, 1, 0, 0, 0, orientation, 0, 0, 0, 0, 0, 0, 0);
        const [w, h] = orientation < 5 ? [640, 480] : [480, 640];
        const output = camera(w, h);
        // APP1 may precede the frame or appear between the frame and first scan.
        for (const offset of [2, 18]) {
            const { media } = cameraInput(w, h, done => done(output));
            await media.select(new Blob([jpeg.slice(0, offset), exif, jpeg.slice(offset)], { type: 'image/jpeg' }));
            assert.equal(media.file, output);
            assert.equal(media.prepared, true);
            media.clear();
        }
    }
});

test('large portrait camera images keep rotated proportions and retry within transfer limits', async () => {
    const output = camera(1, 1);
    for (const [width, height] of [[4032, 3024], [8064, 6048], [2000, 1500], [6000, 1000]]) {
        let attempts = 0;
        const { media, draws, canvas } = cameraInput(height, width, done => done(++attempts === 1
            ? camera(1, 1, 2097152) : output));
        const jpeg = camera(width, height, 3000000);
        const exif = Uint8Array.of(255, 225, 0, 34, 69, 120, 105, 102, 0, 0, 73, 73, 42, 0, 8, 0, 0, 0,
            1, 0, 18, 1, 3, 0, 1, 0, 0, 0, 6, 0, 0, 0, 0, 0, 0, 0);
        await media.select(new Blob([jpeg.slice(0, 2), exif, jpeg.slice(2)], { type: 'image/jpeg' }));
        assert.equal(media.file, output);
        assert.equal(media.prepared, true);
        assert.equal(attempts, 2);
        const [w, h] = draws[0];
        assert.ok(w * h <= 8000000 && h <= 4096 && h >= Math.min(width, 3200));
        assert.ok(Math.abs(w - h * height / width) < 1);
        assert.equal(canvas.width, 0);
        media.clear();
    }
});

test('a cancelled encode cannot replace a retake and exhausted retries leave nothing to send', async () => {
    const pending = Promise.withResolvers();
    const { media } = cameraInput(4032, 3024, pending.resolve);
    const selection = media.select(camera(4032, 3024));
    const finish = await pending.promise;
    media.clear();
    const replacement = camera(1, 1);
    media.preview(replacement);
    finish(camera(2, 2));
    await selection;
    assert.equal(media.file, replacement);
    media.clear();
    const large = camera(1, 1, 2097152);
    let attempts = 0;
    const failed = cameraInput(4032, 3024, done => { attempts++; done(large); });
    await failed.media.select(camera(4032, 3024));
    assert.equal(attempts, 8);
    assert.equal(failed.media.error, 'photo_large');
    assert.equal(failed.media.file, null);
});

test('cannot show a preselected prior price without a choice, or quietly change another quantity', async () => {
    await assert.rejects(checkCard(sale.revised, scope, actions));
    const edited = structuredClone(sale.revised);
    edited.terms.lines[1].quantity = '2';
    edited.terms.lines[1].line_total = '24.00';
    edited.terms.total = '156.00';
    edited.terms.due = '56.00';
    edited.review_digest = await digest(edited.terms);
    await assert.rejects(checkCard(edited, scope, actions, sale.prior, sale.edit.change));
});

test('expired prior offer can fall back to catalogue on a deliberate refresh, never carry over a different price', async () => {
    const fresh = { ...sale.prior, revision: 3, changes: sale.revised.changes };
    await checkCard(fresh, scope, actions, sale.revised, { kind: 'refresh' });
    const replaced = structuredClone(sale.revised);
    replaced.action_ref = sale.prior.action_ref;
    replaced.review_ref = sale.prior.review_ref;
    replaced.revision = 3;
    replaced.terms.lines[0].basis.source.source_number = 'DIFFERENT';
    replaced.review_digest = await digest(replaced.terms);
    await assert.rejects(checkCard(replaced, scope, actions, sale.revised, { kind: 'refresh' }));
});

test('new photo proceeds only through prepare and authenticated private upload to a media-only turn', async () => {
    const calls = [];
    const file = new Blob(['jpg'], { type: 'image/jpeg' });
    const ui = workspace({ ...scope, enabled: true, labels: { photo: 'photo' } }, {
        store: { read: async () => null },
        send: async (name, body) => {
            calls.push({ name, body });
            const card = name === 'capabilities' ? sale.enabled : name === 'media/prepare'
                ? { ...other.permit, expires_at: sale.prior.expires_at } : sale.prior;
            return { card, time: now, started };
        },
        upload: async (blob, permit) => {
            assert.equal(blob, file);
            assert.equal(permit.upload_ref, other.permit.upload_ref);
            calls.push({ name: 'private' });
            return other.media_turn.input;
        },
    });
    await ui.start();
    ui.media = cameraInput(4032, 3024, done => done(file)).media;
    await ui.media.select(camera(4032, 3024));
    assert.deepEqual(calls.map(call => call.name), ['capabilities']);
    assert.deepEqual(await (await fetch(ui.media.url)).bytes(), await file.bytes());
    await ui.sendMessage();
    assert.deepEqual(calls.map(call => call.name), ['capabilities', 'media/prepare', 'private', 'turn']);
    assert.deepEqual(calls.at(-1).body.input, other.media_turn.input);
    assert.equal(ui.media.file, null);
    assert.equal(ui.phase, 'review');
});

test('lost confirmation recovery after restart can only refresh the exact parent after proven absence', async () => {
    const fresh = { ...sale.prior, revision: 3, changes: sale.revised.changes };
    const { create, calls } = harness([sale.enabled, sale.prior, sale.revised, Error('lost'), absenceFor, sale.enabled, fresh]);
    const first = create();
    await first.start();
    first.message = 'sale';
    await first.sendMessage();
    await first.revise(sale.edit.change);
    await first.approve(first.card.review_ref);
    const reloaded = create();
    await reloaded.start();
    await reloaded.checkStatus();
    assert.equal(reloaded.phase, 'refresh');
    await reloaded.approve(sale.revised.review_ref);
    assert.equal(calls.filter(call => call.action === 'confirm').length, 1);
    await reloaded.revise({ kind: 'refresh' });
    assert.equal(calls.at(-1).body.review_ref, sale.revised.review_ref);
    assert.equal(calls.at(-1).body.revision, sale.revised.revision);
    assert.equal(reloaded.phase, 'review');
});

test('withdrawn access during a revision clears draft, choices and history', async () => {
    const { create } = harness([sale.enabled, sale.prior, Error('DENIED_WITHOUT_DATA')]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    await ui.revise(sale.edit.change);
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.card, null);
    assert.deepEqual(ui.actions, []);
    assert.deepEqual(ui.lines, []);
});

test('funding or grants can disappear between dispatch and an absence proof', async () => {
    const { create, calls } = harness([sale.enabled, sale.prior, sale.revised, Error('lost'), absenceFor, Error('STOPPED')]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    await ui.revise(sale.edit.change);
    await ui.approve(ui.card.review_ref);
    await ui.checkStatus();
    assert.equal(ui.phase, 'pending');
    assert.equal(ui.ready, false);
    assert.equal(calls.filter(call => call.action === 'confirm').length, 1);
});

test('refuses dispatch when the encrypted pending evidence cannot be saved', async () => {
    const { create, calls, store } = harness([sale.enabled, sale.prior]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    store.save = async () => { throw Error('blocked'); };
    await ui.approve(ui.card.review_ref);
    assert.equal(ui.error, 'storage');
    assert.deepEqual(calls.map(call => call.action), ['capabilities', 'turn']);
});

test('an unresolved choice stays inert after an obsolete reply and cannot accept an unoffered option', async () => {
    const { create, calls } = harness([sale.enabled, other.choice, other.choice]);
    const ui = create();
    await ui.start();
    ui.message = 'customer?';
    await ui.sendMessage();
    await ui.revise({ kind: 'choose', choice_ref: sale.edit.change.choice_ref });
    await ui.approve(ui.card.review_ref);
    assert.equal(calls.length, 2);
    await ui.revise({ kind: 'choose', choice_ref: other.choice.options[0].choice_ref });
    assert.equal(ui.phase, 'stale');
    assert.equal(ui.ready, false);
});

test('typed edits use exact field-specific revisions and reject invalid cash before dispatch', async () => {
    const updated = structuredClone(sale.prior);
    Object.assign(updated, { review_ref: sale.revised.review_ref, action_ref: sale.revised.action_ref,
        revision: 2, changes: ['cash_received', 'due'] });
    updated.terms.cash_received = '101.10';
    updated.terms.due = '70.90';
    updated.review_digest = await digest(updated.terms);
    const { create, calls } = harness([sale.enabled, sale.prior, updated]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    ui.beginEdit('cash_received');
    ui.edit.value = '١٧٢';
    await ui.applyEdit();
    assert.equal(ui.error, 'cash_error');
    assert.equal(calls.length, 2);
    assert.equal(ui.ready, false);
    ui.edit.value = '١٠١٫١';
    await ui.applyEdit();
    assert.deepEqual(calls.at(-1).body.change, { kind: 'set_cash_received', cash_received: '101.10' });
    assert.equal(ui.card.terms.due, '70.90');
    assert.equal(ui.ready, true);
});

test('a late answer cannot restore content after the workspace loses its identity', async () => {
    let finish;
    const late = new Promise(resolve => { finish = resolve; });
    const { create } = harness([sale.enabled, () => late]);
    const ui = create();
    await ui.start();
    ui.message = 'sale';
    const request = ui.sendMessage();
    ui.invalidate();
    finish(sale.prior);
    await request;
    assert.equal(ui.card, null);
    assert.equal(ui.phase, 'blocked');
    assert.deepEqual(ui.lines, []);
});

test('expiry uses server time and elapsed duration and requires an explicit refresh', async () => {
    let tick = 0;
    const actions = [];
    const ui = workspace({ ...scope, enabled: true }, {
        elapsed: () => tick,
        store: { read: async () => null },
        send: async action => {
            actions.push(action);
            return { card: action === 'capabilities' ? sale.enabled : sale.prior, started, time: now };
        },
    });
    await ui.start();
    ui.message = 'sale';
    await ui.sendMessage();
    tick = Date.parse(sale.prior.expires_at) - Date.parse(now);
    await ui.approve(ui.card.review_ref);
    assert.equal(ui.phase, 'stale');
    assert.equal(ui.canRefresh, true);
    assert.deepEqual(actions, ['capabilities', 'turn']);
});

test('recording remains local, releases microphone on stop or cancellation and discards late permission', async () => {
    let stopped = 0;
    const stream = { getTracks: () => [{ stop: () => { stopped++; } }] };
    const browser = {
        navigator: { mediaDevices: { getUserMedia: async () => stream } },
        MediaRecorder: class {
            static isTypeSupported(mime) { return mime === 'audio/mp4'; }
            start() { this.state = 'recording'; }
            stop() {
                this.state = 'inactive';
                queueMicrotask(() => {
                    this.ondataavailable({ data: new Blob(['sample']) });
                    this.onstop();
                });
            }
        },
    };
    const media = mediaInput({ browser });
    await media.record();
    assert.equal(media.recording, true);
    assert.equal(media.file, null);
    media.stop();
    await Promise.resolve();
    assert.equal(media.file.type, 'audio/mp4');
    assert.equal(stopped, 1);
    await media.record();
    media.clear();
    await Promise.resolve();
    assert.equal(stopped, 2);
    assert.equal(media.file, null);
    const pending = media.record();
    media.clear();
    await pending;
    assert.equal(stopped, 3);
    assert.equal(media.recording, false);
});

test('an unreadable attempt survives and does not hide another receipt during a stop', async () => {
    const { browser, data } = browserStorage();
    const store = recoveryStore(btoa('a'.repeat(32)), browser);
    const proof = evidence(sale.confirm, sale.revised, dispatch);
    const other = { ...proof, client_event_id: crypto.randomUUID(), request_key: crypto.randomUUID() };
    await store.save(proof);
    await store.save(other);
    const first = await store.read();
    const readable = first.client_event_id === proof.client_event_id ? other : proof;
    const damaged = [...data.keys()].sort()[0];
    data.set(damaged, 'broken');
    const permission = { purpose: 'audio', allowed: true, revision: crypto.randomUUID() };
    const privacy = { actions: ['consent'], kind: 'profiles', company: sale.enabled.company, actor: sale.enabled.actor,
        consent: [permission], metrics: [], media: [] };
    const { create, calls } = harness([resultFor, privacy, { ...permission, allowed: false, revision: crypto.randomUUID() },
        { ...privacy, consent: [] }], { enabled: false, privacy: true }, store);
    const ui = create();
    await ui.start();
    assert.equal(ui.attemptCount, 2);
    assert.equal(ui.phase, 'unreadable');
    assert.equal(ui.canBrowseAttempts, true);
    assert.equal(ui.storageReady, false);
    await ui.checkStatus();
    assert.equal(calls.length, 0);
    await ui.moveAttempt(1);
    assert.equal(ui.phase, 'pending');
    await ui.moveAttempt(-1);
    assert.equal(ui.phase, 'unreadable');
    assert.equal(ui.canSend || ui.ready || ui.canCancel, false);
    await ui.moveAttempt(1);
    await ui.checkStatus();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].body.client_event_id, readable.client_event_id);
    assert.equal(ui.phase, 'committed', ui.error);
    await ui.newConversation();
    assert.equal(ui.phase, 'unreadable');
    assert.equal(ui.canBrowseAttempts, false);
    assert.equal(ui.canOpenPrivacy, true);
    await ui.openPrivacy();
    assert.equal(ui.withdrawalOnly, true);
    await ui.changeConsent(ui.profile.consent[0]);
    assert.equal(ui.notice, 'updated');
    assert.equal(ui.phase, 'unreadable');
    assert.equal(calls[2].body.allowed, false);
    assert.deepEqual([...data], [[damaged, 'broken']]);
});

test('ambiguous sale instructions preserve the input and block cash approval until explicitly discarded', async () => {
    const { create, calls } = harness([sale.enabled, sale.prior]);
    const ui = create();
    await ui.start();
    const examples = [
        ['قبضت مية إلا خمسة', 'cash_digits'], ['I received a hundred minus five', 'cash_digits'],
        ['بعتله مش قبضت منه', 'sale_details'], ['I sold to him, not collected from him', 'sale_details'],
        ['بعته عالدفتر وما قبضت إشي', 'sale_credit'], ['I sold on credit and received nothing', 'sale_credit'],
        ['اعملها نقدي، لا، خلّيها عالحساب', 'sale_credit'], ['Make it cash, no, put it on account', 'sale_credit'],
        ['سجّل لحسن مية', 'sale_direction'], ['Record 100 for Hasan', 'sale_direction'],
        ['بكم آخر مرة بعنا الورق بالكرتونة؟', 'sale_unit'], ['Last price for paper by carton?', 'sale_unit'],
        ['موافق اعتمدها', 'sale_button'], ['Approve it', 'sale_button'],
    ];
    for (const [text, reason] of examples) {
        ui.message = text;
        await ui.sendMessage();
        assert.equal(ui.error, reason, text);
        assert.equal(ui.message, text);
        assert.equal(calls.length, 1);
    }
    ui.message = sale.turn.input.text;
    await ui.sendMessage();
    ui.beginEdit('correction');
    for (const [text, reason] of examples) {
        ui.edit.value = text;
        await ui.applyEdit();
        assert.equal(ui.error, reason === 'sale_credit' ? 'sale_credit_review' : reason, text);
        assert.equal(ui.edit.value, text);
        assert.equal(ui.ready, false);
        await ui.approve(sale.prior.review_ref);
        assert.equal(calls.length, 2);
    }
});

import clarifications from '../../contracts/assistant/clarifications/v1/examples.json' with { type: 'json' };
import { saleCorrection } from '../../resources/js/assistant/sale-correction.js';

test('sale corrections choose only the matching named historical offer, replace one quantity and preserve exact cash', () => {
    const terms = structuredClone(sale.prior.terms);
    const price = 'خلي الرزمة بآخر سعر بعناه للندى';
    assert.equal(saleCorrection(price, terms, true), null);
    terms.customer.label = 'الندى';
    assert.deepEqual(saleCorrection(price, terms, true), sale.edit.change);
    assert.equal(saleCorrection(price, terms, false), null);
    assert.deepEqual(saleCorrection('قصدي خمسة رزم مش أربعة', terms), {
        kind: 'set_quantity', line_ref: terms.lines[0].line_ref, quantity: '5',
    });
    terms.lines[0].quantity = '3';
    assert.equal(saleCorrection('I meant five reams not four', terms), null);
    assert.deepEqual(saleCorrection('قبضت ٨٠٫٥٠', terms), { kind: 'set_cash_received', cash_received: '80.50' });
    for (const text of ['قبضت ٨٠٫٥٠، لا', 'Received 80.', 'received 8\u200b0']) assert.equal(saleCorrection(text, terms), null);
    terms.lines.push(terms.lines[0]);
    assert.equal(saleCorrection(price, terms, true), null);
});

test('lost handoff can only retry the identical exchange, recover original receipt or show an unsaved matching draft', async () => {
    const click = { isTrusted: true, type: 'click' };
    for (const outcome of ['receipt', 'draft', 'wrong']) {
        const draft = structuredClone(clarifications.draft);
        if (outcome === 'wrong') {
            draft.terms.customer = sale.revised.terms.warehouse;
            draft.review_digest = await digest({ action: draft.action, terms: draft.terms });
        }
        const result = outcome === 'receipt' ? response(sale.receipt, 200, { 'X-Assistant-Document-Status': 'posted' })
            : response(draft, 200, { 'X-Assistant-Shop-Date': '2026-12-29' });
        const config = {};
        const calls = [];
        const steps = [sale.enabled, sale.prior, sale.revised, Error('UNAVAILABLE'), result];
        const ui = workspace(Object.assign(config, scope, { enabled: true, canChangePrice: true }), {
            store: { read: async () => null }, elapsed: () => 0,
            send: async (action, body) => {
                calls.push({ action, body });
                const reply = steps.shift();
                if (reply instanceof Error) throw reply;
                return reply instanceof Response ? post(action, body, 'csrf', async () => reply)
                    : { card: reply, started: now, time: now, saleHandoff: true };
            },
        });
        await ui.start();
        Object.assign(config, { workflows: true, records: true, drafts: true, posting: true });
        ui.recordActions = ['sale.draft', 'sale.post_credit'];
        ui.message = sale.turn.input.text;
        await ui.sendMessage();
        await ui.revise(sale.edit.change);
        ui.beginEdit('correction');
        ui.edit.value = 'اعملها نقدي، لا، خلّيها عالحساب';
        await ui.applyEdit();
        assert.equal(ui.error, 'sale_credit_offer');
        await ui.switchCredit({ ...click, isTrusted: false });
        assert.equal(calls.length, 3);
        await ui.switchCredit(click);
        assert.equal(ui.phase, 'handoffLost');
        await ui.approve(sale.revised.review_ref);
        assert.equal(ui.canRefresh, false);
        await ui.switchCredit(click);
        assert.equal(calls.length, 5);
        assert.deepEqual(calls[3], calls[4]);
        assert.equal(calls[4].action, 'sale-handoff');
        assert.equal(ui.phase, { receipt: 'committed', draft: 'recordReview', wrong: 'handoffLost' }[outcome], ui.error);
        if (outcome === 'draft') assert.equal(ui.recordCard.terms.total, '168.00');
    }
});

test('typed revisions match one reviewed unit and the previous quantity, including Arabic numerals', () => {
    const terms = structuredClone(sale.prior.terms);
    for (const [index, text, quantity] of [[0, 'قصدي ٥ رزم مش ٤', '5'], [1, 'قصدي خمس دفاتر مش تلاتة', '5'],
        [2, 'قصدي ٣ علب مش ٢', '3'], [2, 'I meant 3 boxes not 2', '3']]) {
        assert.deepEqual(saleCorrection(text, terms), { kind: 'set_quantity', line_ref: terms.lines[index].line_ref, quantity });
    }
    for (const text of ['قصدي ٣ علب مش ٣', 'قصدي ٥ علب مش ٤', 'قصدي ٠ علب مش ٢', 'قصدي ٣ علب مش ٢ واعتمد',
        'قصدي ٣ علب مش ٢؟', 'قصدي ٣ علب مش ٢، لا', 'قصدي ٣ علب مش ٢\u200b', 'قصدي ٣ علب مش ٢.٥',
        'قصدي ٣ علب مش ٢ للصيدلية', 'قصدي ٣ كراتين مش ٢', 'قصدي لأحمد مش للندى']) assert.equal(saleCorrection(text, terms), null, text);
    terms.lines.push({ ...terms.lines[2], quantity: '7', unit: { label: 'box' } });
    assert.equal(saleCorrection('قصدي ٣ علب مش ٢', terms), null);
});

test('typed offer requires the displayed buyer and one matching line even when only one has an offer', () => {
    const terms = structuredClone(sale.prior.terms);
    terms.customer.label = 'الندى';
    terms.lines[0].unit.label = 'box';
    terms.lines[0].offer.source.unit_label = 'box';
    terms.lines.pop();
    const price = 'خلي العلبة بآخر سعر بعناه للندى';
    assert.deepEqual(saleCorrection(price, terms, true), sale.edit.change);
    for (const text of [price+'؟', price+' واعتمد', price.replace('للندى','لندى'), price.replace('العلبة','الرزمة')]) {
        assert.equal(saleCorrection(text, terms, true), null);
    }
    assert.equal(saleCorrection(price, terms, false), null);
    terms.customer.label = 'Al Nada';
    assert.deepEqual(saleCorrection('Use the last box price for Al Nada', terms, true), sale.edit.change);
    terms.lines.push({ ...terms.lines[1], unit: { label: 'علبة' }, offer: null });
    assert.equal(saleCorrection('Use the last box price for Al Nada', terms, true), null);
});

test('typed partial cash respects explicit currency and rejects appended instructions', () => {
    const terms = structuredClone(sale.prior.terms);
    for (const text of ['قبضت ٨٠٫٥٠ شيكل', 'Cash received 80.5 ILS']) {
        assert.deepEqual(saleCorrection(text, terms), { kind: 'set_cash_received', cash_received: '80.50' });
    }
    for (const text of ['قبضت ٨٠ شيكل واعتمد', 'قبضت ٨٠ دولار', 'received 80 USD']) assert.equal(saleCorrection(text, terms), null);
    assert.equal(saleCorrection('قبضت ٨٠ شيكل', { ...terms, currency: 'USD' }), null);
});

test('unclear buyer and unit edits cannot approve the cash sale, a clear edit sends only revise', async () => {
    const { create, calls } = harness([sale.enabled, sale.prior, sale.prior]);
    const ui = create();
    await ui.start();
    ui.message = sale.turn.input.text;
    await ui.sendMessage();
    ui.beginEdit('correction');
    for (const text of ['قصدي لأحمد مش للندى', 'قصدي ٣ كراتين مش ٢', 'خلي العلبة بآخر سعر بعناه لأحمد']) {
        ui.edit.value = text;
        await ui.applyEdit();
        assert.equal(ui.error, 'sale_unclear');
        assert.equal(ui.ready, false);
        await ui.approve(sale.prior.review_ref);
        assert.equal(calls.length, 2);
    }
    ui.edit.value = 'قصدي خمس دفاتر مش تلاتة';
    await ui.applyEdit();
    assert.equal(calls.length, 3);
    assert.deepEqual(calls[2].body.change, { kind: 'set_quantity', line_ref: sale.prior.terms.lines[1].line_ref, quantity: '5' });
    assert.equal(ui.ready, false, 'a stale review response must not restore approval');
});

test('unrelated numbers never revise a sale, and switching buyer cannot reuse the previous offer', () => {
    const terms = structuredClone(sale.prior.terms);
    terms.customer.label = 'الندى';
    for (const text of ['فاتورة ٥ رقم ٤', '٥ رزم ٤', 'قصدي ٥ رزم مش ٤ فاتورة ١٠٠', '٠٥٩١٢٣٤٥٦٧',
        'ST-301 4 5', 'receipt 80 ILS', 'invoice 80.50', 'Received 80 for invoice 12', 'خلي الرزمة بآخر سعر بعناه للندى ٢']) {
        assert.equal(saleCorrection(text, terms, true), null, text);
    }
    terms.customer.label = 'أحمد';
    terms.customer.id = '01JSZX6QRP3T8X14AA00000009';
    assert.equal(saleCorrection('خلي الرزمة بآخر سعر بعناه لأحمد', terms, true), null);
    terms.lines[0].offer.source.customer_id = terms.customer.id;
    terms.lines[0].offer.source.unit_id = terms.lines[1].unit.id;
    assert.equal(saleCorrection('خلي الرزمة بآخر سعر بعناه لأحمد', terms, true), null);
    assert.equal(saleCorrection('خلي الرزمة بآخر سعر بعناه للندى', terms, true), null);
    assert.equal(saleCorrection('خلي العلبة بآخر سعر بعناه لأحمد', terms, true), null);
    terms.lines[0].offer = null;
    assert.equal(saleCorrection('خلي الرزمة بآخر سعر بعناه لأحمد', terms, true), null);
});

test('Palestinian count words work as both the requested and the prior reviewed amount', () => {
    const terms = structuredClone(sale.prior.terms);
    for (const [word, quantity] of [['عشرين', '20'], ['ثلاثين', '30'], ['أربعين', '40'], ['خمسين', '50'],
        ['ستين', '60'], ['سبعين', '70'], ['ثمانين', '80'], ['تسعين', '90'], ['مية', '100'], ['مئة', '100'], ['ميتين', '200']]) {
        terms.lines[0].quantity = '4';
        assert.equal(saleCorrection('قصدي ' + word + ' رزمة مش أربعة', terms)?.quantity, quantity);
        terms.lines[0].quantity = quantity;
        assert.equal(saleCorrection('قصدي أربع رزم مش ' + word, terms)?.quantity, '4');
    }
});
