import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/workflows/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { workspace } from '../../resources/js/assistant/workspace.js';
import { cashInstruction } from '../../resources/js/assistant/workflows.js';
import { confirmation, references } from '../../resources/js/assistant/sale.js';

const time = '2026-12-29T08:02:00Z';
const response = card => Response.json(card, { headers: {
    'Cache-Control': 'no-store', 'X-Assistant-Started-At': time, 'X-Assistant-Time': time,
} });
const card = (verb, i = 0) => structuredClone(examples[verb][i].response);
const event = ({ request_key, client_event_id, payload_digest, operation_ref }) =>
    ({ request_key, client_event_id, payload_digest, operation_ref });

test('workflow routes, strict schemas and both digest versions match the pinned wire', async () => {
    for (const [verb, cases] of Object.entries(examples)) {
        for (const { request, response: reply } of cases) {
            const path = 'workflows/' + verb;
            const result = await post(path, request, 'csrf', async (url, options) => {
                assert.equal(url, '/api/assistant/v1/' + path);
                assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
                assert.deepEqual(JSON.parse(options.body), request);
                return response(reply);
            });
            assert.deepEqual(result.card, reply);
            await assert.rejects(post(path, { ...request, card_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
            await assert.rejects(post(path, request, 'csrf', async () => response({ ...reply, extra: true })), /UNVERIFIED/);
        }
    }
    const { request } = examples.confirm[0];
    const ids = [request.request_key, request.client_event_id];
    assert.deepEqual(await confirmation(card('revise'), () => ids.shift()), request);
});

function fixture(index = 0, config = {}, saveDelay = 0, documentStatus) {
    let saved, elapsed = 0;
    const calls = [];
    const replies = {
        capabilities: sale.enabled,
        'workflows/capabilities': card('capabilities'),
        'workflows/prepare': card('prepare', index),
        'workflows/revise': card('revise'),
        'workflows/confirm': body => ({ ...card('confirm', index), ...event(body) }),
        'workflows/status': body => ({ ...card('status'), ...event(body), lookup_id: body.lookup_id, checked_at: time }),
    };
    const create = () => workspace({
        company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, workflows: true, ...config,
    }, {
        elapsed: () => elapsed,
        store: {
            read: async () => saved,
            save: async proof => { assert.equal(saved, undefined); saved = structuredClone(proof); elapsed += saveDelay; },
            forget: async proof => { assert.deepEqual(proof, saved); saved = undefined; },
        },
        send: async (path, body) => {
            calls.push({ path, body });
            const reply = replies[path];
            return { started: time, time, shopDate: time.slice(0, 10), documentStatus, card: typeof reply === 'function' ? reply(body) : structuredClone(reply) };
        },
    });
    const ui = create();
    const prepare = async (text = examples.prepare[index].request.text) => {
        await ui.start();
        ui.chooseWork(card('prepare', index).action);
        ui.message = text;
        await ui.sendMessage();
    };
    return { ui, prepare, calls, create, replies, proof: () => saved, advance: ms => { elapsed += ms; } };
}

test('no workflow routing without configuration, negotiation and selection', async () => {
    for (const workflows of [undefined, false, true]) {
        const { ui, replies, calls } = fixture(0, { workflows });
        replies['workflows/capabilities'].actions = [];
        replies.turn = sale.prior;
        await ui.start();
        ui.chooseWork('customer.receipt');
        ui.message = examples.prepare[0].request.text;
        await ui.sendMessage();
        assert.equal(calls.at(-1).path, 'turn');
        assert.equal(calls.length, workflows ? 3 : 2);
        ui.invalidate();
    }
});

test('an explicit standalone cash instruction opens only its authorized review from chat', async () => {
    for (const [i, { request, response }] of examples.prepare.entries()) {
        const { ui, calls, proof } = fixture(i);
        await ui.start();
        ui.message = request.text;
        await ui.sendMessage();
        assert.equal(ui.workAction, response.action, request.text);
        assert.equal(ui.ready, true, ui.error);
        assert.equal(calls.at(-1).path, 'workflows/prepare');
        assert.equal(calls.at(-1).body.text, request.text);
        assert.equal(calls.filter(call => call.path.endsWith('/confirm')).length, 0);
        assert.equal(proof(), undefined);
        ui.invalidate();
    }
});

test('failed inferred reviews leave chat usable and only an identical retry keeps its key', async () => {
    const { ui, calls, replies, proof } = fixture();
    await ui.start();
    const text = examples.prepare[0].request.text;
    replies['workflows/prepare'] = () => { throw Error('UNAVAILABLE'); };
    ui.message = text;
    await ui.sendMessage();
    const key = calls.at(-1).body.request_key;
    assert.equal(ui.phase, 'idle');
    assert.equal(ui.workAction, '');
    assert.equal(ui.message, text);
    await ui.sendMessage();
    assert.equal(calls.at(-1).body.request_key, key);
    ui.message = text.replace('50', '51');
    await ui.sendMessage();
    assert.notEqual(calls.at(-1).body.request_key, key);
    replies.turn = sale.prior;
    ui.message = 'How much did I sell today?';
    await ui.sendMessage();
    assert.equal(calls.at(-1).path, 'turn');
    assert.equal(proof(), undefined);
    ui.invalidate();
});

test('a standalone Arabic instruction keeps exact names, direction and amount through review', async () => {
    for (const [text, ok] of [
        ['قبضت ٥٠ شيكل نقدا من العميل "نورا" في "الصندوق" اليوم على الحساب', true],
        ['قبضت ٥٠ شيكل نقدا من العميل "الصندوق" في "نورا" اليوم على الحساب', false],
        ['قبضت ٥٠٫٠١ شيكل نقدا من العميل "نورا" في "الصندوق" اليوم على الحساب', false],
    ]) {
        const { ui, calls, replies } = fixture();
        const review = replies['workflows/prepare'];
        review.terms.counterparty.label = 'نورا';
        review.terms.account.label = 'الصندوق';
        review.review_digest = await digest({ action: review.action, terms: review.terms });
        await ui.start();
        ui.message = text;
        await ui.sendMessage();
        assert.equal(ui.ready, ok, ui.error);
        assert.equal(calls.at(-1).path, 'workflows/prepare');
        assert.equal(calls.at(-1).body.text, text);
        assert.ok(!calls.some(call => call.path.endsWith('/confirm')));
        ui.invalidate();
    }
});

test('recognition rejects negative, partial, multi-action and conflicting directions', () => {
    for (const [text, action] of [
        ['حط ٢٠٠ من الصندوق بالبنك', 'account.transfer'],
        ['دفعت ٣٠ توصيل من الدرج', 'expense.cash'],
        ['قبضت ٥٠ شيكل نقدا من العميل "أمل" في "الصندوق" اليوم لفاتورة "فاتورة-١"', 'customer.receipt'],
        ['دفعت ٥٠ شيكل نقدا للمورد "سامر" من "الدرج" اليوم على الحساب', 'vendor.payment'],
    ]) assert.equal(cashInstruction(text), action, text);
    for (const text of ['yes', 'لا', 'لا تسجل مصروف نقدي', 'ما دفعت ٣٠ توصيل من الدرج', 'دفعت ٥٠ شيكل',
        'paid 30 USD for delivery from cash', 'Move 10.222 from cash to bank', 'Put 10 from the bank into the drawer',
        'حط ٢٠٠ من الصندوق بالبنك وادفع ٥ توصيل', 'Pay 2 from cash', 'Pay # from cash',
        'Cash expense 50 ILS for "Rent" from "Drawer" on 2026-02-31',
        'مصروف نقدي ٥٠ شيكل لفئة "نقل" من "نقد" بتاريخ ٢٠٢٦-١٣-٤٥',
        'Did I pay 30 for delivery from cash?', 'Paid 0 for delivery from cash',
        'Do not ' + examples.prepare[0].request.text, examples.prepare[0].request.text + ' and pay 5',
        examples.prepare[0].request.text.replace('50', '50.001'), examples.prepare[1].request.text.replace('Paper', ''),
    ]) assert.equal(cashInstruction(text), '', text);
});

test('an open context, composing text or withdrawn action cannot silently switch to a cash review', async () => {
    for (const state of ['context', 'composing', 'withdrawn']) {
        const { ui, calls, replies } = fixture();
        replies.turn = sale.prior;
        await ui.start();
        if (state === 'context') ui.context = { type: 'customer', ref: 'other' };
        if (state === 'composing') ui.composing = true;
        if (state === 'withdrawn') ui.workActions = ['expense.cash'];
        ui.message = examples.prepare[0].request.text;
        await ui.sendMessage();
        assert.equal(ui.workAction, '');
        assert.ok(!calls.some(call => call.path === 'workflows/prepare'));
        ui.invalidate();
    }
});

test('all four directions require deliberate current approval and show bound original terms', async () => {
    for (let i = 0; i < 4; i++) {
        const { ui, prepare, calls, proof } = fixture(i);
        await prepare();
        assert.equal(ui.ready, true, ui.error);
        assert.equal(ui.canAttach, false);
        assert.deepEqual(ui.lines, []);
        if (!i) {
            const old = ui.card.review_ref;
            ui.editWork();
            assert.equal(ui.ready, false);
            ui.message = examples.revise[0].request.text;
            await ui.sendMessage();
            assert.deepEqual(references(calls.at(-1).body), references(card('prepare')));
            await ui.approve(old);
            assert.equal(calls.at(-1).path, 'workflows/revise');
        }
        const ref = ui.card.review_ref;
        await Promise.all([ui.approve(ref), ui.approve(ref)]);
        assert.equal(ui.phase, 'committed', ui.error);
        assert.deepEqual(ui.card.terms, card('confirm', i).terms);
        assert.equal(proof(), undefined);
        assert.equal(calls.filter(call => call.path === 'workflows/confirm').length, 1);
    }
});

test('Arabic statement, invoice and exact amount must match even with a valid server digest', async () => {
    for (const change of [{}, { amount: '50.01' }, { direction: 'out' }, { unallocated: '50.00' },
        { counterparty: { ...card('prepare').terms.counterparty, label: 'Other' } }]) {
        const { ui, replies, prepare } = fixture();
        const review = replies['workflows/prepare'];
        Object.assign(review.terms, { unallocated: '0.00', allocations: [{
            id: card('confirm').document.id, label: 'INV-1032', amount: '50.00', outstanding: '100.00',
        }] }, change);
        review.review_digest = await digest({ action: review.action, terms: review.terms });
        await prepare('قبضت ٥٠٫٠٠ شيكل نقدا من العميل "Al Nada Books" في "Cash - ILS" اليوم لفاتورة "INV-1032"');
        assert.equal(ui.ready, !Object.keys(change).length, ui.error);
        ui.invalidate();
    }
});

test('expiry, crossed approvals and wrong action never dispatch', async () => {
    for (const issue of ['expiry', 'digest', 'scope', 'action', 'reused']) {
        const { ui, prepare, advance, replies, calls } = fixture();
        const review = replies['workflows/prepare'];
        if (issue === 'digest') review.terms.description = 'Changed';
        if (issue === 'scope') review.actor.id = review.company.id;
        if (issue === 'action') replies['workflows/prepare'] = card('prepare', 1);
        await prepare();
        if (issue === 'expiry') advance(200000);
        if (issue === 'reused') {
            ui.editWork();
            replies['workflows/revise'].action_ref = review.action_ref;
            ui.message = examples.revise[0].request.text;
            await ui.sendMessage();
        }
        await ui.approve(ui.card?.review_ref);
        assert.equal(ui.ready, false);
        assert.equal(calls.some(call => call.path.endsWith('/confirm')), false);
        ui.invalidate();
    }
});

async function interrupted() {
    const f = fixture();
    await f.prepare();
    f.ui.editWork();
    f.ui.message = examples.revise[0].request.text;
    await f.ui.sendMessage();
    f.replies['workflows/confirm'] = () => { throw Error('lost'); };
    await f.ui.approve(f.ui.card.review_ref);
    assert.equal(f.ui.phase, 'pending');
    assert.doesNotMatch(JSON.stringify(f.proof()), /Al Nada|Cash - ILS|action_ref|text|terms/);
    return f;
}

test('uncertainty survives a wrong lookup, bad receipt and restart', async () => {
    const { ui, create, replies, proof, calls } = await interrupted();
    const saved = proof();
    const original = { ...card('confirm'), ...event(saved) };
    for (const result of [{ ...card('status'), ...event(saved), checked_at: time },
        { ...original, terms: card('prepare').terms }, { ...original, request_key: crypto.randomUUID() }]) {
        replies['workflows/status'] = result;
        await ui.checkStatus();
        await ui.newConversation();
        await ui.approve(saved.review_ref);
        assert.equal(ui.phase, 'pending');
        assert.equal(proof(), saved);
    }
    const reopened = create();
    await reopened.start();
    replies['workflows/status'] = original;
    await reopened.checkStatus();
    assert.equal(reopened.phase, 'committed');
    assert.deepEqual(reopened.card, original);
    assert.equal(proof(), undefined);
    assert.equal(calls.filter(call => call.path === 'workflows/confirm').length, 1);
});

test('fresh proof and reauthorization only unlock manual byte-identical retry', async () => {
    for (const allowed of [true, false]) {
        const { ui, replies, calls } = await interrupted();
        const first = calls.at(-1);
        if (!allowed) replies['workflows/capabilities'].actions = [];
        await ui.checkStatus();
        assert.equal(ui.phase, allowed ? 'retry' : 'pending', ui.error);
        assert.equal(calls.at(-1).path, 'workflows/capabilities');
        await ui.approve(card('revise').review_ref);
        if (allowed) assert.deepEqual(calls.at(-1), first);
        else assert.equal(calls.at(-1).path, 'workflows/capabilities');
    }
});

test('after restart and known absence a replacement is required and cancels only its exact parent', async () => {
    const { create, replies, proof, calls } = await interrupted();
    const ui = create();
    await ui.start();
    await ui.checkStatus();
    assert.equal(ui.phase, 'refresh');
    assert.equal(ui.ready, false);
    const next = { ...card('prepare'), revision: 3, review_ref: crypto.randomUUID() };
    replies['workflows/revise'] = next;
    ui.message = examples.prepare[0].request.text;
    await ui.sendMessage();
    assert.equal(ui.phase, 'review', ui.error);
    assert.equal(proof(), undefined);
    assert.deepEqual(references(calls.at(-1).body), references(card('revise')));
    replies['workflows/cancel'] = { ...card('cancel'), ...references(next) };
    await ui.cancel();
    assert.equal(ui.phase, 'cancelled', ui.error);
    assert.equal(ui.card, null);
});

test('expiry during storage does not dispatch or leave a false pending event', async () => {
    const { prepare, ui, proof, calls } = fixture(0, {}, 190000);
    await prepare();
    await ui.approve(ui.card.review_ref);
    assert.equal(ui.phase, 'stale');
    assert.equal(ui.ready, false);
    assert.equal(proof(), undefined);
    assert.equal(calls.at(-1).path, 'workflows/prepare');
});

test('an original posting that won cancellation must match the reviewed terms', async () => {
    for (const changed of [false, true]) {
        const { prepare, ui, replies } = fixture(2);
        await prepare();
        const receipt = card('confirm', 2);
        if (changed) receipt.terms.account.label = 'Other';
        replies['workflows/cancel'] = receipt;
        await ui.cancel();
        assert.equal(ui.phase, changed ? 'stale' : 'committed');
        assert.equal(ui.ready, false);
        if (!changed) assert.deepEqual(ui.card, receipt);
        ui.invalidate();
    }
});

test('a lost replacement cannot restore the superseded approval from an earlier absence proof', async () => {
    const { ui, replies, calls } = await interrupted();
    await ui.checkStatus();
    ui.editWork();
    replies['workflows/revise'] = () => { throw Error('lost'); };
    await ui.sendMessage();
    assert.equal(ui.phase, 'pending');
    await ui.checkStatus();
    assert.equal(ui.phase, 'refresh');
    await ui.approve(card('revise').review_ref);
    assert.equal(calls.filter(call => call.path === 'workflows/confirm').length, 1);
});

test('expense and transfer variants bind the exact date, amount, account and direction', async () => {
    for (const [i, text, valid] of [
        [2, 'دفعت مصروف نقدي ٣٠٫٢٥ شيكل لفئة "Electricity" من "Cash - ILS" اليوم', true],
        [2, 'مصروف نقدي 30.25 ₪ لفئة "Electricity" من "Cash - ILS" بتاريخ ٢٠٢٦-١٢-٢٩', true],
        [2, 'Cash expense 30.25 ILS for "Electricity" from "Cash - ILS" on 2026-12-28', false],
        [2, 'Do not record cash expense 30.25 ILS for "Electricity" from "Cash - ILS" today', false],
        [2, 'Record paid cash expense 30.25 ILS for "Electricity" from "Cash - ILS" today', false],
        [2, 'سجل دفعت مصروف نقدي ٣٠٫٢٥ شيكل لفئة "Electricity" من "Cash - ILS" اليوم', false],
        [3, 'سجل تحويل داخلي 50 شواكل من "Cash - ILS" الى "Main Bank" اليوم', true],
        [3, 'Internal transfer 50 ILS from "Main Bank" to "Cash - ILS" today', false],
    ]) {
        const { ui, prepare } = fixture(i);
        await prepare(text);
        assert.equal(ui.ready, valid, text);
    }
    const wrong = fixture(2);
    wrong.replies['workflows/prepare'].terms.date = '2026-12-30';
    const { action, terms } = wrong.replies['workflows/prepare'];
    wrong.replies['workflows/prepare'].review_digest = await digest({ action, terms });
    await wrong.prepare();
    assert.equal(wrong.ui.ready, false);
});

test('a reversed receipt remains a completed historical outcome without a repeat action', async () => {
    const { ui, prepare, proof } = fixture(2, {}, 0, 'reversed');
    await prepare();
    await ui.approve(ui.card.review_ref);
    assert.equal(ui.phase, 'committed');
    assert.equal(ui.documentStatus, 'reversed');
    assert.equal(ui.ready, false);
    assert.equal(proof(), undefined);
    await ui.newConversation();
    assert.equal(ui.documentStatus, null);
});

test('privacy withdrawal survives provider removal and keeps a pending receipt recoverable', async () => {
    const { ui, replies, calls, proof } = await interrupted();
    const before = structuredClone(proof());
    const audio = { purpose: 'audio', allowed: true, revision: crypto.randomUUID() };
    const denied = { purpose: 'vision', allowed: false, revision: crypto.randomUUID() };
    replies['profiles/capabilities'] = { actions: ['consent', 'forget'], kind: 'profiles',
        company: sale.enabled.company, actor: sale.enabled.actor, consent: [audio, denied], metrics: [], media: [] };
    await ui.openPrivacy();
    const [item, withheld] = ui.profile.consent;
    assert.equal(ui.previousPermission(item), true);
    assert.equal(ui.previousPermission({ purpose: 'memory', allowed: true }), true);
    await ui.changeConsent(withheld);
    assert.equal(calls.at(-1).path, 'profiles/capabilities');
    replies['profiles/consent'] = { ...audio, allowed: false, revision: crypto.randomUUID() };
    replies['profiles/capabilities'] = () => { throw Error('NOT_FOUND'); };
    await ui.changeConsent(item);
    assert.equal(ui.profile, null);
    assert.equal(ui.canOpenPrivacy, false);
    assert.equal(ui.notice, 'updated');
    assert.equal(ui.error, '');
    assert.equal(ui.phase, 'pending');
    assert.deepEqual(proof(), before);
    await ui.checkStatus();
    assert.equal(ui.phase, 'retry');
    assert.equal(calls.filter(item => item.path === 'workflows/confirm').length, 1);
});

test('a cancellation after recovery can only settle the exact original confirmation', async () => {
    const { create, replies, proof } = await interrupted();
    const saved = proof();
    const receipt = { ...card('confirm'), ...event(saved) };
    for (const replacement of [{ client_event_id: crypto.randomUUID() }, { request_key: crypto.randomUUID() },
        { payload_digest: 'sha256:' + '1'.repeat(64) }, { posted_at: '2026-12-29T08:01:59Z' }, {}]) {
        const ui = create();
        await ui.start();
        await ui.checkStatus();
        assert.equal(ui.phase, 'refresh');
        replies['workflows/cancel'] = { ...receipt, ...replacement };
        await ui.cancel();
        const original = !Object.keys(replacement).length;
        assert.equal(ui.phase, original ? 'committed' : 'pending');
        assert.deepEqual(ui.card, original ? receipt : null);
        assert.equal(proof(), original ? undefined : saved);
    }
});

test('the short transfer and delivery forms require a complete same-day ILS statement', async () => {
    for (const [index, text, expected, override = {}] of [
        [3, 'حط ٢٠٠ من الصندوق بالبنك', true],
        [3, 'Move 200.00 ILS from the cash drawer into the bank today', true],
        [2, 'دفعت ٣٠ توصيل من الدرج', true],
        [2, 'I paid 30 for delivery from the till', true],
        [3, 'حط ٢١٠ من الصندوق بالبنك', false],
        [3, 'حط ٢٠٠ من البنك بالصندوق', false],
        [3, 'Move 200 from the drawer to the bank plus fee', false],
        [3, 'حط ٢٠٠ من الصندوق بالبنك', false, { date: '2026-12-28' }],
        [2, 'ما دفعت ٣٠ توصيل من الدرج', false],
        [2, 'paid 30 USD for delivery from cash', false],
        [2, 'paid 30 for delivery from cash', false, { description: 'Rent' }],
        [2, 'دفعت ٣٠ توصيل من الدرج', false, { description: 'كهرباء' }],
    ]) {
        const { ui, prepare, replies } = fixture(index);
        const review = replies['workflows/prepare'];
        const ar = /[ء-ي]/u.test(text);
        const description = index === 2 ? (ar ? 'خدمات التوصيل والشحن' : 'Delivery')
            : (ar ? 'تحويل داخلي' : 'Internal transfer');
        Object.assign(review.terms, { amount: index === 2 ? '30.00' : '200.00', description }, override);
        if (index === 2) review.terms.counterparty.label = review.terms.description;
        review.review_digest = await digest({ action: review.action, terms: review.terms });
        await prepare(text);
        assert.equal(ui.ready, expected, text);
        ui.invalidate();
    }
});

test('unsubmitted guide data never follows another approval or a record across saved attempts', async () => {
    const f = await interrupted();
    const first = f.proof();
    const second = { ...first, client_event_id: crypto.randomUUID(), action: 'vendor.payment' };
    for (const record of [false, true]) {
        const store = {
            browse: async (_current, direction) => ({
                saved: direction === 1 ? second : first, count: record ? 1 : 2, position: direction === 1 ? 2 : 1,
            }),
            count: async () => record ? 1 : 2,
        };
        const ui = workspace({ company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, workflows: true }, {
            store,
            recordStore: {
                count: async () => Number(record),
                browse: async () => ({ saved: { protocol_version: 1, record_version: 1, company_id: sale.enabled.company.id }, count: 1, position: 1 }),
            },
            send: async (path, body) => {
                const reply = f.replies[path];
                return { started: time, time, card: typeof reply === 'function' ? reply(body) : reply };
            },
        });
        await ui.start();
        await ui.checkStatus();
        assert.equal(ui.phase, 'refresh', ui.error);
        ui.resetCash();
        ui.cashInputs.other = 'First customer';
        assert.equal(ui.canBrowseAttempts, false);
        await ui.moveAttempt(1);
        assert.equal(ui.attemptPosition, 1);
        ui.resetCash();
        assert.equal(ui.canBrowseAttempts, true);
        await ui.moveAttempt(1);
        assert.equal(ui.attemptPosition, 2);
        assert.equal(ui.cashInputs, null);
        assert.equal(ui.workAction, '');
        assert.equal(ui.phase, record ? 'recordPending' : 'pending');
        ui.invalidate();
    }
});

test('a lost correction on a saved payment stays scoped and must pass lookup before a fresh review', async () => {
    for (const failure of ['lost', 'CANNOT_PREPARE']) {
        const { create, replies, proof, calls } = await interrupted();
        const pending = proof();
        const ui = create();
        await ui.start();
        await ui.checkStatus();
        assert.equal(ui.phase, 'refresh');
        ui.resetCash();
        const terms = card('prepare').terms;
        Object.assign(ui.cashInputs, {
            amount: terms.amount, account: terms.account.label, other: terms.counterparty.label, allocation: 'unallocated',
        });
        replies['workflows/revise'] = () => { throw Error(failure); };
        await ui.reviewCash();
        const failed = calls.at(-1);
        assert.equal(failed.path, 'workflows/revise');
        assert.equal(ui.phase, 'pending');
        assert.equal(ui.ready, false);
        assert.equal(ui.guidingCash, false);
        assert.deepEqual(proof(), pending);
        assert.doesNotMatch(JSON.stringify(proof()), /Al Nada|Cash - ILS/);
        await ui.reviewCash();
        assert.equal(failed, calls.at(-1));
        await ui.checkStatus();
        assert.equal(ui.phase, 'refresh', ui.error);
        assert.equal(ui.cashInputs.other, terms.counterparty.label);
        assert.equal(ui.guidingCash, true);
        replies['workflows/revise'] = { ...card('prepare'), revision: 3, review_ref: crypto.randomUUID() };
        await ui.reviewCash();
        assert.equal(ui.phase, 'review', ui.error);
        assert.deepEqual(calls.at(-1), failed);
        assert.equal(proof(), undefined);
        assert.equal(calls.filter(call => call.path === 'workflows/confirm').length, 1);
        ui.invalidate();
    }
});
