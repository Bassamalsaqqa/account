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
    const ui = workspace({
        enabled: true, profiles: true, company: sale.enabled.company.id, actor: sale.enabled.actor.id,
        labels: { voice: 'Voice' }, ...options,
    }, {
        elapsed: () => elapsed,
        store: { read: async () => null },
        upload: async () => ({ ...other.media_turn.input, operation_ref: sale.prior.operation_ref }),
        send: async (action, body) => {
            calls.push({ action, body });
            const reply = replies[action] ?? example(action.slice(9));
            const card = typeof reply === 'function' ? await reply(body) : structuredClone(reply);
            return { card, time, started: time };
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
    return { ui, calls, replies, focus, advance: ms => { elapsed += ms; } };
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
    assert.match(review, /<bdi dir="ltr" x-text="preview.number"/);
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
