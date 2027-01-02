import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import examples from '../../contracts/assistant/profiles/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import other from '../../contracts/assistant/v1/examples/other.json' with { type: 'json' };
import { post } from '../../resources/js/assistant/protocol.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-29T08:02:00Z';
const example = (verb, index = 0) => structuredClone(examples[verb][index].response);
function response(body, status = 200) {
    return Response.json(body, { status, headers: {
        'Cache-Control': 'private, no-store', 'X-Assistant-Started-At': time, 'X-Assistant-Time': time,
    } });
}

test('all profile exchanges use the pinned operation schemas, CSRF and private POST bodies', async () => {
    for (const [verb, cases] of Object.entries(examples)) {
        for (const { request, response: card } of cases) {
            const action = 'profiles/' + verb;
            const result = await post(action, request, 'csrf', async (url, options) => {
                assert.equal(url, '/api/assistant/v1/' + action);
                assert.equal(options.method, 'POST');
                assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
                assert.equal(options.headers['X-Assistant-Catalogue-Price'],
                    ['ask', 'capabilities'].includes(verb) ? '1' : undefined);
                assert.equal(options.cache, 'no-store');
                assert.deepEqual(JSON.parse(options.body), request);
                return response(card);
            });
            assert.deepEqual(result.card, card);
            await assert.rejects(post(action, { ...request, action: 'confirm' }, 'csrf', assert.fail), /INVALID_REQUEST/);
            await assert.rejects(post(action, request, 'csrf', async () => response({ ...card, extra: 1 })), /UNVERIFIED/);
        }
    }
    const { request } = examples.capabilities[0];
    await assert.rejects(post('profiles/confirm', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    for (const change of [{ actions: ['confirm'] }, { metrics: ['secret'] }, { profile_version: 2 }]) {
        await assert.rejects(post('profiles/capabilities', request, 'csrf',
            async () => response({ ...example('capabilities'), ...change })), /UNVERIFIED/);
    }
    await assert.rejects(post('profiles/capabilities', request, 'csrf', async () => response(sale.denied, 403)), /DENIED_WITHOUT_DATA/);
});

test('follow-up transport is opt-in, ask-only and accepts only a fresh sales summary', async () => {
    const body = { ...examples.ask[0].request, text: 'Sales last month in USD after returns' };
    for (const followUp of [false, true]) {
        await post('profiles/ask', body, 'csrf', async (_, options) => {
            assert.equal(options.headers['X-Assistant-Follow-Up'], followUp ? '1' : undefined);
            assert.deepEqual(JSON.parse(options.body), body);
            return response({ ...example('ask'), as_of: time });
        }, followUp);
    }
    await assert.rejects(post('profiles/ask', body, 'csrf', async () => response(example('ask', 1)), true), /UNVERIFIED/);
    await assert.rejects(post('profiles/capabilities', examples.capabilities[0].request, 'csrf', assert.fail, true), /INVALID_REQUEST/);
    await assert.rejects(post('profiles/ask', { ...body, context_ref: crypto.randomUUID() }, 'csrf', assert.fail, true), /INVALID_REQUEST/);
});

function fixture(overrides = {}, options = {}) {
    const calls = [];
    const focus = [];
    let elapsed = 0;
    const profile = example('capabilities');
    for (const purpose of ['audio', 'vision']) profile.consent.push({ purpose, allowed: true, revision: crypto.randomUUID() });
    const replies = {
        capabilities: sale.enabled, 'profiles/capabilities': profile,
        'media/prepare': { ...other.permit, operation_ref: sale.prior.operation_ref, expires_at: sale.prior.expires_at },
        'profiles/handoff': { ...example('handoff'), destination: 'web' },
        'profiles/ask': { ...example('ask'), as_of: time },
        ...overrides,
    };
    const config = {
        enabled: true, profiles: true, company: sale.enabled.company.id, actor: sale.enabled.actor.id,
        labels: { voice: 'Voice' }, ...options,
    };
    const ui = workspace(config, {
        elapsed: () => elapsed,
        store: { read: async () => null },
        upload: async () => ({ ...other.media_turn.input, operation_ref: sale.prior.operation_ref }),
        send: async (action, body, followUp, balance) => {
            calls.push({ action, body, followUp, balance });
            const reply = replies[action] ?? example(action.slice(9));
            const card = typeof reply === 'function' ? await reply(body) : structuredClone(reply);
            return { card, time, started: time, balanceChoices: options.balanceChoices, followUps: action === 'profiles/capabilities' && options.followUps };
        },
    });
    // Synthetic DOM for the same Alpine focus and scroll hooks as the Blade tree.
    ui.$refs = Object.fromEntries(['transcript', 'documentReview', 'result', 'composer', 'latest'].map(name => {
        const node = new EventTarget();
        node.addEventListener('focus', () => focus.push(name));
        node.focus = () => node.dispatchEvent(new Event('focus'));
        node.scrollIntoView = () => {};
        return [name, node];
    }));
    ui.$nextTick = callback => callback();
    return { ui, config, calls, replies, focus, advance: ms => { elapsed += ms; } };
}

test('a postdated cheque question stays local without inferring a payment direction or party', async () => {
    const { ui, calls, focus } = fixture();
    await ui.start();
    const before = calls.length;
    for (const question of ['شيك آجل على الندى', 'شيك مؤجل للمورد', 'Post-dated cheque for Al Nada', 'Postdated check']) {
        ui.message = question;
        await ui.sendMessage();
        assert.equal(ui.error, 'cheque_guidance');
        assert.equal(focus.at(-1), 'result');
        assert.equal(ui.message, question);
        assert.equal(ui.card, null);
        assert.equal(calls.length, before);
    }
    ui.message = 'Check sales today';
    await ui.sendMessage();
    assert.equal(calls.at(-1).body.text, 'Check sales today');
});

test('an unclear expiry horizon or stock scope asks for clarification without a report request', async () => {
    const { ui, calls, focus } = fixture();
    await ui.start();
    const before = calls.length;
    for (const text of ['قديش قرب ينتهي؟', 'What expires soon?', 'How much is expiring soon?']) {
        ui.message = text;
        await ui.sendMessage();
        assert.equal(ui.error, 'expiry_guidance');
        assert.equal(focus.at(-1), 'result');
        assert.equal(ui.message, text);
        assert.equal(calls.length, before);
        assert.equal(ui.lines.length, 0);
    }
    ui.message = 'Expiry report';
    await ui.sendMessage();
    assert.equal(ui.error, '');
    assert.equal(calls.at(-1).action, 'profiles/ask');
    assert.equal(calls.at(-1).body.text, 'Expiry report');

    ui.profile.metrics = ui.profile.metrics.filter(metric => metric !== 'inventory.expiry');
    ui.message = 'What expires soon?';
    await ui.sendMessage();
    assert.notEqual(ui.error, 'expiry_guidance');
    assert.equal(calls.at(-1).body.text, 'What expires soon?');
});

test('opt-in report preserves exact values and context, retries a lost reply with the same key and rejects other scopes', async () => {
    const context = { ref: crypto.randomUUID(), type: 'customer' };
    const { ui, calls, replies } = fixture({}, { context });
    await ui.start();
    assert.equal(ui.unfinished, null);
    const report = replies['profiles/ask'];
    replies['profiles/ask'] = () => { throw Error('UNAVAILABLE'); };
    ui.message = 'Sales today';
    await ui.sendMessage();
    assert.equal(ui.message, 'Sales today');
    const first = calls.at(-1);
    assert.equal(first.body.context_ref, context.ref);
    replies['profiles/ask'] = report;
    await ui.sendMessage();
    assert.deepEqual(calls.at(-1), first);
    assert.equal(ui.lines[0].answer.rows[1].value, '168.00');
    ui.profile.metrics = [];
    ui.message = 'Sales today';
    await ui.sendMessage();
    assert.equal(ui.error, 'UNVERIFIED');
    assert.equal(ui.lines.length, 1);
    replies['profiles/ask'].actor.id = sale.enabled.company.id;
    await ui.sendMessage();
    assert.equal(ui.error, 'DENIED_WITHOUT_DATA');
    assert.deepEqual(ui.lines, []);
    assert.equal(ui.profile, null);
});

test('continue here consumes a web handoff once and shows the newly issued sale without confirming', async () => {
    const { ui, calls, focus } = fixture();
    await ui.start();
    await ui.loadUnfinished();
    const [row] = ui.unfinished;
    await Promise.all([ui.resumeHere(row), ui.resumeHere(row)]);
    assert.equal(ui.phase, 'review', ui.error);
    assert.equal(ui.card.review_ref, example('resume').review_ref);
    assert.equal(focus.at(-1), 'result');
    assert.deepEqual(calls.slice(2).map(call => call.action), ['profiles/workspace', 'profiles/handoff', 'profiles/resume']);
    assert.equal(calls.at(-2).body.destination, 'web');
    assert.equal(calls.at(-1).body.handoff_ref, example('handoff').handoff_ref);
    assert.equal(ui.unfinished, null);
    ui.invalidate();
});

test('expired, unchanged or misdirected handoffs cannot produce an approvable card', async () => {
    for (const overrides of [
        { 'profiles/handoff': example('handoff') },
        { 'profiles/resume': sale.prior },
        { 'profiles/resume': { ...example('resume'), operation_ref: crypto.randomUUID() } },
        { 'profiles/resume': { ...example('resume'), expires_at: time } },
    ]) {
        const { ui } = fixture(overrides);
        await ui.start();
        await ui.loadUnfinished();
        await ui.resumeHere(ui.unfinished[0]);
        assert.equal(ui.error, 'UNVERIFIED');
        assert.equal(ui.card, null);
        assert.equal(ui.ready, false);
    }
});

test('only a deliberate, edited audio transcript can reach a proposal', async () => {
    const { ui, calls, focus } = fixture();
    await ui.start();
    ui.media.preview(new Blob(['audio'], { type: 'audio/mp4' }));
    await ui.sendMessage();
    assert.equal(ui.preview?.uncertain, true, ui.error);
    assert.equal(ui.canSend, false);
    assert.equal(ui.media.file, null);
    assert.equal(focus.at(-1), 'transcript');
    assert.equal(calls.at(-1).action, 'profiles/media/review');
    ui.transcript = '  corrected  ';
    await ui.acceptTranscript();
    assert.equal(calls.at(-1).body.text, 'corrected');
    assert.equal(calls.at(-1).action, 'profiles/media/accept');
    assert.equal(ui.phase, 'review', ui.error);
    assert.equal(ui.transcript, '');
    assert.equal(ui.lines[0].text, 'Voice');
    ui.invalidate();
});

test('photos are read-only, expired audio cannot be accepted, dismissal returns focus', async () => {
    for (const audio of [false, true]) {
        const { ui, calls, advance, focus } = fixture({ 'profiles/media/review': example('media/review', audio ? 0 : 1) });
        if (!audio) delete ui.$refs.transcript;
        await ui.start();
        ui.media.preview(new Blob(['test'], { type: audio ? 'audio/mp4' : 'image/jpeg' }));
        await ui.sendMessage();
        assert.equal(ui.preview?.kind, audio ? 'transcript' : 'invoice_document', ui.error);
        if (audio) advance(180000);
        ui.transcript = 'Confirm';
        await ui.acceptTranscript();
        assert.equal(calls.at(-1).action, 'profiles/media/review');
        ui.dismissMedia();
        assert.equal(focus.at(-1), 'composer');
        assert.equal(ui.preview, null);
        assert.equal(ui.canSend, true);
    }
});

test('stopped workspace permits withdrawal only, and forgetting needs confirmation and clears private context', async () => {
    const { ui, calls, replies } = fixture({}, { enabled: false });
    await ui.start();
    assert.equal(ui.phase, 'blocked');
    const [memory] = ui.profile.consent;
    const revision = memory.revision;
    replies['profiles/capabilities'].consent[0] = { ...memory, allowed: false, revision: example('consent').revision };
    await ui.changeConsent(memory);
    assert.equal(calls[1].body.revision, revision);
    assert.equal(calls[1].body.allowed, false);
    await ui.changeConsent(ui.profile.consent[0]);
    ui.lines = [{ text: 'private' }];
    await ui.forgetPrivate();
    assert.equal(calls.length, 3);
    ui.confirmForget = true;
    await ui.forgetPrivate();
    assert.equal(calls[3].action, 'profiles/forget');
    assert.equal(ui.notice, 'forgotten');
    assert.deepEqual(ui.lines, []);
    assert.equal(ui.canSend, false);
});

test('revoked media consent blocks upload and late workspace replies cannot restore private data', async () => {
    const { ui, calls, replies } = fixture();
    replies['profiles/capabilities'].consent = [];
    await ui.start();
    ui.media.preview(new Blob(['photo'], { type: 'image/jpeg' }));
    await ui.sendMessage();
    assert.equal(calls.length, 2);
    ui.media.clear();
    const deferred = Promise.withResolvers();
    replies['profiles/workspace'] = () => deferred.promise;
    const loading = ui.loadUnfinished();
    ui.invalidate();
    deferred.resolve(example('workspace'));
    await loading;
    assert.equal(ui.unfinished, null);
    assert.equal(ui.profile, null);
});

test('profile views use isolated text and have no executable image or approval binding', () => {
    const source = name => readFileSync(new URL('../../resources/views/assistant/' + name + '.blade.php', import.meta.url), 'utf8');
    const review = source('media-review');
    assert.doesNotMatch(review + source('profiles'), /x-html|approve\(|:href|@submit/);
    assert.match(review, /type="button" @click="acceptTranscript\(\)"/);
    assert.match(review, /<bdi x-text="invoiceField\(preview\.supplier\)"/);
    assert.match(review, /<bdi dir="ltr" x-text="invoiceField\(preview\.number\)"/);
    assert.match(source('conversation'), /row.currency \? row.value/);
});

test('a lost media review reuses the same private upload and request key until removal', async () => {
    const { ui, replies, calls } = fixture({ 'profiles/media/review': () => { throw Error('UNAVAILABLE'); } });
    await ui.start();
    ui.media.preview(new Blob(['voice'], { type: 'audio/mp4' }));
    await ui.sendMessage();
    assert.equal(ui.error, 'UNAVAILABLE');
    const first = calls.at(-1);
    replies['profiles/media/review'] = example('media/review');
    await ui.sendMessage();
    assert.deepEqual(calls.at(-1), first);
    assert.equal(calls.filter(call => call.action === 'media/prepare').length, 1);
    assert.equal(ui.media.uploaded, null);
    assert.equal(ui.preview.kind, 'transcript');
    ui.invalidate();
});

test('an absent extension leaves ordinary v1 sales available while a scope denial clears the workspace', async () => {
    for (const code of ['NOT_FOUND', 'DENIED_WITHOUT_DATA']) {
        const { ui, calls } = fixture({ 'profiles/capabilities': () => { throw Error(code); }, turn: sale.prior });
        await ui.start();
        ui.message = 'sale';
        await ui.sendMessage();
        if (code === 'NOT_FOUND') {
            assert.equal(ui.phase, 'review');
            assert.equal(calls.at(-1).action, 'turn');
        } else {
            assert.equal(ui.phase, 'blocked');
            assert.equal(calls.length, 1);
        }
        ui.invalidate();
    }
});

test('only verified capability denials preserve independent report and consent access', async () => {
    for (const [status, body, allowed] of [
        [403, sale.denied, true], [503, { ...sale.denied, code: 'STOPPED' }, true],
        [401, sale.denied, false], [403, { ...sale.denied, extra: 1 }, false],
        [403, { ...sale.denied, code: 'STOPPED' }, false],
    ]) {
        const { ui, calls } = fixture({ capabilities: request =>
            post('capabilities', request, 'csrf', async () => response(body, status)) });
        await ui.start();
        assert.equal(ui.canSend, allowed);
        assert.equal(Boolean(ui.canManage), allowed);
        assert.deepEqual(ui.actions, []);
        ui.message = 'Sales today';
        await ui.sendMessage();
        assert.equal(calls.length, allowed ? 3 : 2);
        if (allowed) assert.equal(ui.lines[0].answer.kind, 'insight');
        else assert.equal(ui.profile, null);
    }
});

test('first media grant and withdrawal refresh both capabilities immediately', async () => {
    const { ui, replies, calls } = fixture({ capabilities: { ...sale.enabled, actions: ['record.balance'] } });
    const profile = replies['profiles/capabilities'];
    const vision = profile.consent.find(item => item.purpose === 'vision');
    vision.allowed = false;
    await ui.start();
    assert.equal(ui.canAttach, false);
    for (const allowed of [true, false]) {
        Object.assign(vision, { allowed, revision: crypto.randomUUID() });
        replies['profiles/consent'] = { ...example('consent'), ...vision };
        replies.capabilities = allowed ? sale.enabled : { ...sale.enabled, actions: ['record.balance'] };
        await ui.changeConsent(ui.profile.consent.find(item => item.purpose === 'vision'));
        assert.equal(calls.at(-1).action, 'capabilities');
        assert.equal(ui.canAttach, allowed);
        assert.equal(ui.allowsMedia('vision'), allowed);
    }
});

test('handoff accepts either newly resolved state while still binding the operation', async () => {
    for (const choice of [true, false]) {
        const resumed = example('resume');
        const { ui } = fixture({ 'profiles/resume': choice
            ? { ...other.choice, operation_ref: resumed.operation_ref, revision: resumed.revision } : resumed });
        await ui.start();
        await ui.loadUnfinished();
        const [item] = ui.unfinished;
        if (!choice) item.state = 'needs_choice';
        await ui.resumeHere(item);
        assert.equal(ui.phase, choice ? 'choice' : 'review', ui.error);
        assert.equal(ui.ready, !choice);
        ui.invalidate();
    }
});

const followUp = 'Same as last month but after returns';

test('suspension expires the previous question even when the monotonic clock pauses', async t => {
    const { ui, calls } = fixture({}, { followUps: true });
    await ui.start();
    ui.message = 'Sales this month';
    await ui.sendMessage();
    const count = calls.length;
    const later = Date.now() + 1200000;
    t.mock.method(Date, 'now', () => later);
    ui.message = followUp;
    await ui.sendMessage();
    assert.equal(ui.error, 'follow_up_guidance');
    assert.equal(calls.length, count);
});

test('the workspace sends the complete sales question with a separate follow-up header', async t => {
    const asks = [];
    const original = globalThis.document;
    globalThis.document = { querySelector: () => ({ content: 'csrf' }) };
    t.after(() => {
        if (original === undefined) delete globalThis.document;
        else globalThis.document = original;
    });
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (url.endsWith('/profiles/capabilities')) {
            assert.equal(options.headers['X-Assistant-Follow-Up'], '1');
            const reply = response(example('capabilities'));
            reply.headers.set('X-Assistant-Follow-Up', '1');
            return reply;
        }
        assert.equal(url, '/api/assistant/v1/profiles/ask');
        asks.push([JSON.parse(options.body).text, options.headers['X-Assistant-Follow-Up']]);
        return response({ ...example('ask'), as_of: time });
    });
    const ui = workspace({ enabled: true, profiles: true, proof: 'a'.repeat(64),
        company: sale.enabled.company.id, actor: sale.enabled.actor.id });
    await ui.loadProfiles(0);
    ui.message = 'Sales this month in usd';
    await ui.sendMessage();
    ui.message = followUp;
    await ui.sendMessage();
    assert.deepEqual(asks, [['Sales this month in usd', undefined], ['Sales last month in USD after returns', '1']]);
    assert.equal(ui.lines.at(-1).answer.metric, 'sales.summary');
});

const arabicFollowUp = 'نفس الشي الشهر الماضي بعد المرتجعات؟';

test('typed sales follow-ups display and freshly ask the complete question with policy recheck', async () => {
    for (const [first, next, resolved] of [
        ['Sales this month in USD', followUp, 'Sales last month in USD after returns'],
        ['كم بعنا هالشهر؟', arabicFollowUp, 'كم بعنا الشهر الماضي بعد المرتجعات؟'],
        ['كم بعنا هالشهر ils؟', arabicFollowUp, 'كم بعنا الشهر الماضي ILS بعد المرتجعات؟'],
        ['Sales this month in joD?', followUp, 'Sales last month in JOD after returns'],
    ]) {
        const { ui, calls, advance } = fixture({}, { followUps: true });
        await ui.start();
        ui.message = first;
        await ui.sendMessage();
        advance(1199999);
        ui.message = next;
        await ui.sendMessage();
        assert.equal(calls.at(-1).action, 'profiles/ask');
        assert.equal(calls.at(-1).body.text, resolved);
        assert.equal(calls.at(-2).followUp, false);
        assert.equal(calls.at(-1).followUp, true);
        assert.equal(ui.lines.at(-1).text, resolved);
        assert.equal(ui.lines.length, 2);
    }
});

test('unresolved follow-ups retain input and clarify locally without a turn or write fallback', async () => {
    for (const reason of ['missing', 'disabled', 'filtered', 'ambiguous', 'other', 'actor', 'company', 'expired',
        'failed', 'forgotten', 'hidden', 'roundtrip', 'context', 'record', 'work', 'media', 'withdrawn']) {
        const { ui, config, replies, calls, advance, focus } = fixture({}, { followUps: reason === 'disabled' ? 1 : true });
        await ui.start();
        if (reason === 'other') replies['profiles/ask'].metric = 'purchases.summary';
        if (reason !== 'missing') {
            ui.message = reason === 'filtered' ? 'Sales this month in USD for Ahmad'
                : reason === 'ambiguous' ? 'Sales?' : 'Sales this month in USD';
            await ui.sendMessage();
            assert.equal(ui.lines.length, 1, reason);
        }
        if (reason === 'expired') advance(1200000);
        if (reason === 'actor' || reason === 'company') config[reason] = crypto.randomUUID();
        if (reason === 'failed') {
            replies['profiles/ask'] = () => { throw new Error('UNAVAILABLE'); };
            ui.message = 'Purchases today';
            await ui.sendMessage();
            assert.equal(ui.error, 'UNAVAILABLE');
        }
        if (reason === 'forgotten') {
            ui.confirmForget = true;
            await ui.forgetPrivate();
            assert.equal(ui.lines.length, 0);
        }
        if (reason === 'roundtrip') {
            ui.workActions = ['customer.receipt'];
            ui.chooseWork('customer.receipt');
            assert.equal(ui.workAction, 'customer.receipt');
            ui.chooseWork('');
        }
        if (reason === 'work') {
            ui.workActions = ['cash.receipt'];
            ui.workAction = ui.workActions[0];
        }
        if (reason === 'media') {
            ui.media.preview(new Blob(['audio'], { type: 'audio/mp4' }));
            await ui.sendMessage();
            assert.equal(ui.preview.kind, 'transcript');
            ui.clearPreview();
        }
        if (reason === 'hidden') ui.lines = [];
        if (reason === 'context') ui.context = { ref: 'other' };
        if (reason === 'record') ui.recordForm = {};
        if (reason === 'withdrawn') ui.profile.actions = ui.profile.actions.filter(action => action !== 'ask');
        const count = calls.length;
        ui.message = arabicFollowUp;
        await ui.sendMessage();
        assert.equal(ui.error, 'follow_up_guidance', reason);
        assert.equal(ui.message, arabicFollowUp, reason);
        assert.equal(focus.at(-1), 'result', reason);
        assert.equal(calls.length, count, reason);
    }
});

test('losing visibility while waiting for a sales result prevents later reuse', async t => {
    const original = globalThis.document;
    const page = globalThis.document = new EventTarget();
    t.after(() => {
        if (original === undefined) delete globalThis.document;
        else globalThis.document = original;
    });
    const { ui, calls } = fixture({
        'profiles/ask': () => {
            page.hidden = true;
            page.dispatchEvent(new Event('visibilitychange'));
            page.hidden = false;
            return { ...example('ask'), as_of: time };
        },
    }, { followUps: true });
    ui.init();
    await ui.start();
    ui.message = 'Sales this month';
    await ui.sendMessage();
    assert.equal(ui.lines.length, 1);
    const count = calls.length;
    ui.message = followUp;
    await ui.sendMessage();
    assert.equal(ui.error, 'follow_up_guidance');
    assert.equal(calls.length, count);
});

test('only an exact capabilities echo enables local follow-up resolution', async () => {
    for (const value of [null, '0', '1, 1', '1']) {
        const reply = response(example('capabilities'));
        if (value !== null) reply.headers.set('X-Assistant-Follow-Up', value);
        const result = await post('profiles/capabilities', examples.capabilities[0].request, 'csrf', async () => reply);
        assert.equal(result.followUps, value === '1');
    }
});

test('invoice fields cannot add payment status lines and the evidence is unchanged', async () => {
    for (const [supplier, status] of [['Shop', 'Paid'], ['المتجر', 'مدفوع']]) {
        const card = { ...example('media/review', 1), supplier: supplier + '\r\n' + status, number: 'P-42\u0085A\u2028B\u2029' + status };
        const { ui, calls } = fixture({ 'profiles/media/review': card });
        await ui.start();
        ui.media.preview(new Blob(['test'], { type: 'image/png' }));
        await ui.sendMessage();
        assert.deepEqual(ui.preview, card);
        assert.equal(ui.invoiceField(ui.preview.supplier), supplier + ' ' + status);
        assert.equal(ui.invoiceField(ui.preview.number), 'P-42 A B ' + status);
        assert.equal(ui.invoiceField('A\rB\nC\tD'), 'A B C D');
        assert.equal(ui.preview.confidence, 'unverified');
        assert.deepEqual(ui.preview, card);
        assert.equal(calls.at(-1).action, 'profiles/media/review');
        ui.dismissMedia();
    }
});

function homonyms(role) {
    const choices = ['1', '2'].map((n, i) => ({
        label: 'Ahmad', code: role + n, id: sale.prior.terms.lines[i].product.id, token: n.repeat(74),
    }));
    return { protocol_version: 1, card_version: 1, kind: 'balance_choices', company: sale.enabled.company,
        actor: sale.enabled.actor, role, choices, expires_at: '2026-12-29T08:07:00Z' };
}

test('balance selection uses a fresh scoped question and refuses another identity or an expired choice', async () => {
    for (const [text, role] of [['قديش إلنا عند أحمد؟', 'customer'], ['What do we owe Ahmad?', 'vendor']]) {
        for (const mode of ['accepted', 'wrong', 'expired', 'cancelled']) {
            const card = homonyms(role);
            const { ui, calls, replies, advance } = fixture({ 'profiles/ask': card }, { balanceChoices: true });
            await ui.start();
            ui.message = text;
            await ui.sendMessage();
            const first = calls.at(-1);
            assert.equal(first.balance, true);
            assert.equal(ui.phase, 'balanceChoice');
            assert.equal(ui.lines.length, 0);
            assert.equal(JSON.stringify(ui.balanceOptions).includes('token'), false);
            const choice = card.choices[1];
            const id = mode === 'wrong' ? card.choices[0].id : choice.id;
            replies['profiles/ask'] = { ...other.balance, record: { id, label: 'Ahmad' }, as_of: time };
            if (mode === 'expired') advance(300000);
            if (mode === 'cancelled') ui.clearBalance();
            await ui.selectBalance(choice.id, { type: 'click', isTrusted: false });
            assert.equal(calls.at(-1), first);
            await ui.selectBalance(choice.id, { type: 'click', isTrusted: true });
            if (['expired', 'cancelled'].includes(mode)) assert.equal(calls.at(-1), first);
            else {
                assert.equal(calls.at(-1).balance, choice.token);
                assert.equal(calls.at(-1).body.text, text);
                assert.notEqual(calls.at(-1).body.request_key, first.body.request_key);
            }
            assert.equal(ui.lines.length, mode === 'accepted' ? 1 : 0);
            if (mode === 'accepted') assert.equal(ui.lines[0].accountCode, choice.code);
            assert.equal(ui.balanceOptions, null);
        }
    }
});

test('balance choices have a closed money-free wire shape and cannot recur on selection', async () => {
    const card = homonyms('vendor');
    const body = { ...examples.ask[0].request, text: 'What do we owe Ahmad?' };
    const ask = (reply, choice) => post('profiles/ask', body, 'csrf', async (_, { headers }) => {
        if (choice) assert.equal(headers['X-Assistant-Balance-Choices'], '1');
        return response(reply);
    }, false, choice);
    assert.deepEqual((await ask(card, true)).card, card);
    await assert.rejects(ask(card, null));
    await assert.rejects(ask({ ...card, balance: '0.00' }, true));
    await assert.rejects(ask(card, card.choices[0].token));
    await assert.rejects(ask(other.balance, 'invalid'));
    await assert.rejects(ask({ ...card, choices: card.choices.map(c => ({ ...c, balance: '0.00' })) }, true));
});

test('a refused balance selection clears private state and allows fresh discovery', async () => {
    const card = homonyms('customer');
    const { ui, replies } = fixture({ 'profiles/ask': card }, { balanceChoices: true });
    await ui.start();
    ui.message = 'How much does Ahmad owe us?';
    await ui.sendMessage();
    replies['profiles/ask'] = () => { throw Error('DENIED_WITHOUT_DATA'); };
    await ui.selectBalance(card.choices[0].id, { type: 'click', isTrusted: true });
    assert.equal(ui.phase, 'unavailable');
    assert.equal(ui.error, 'balance_changed');
    assert.equal(ui.message, '');
    assert.equal(ui.balanceOptions, null);
    assert.equal(ui.profile, null);
    assert.deepEqual(ui.lines, []);
    await ui.start();
    assert.equal(ui.canSend, true);
});

test('an explicit invoice copy opens only editable purchase fields and sends nothing', async () => {
    for (const mode of ['copy', 'expired', 'withdrawn', 'invalid', 'unavailable']) {
        const photo = example('media/review', 1);
        if (mode === 'invalid') Object.assign(photo, { supplier: 'Company\u2028Paid', number: '0' });
        const { ui, config, calls, advance } = fixture({ 'profiles/media/review': photo });
        await ui.start();
        ui.media.preview(new Blob(['test'], { type: 'image/jpeg' }));
        await ui.sendMessage();
        assert.equal(ui.preview?.kind, 'invoice_document');
        const count = calls.length;
        const click = { type: 'click', isTrusted: true };
        assert.equal(ui.canCopyInvoice(), false);
        config.records = config.purchases = true;
        ui.recordActions = ['purchase.draft'];
        ui.copyInvoice({ ...click, isTrusted: false }, photo.review_ref);
        ui.copyInvoice(click, crypto.randomUUID());
        assert.equal(ui.phase, 'idle');
        if (mode === 'expired') advance(180000);
        if (mode === 'withdrawn') ui.profile.consent.find(item => item.purpose === 'vision').allowed = false;
        if (mode === 'unavailable') ui.recordActions = [];
        ui.copyInvoice(click, photo.review_ref);
        if (mode === 'copy' || mode === 'invalid') {
            assert.equal(ui.phase, 'recordEdit');
            assert.equal(ui.recordAction, 'purchase.draft');
            assert.equal(ui.preview, null);
            assert.equal(ui.recordForm.vendor, mode === 'copy' ? photo.supplier : '');
            assert.equal(ui.recordForm.vendor_invoice_number, mode === 'copy' ? photo.number : '');
            assert.deepEqual(ui.recordForm.lines, [{ product: '', quantity: '', unit_code: '', unit_cost: '', tax_code: '' }]);
            ui.recordForm.vendor = 'Corrected';
            ui.copyInvoice(click, photo.review_ref);
            assert.equal(ui.recordForm.vendor, 'Corrected');
        } else {
            assert.equal(ui.phase, 'idle');
            assert.equal(ui.recordForm, null);
            if (mode === 'expired') assert.equal(ui.error, 'STALE_REVIEW');
        }
        assert.equal(calls.length, count);
        ui.invalidate();
    }
});

test('customer history requires a customer balance, valid payment date and safe statement reference', async () => {
    const ask = (role, date, code, day = '2026-01-02') => post('profiles/ask', { ...examples.ask[0].request,
        text: 'قديش إلي عند أحمد؟ وآخر مرة متى دفعلي؟' }, 'csrf', async (_, { headers }) => {
        assert.equal(headers['X-Assistant-Customer-History'], '1');
        const result = response(other.balance);
        result.headers.set('X-Assistant-Customer-History', '1');
        result.headers.set('X-Assistant-Balance-Role', role);
        if (day) result.headers.set('X-Assistant-Shop-Date', day);
        result.headers.set('X-Assistant-Last-Payment', date);
        if (code) result.headers.set('X-Assistant-Customer-Code', code);
        return result;
    }, false, true);
    assert.deepEqual((await ask('customer', '2026-01-02', 'AB%20%2F%2012')).history, { date: '2026-01-02', code: 'AB / 12' });
    assert.deepEqual((await ask('customer', 'none')).history, { date: 'none', code: null });
    await assert.rejects(ask('customer', '2026-01-03'));
    await assert.rejects(ask('customer', 'none', null, null));
    await assert.rejects(ask('vendor', 'none'));
    await assert.rejects(ask('customer', '2026-02-30'));
    await assert.rejects(ask('customer', 'none', '%0A'));
});
