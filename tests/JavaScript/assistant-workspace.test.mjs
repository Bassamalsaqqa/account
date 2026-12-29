import assert from 'node:assert/strict';
import test from 'node:test';
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import other from '../../contracts/assistant/v1/examples/other.json' with { type: 'json' };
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
import { checkCard, decimalInput, confirmation } from '../../resources/js/assistant/sale.js';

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

test('only encrypted scoped recovery evidence survives a restart, never the approval or text', async () => {
    const data = new Map();
    const browser = { get length() { return data.size; }, key: i => [...data.keys()][i],
        getItem: key => data.get(key), setItem: (key, value) => data.set(key, value), removeItem: key => data.delete(key) };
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

function harness(steps, overrides = {}) {
    const calls = [];
    let retained = null;
    const store = {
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

test('media selection checks size, type, dimensions and discards local bytes without uploading', async () => {
    const media = mediaInput({ image: async () => ({ width: 1200, height: 900, close() {} }) });
    for (const file of [new Blob(['x'], { type: 'image/svg+xml' }), new Blob([], { type: 'image/png' }),
        new Blob([new Uint8Array(2097153)], { type: 'image/jpeg' })]) {
        await media.select(file);
        assert.equal(media.file, null);
        assert.equal(media.error, 'media_invalid');
    }
    const good = new Blob(['x'], { type: 'image/png' });
    const oversized = mediaInput({ image: async () => ({ width: 4096, height: 2000, close() {} }) });
    await oversized.select(good);
    assert.equal(oversized.file, null);
    await media.select(good);
    assert.equal(media.file, good);
    media.clear();
    assert.equal(media.file, null);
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
    ui.media.preview(file);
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
