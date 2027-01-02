import assert from 'node:assert/strict';
import test from 'node:test';
import examples from '../../contracts/assistant/statements/v1/examples.json' with { type: 'json' };
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { post, validStatement } from '../../resources/js/assistant/protocol.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const { capabilities, read } = examples;
const time = '2025-01-02T12:00:00Z';
const shopDate = '2025-01-02';
const reply = card => ({ card, shopDate, started: time, time: card.as_of ?? time });
const denied = () => Object.assign(Error('DENIED_WITHOUT_DATA'), { status: 403 });

async function setup(index = 0, options = {}) {
    const { company, actor, metric, timezone, party_code, currency, from, to } = read[index].response;
    const ar = metric === 'vendors.statement';
    const cfg = { enabled: true, profiles: true, statements: true, baseCurrency: 'ILS', timezone,
        locale: ar ? 'ar' : 'en', company: company.id, actor: actor.id, ...options.config };
    const requests = [];
    const ui = workspace(cfg, {
        sharingStore: options.sharingStore, elapsed: options.elapsed,
        store: { read: async () => null },
        async send(action, body) {
            requests.push({ action, body });
            if (action === 'profiles/capabilities') return reply({ company, actor, actions: ['consent'], consent: [], metrics: [] });
            if (action === 'capabilities') throw denied();
            if (action === 'statements/capabilities') {
                if (options.discovery) return options.discovery();
                return reply(structuredClone(capabilities[ar ? 1 : 0].response));
            }
            if (action.startsWith('sharing/')) return options.sharing(action.slice(8), body);
            if (action !== 'statements/read') throw Error('unexpected operation');
            const result = reply(structuredClone(read[index === 0 ? body.page - 1 : index].response));
            result.card.request_key = body.request_key;
            return options.respond ? options.respond(result, body) : result;
        },
    });
    await ui.start();
    ui.chooseStatement(metric);
    const defaults = { ...ui.statementForm };
    if (ui.statementForm) Object.assign(ui.statementForm, { party_code, currency, from, to });
    return { ui, cfg, requests, defaults };
}

test('closed statement transport enforces the pinned conditional schemas, CSRF and shop day', async () => {
    for (const [verb, cases] of Object.entries(examples)) {
        for (const { request, response } of cases) {
            const result = await post('statements/' + verb, request, 'csrf', async (path, options) => {
                assert.equal(path, '/api/assistant/v1/statements/' + verb);
                assert.equal(options.cache, 'no-store');
                assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
                assert.deepEqual(JSON.parse(options.body), request);
                return Response.json(response, { headers: { 'Cache-Control': 'private, no-store',
                    'X-Assistant-Time': response.as_of ?? time, 'X-Assistant-Started-At': time, 'X-Assistant-Shop-Date': shopDate } });
            });
            assert.equal(result.shopDate, shopDate);
            assert.deepEqual(result.card, response);
        }
    }
    for (const patch of [{ page: 2 }, { page: 10001 }, { party_code: ' 001' }, { currency: 'usd' }, { extra: true }]) {
        assert.equal(validStatement({ ...read[0].request, ...patch }, 'ReadRequest'), false);
    }
    const empty = read.find(({ response }) => response.summary === null).response;
    assert.equal(validStatement(empty, 'Statement'), true);
    assert.equal(validStatement({ ...empty, total: 1 }, 'Statement'), false);
    assert.equal(validStatement({ ...empty, rows: read[0].response.rows }, 'Statement'), false);
    for (const index of [0, 2]) {
        const bad = structuredClone(read[index].response);
        bad.rows[0].type = index ? 'invoice' : 'purchase';
        assert.equal(validStatement(bad, 'Statement'), false);
    }
    await assert.rejects(post('statements/read', read[0].request, 'csrf', async () =>
        Response.json(read[0].response, { headers: { 'Cache-Control': 'no-store',
            'X-Assistant-Time': time, 'X-Assistant-Started-At': time } })), /UNVERIFIED/);
});

test('disabled, empty, incompatible and denied discovery leave legacy privacy available', async () => {
    for (const options of [{ config: { statements: false } }, { discovery: () => reply({ ...capabilities[0].response, metrics: [] }) },
        { discovery: () => reply({ ...capabilities[0].response, statement_version: 2 }) },
        { discovery: () => { throw denied(); } }, { discovery: () => { throw Error('NOT_FOUND'); } }]) {
        const { ui, requests } = await setup(0, options);
        assert.equal(ui.phase, 'idle');
        assert.equal(ui.supports('consent'), true);
        assert.deepEqual(ui.statementMetrics, []);
        assert.equal(ui.statementForm, null);
        if (options.config) assert.ok(!requests.some(r => r.action.startsWith('statements/')));
    }
});

test('English customer and Arabic supplier reads preserve identifiers, direction, empty and carry cases', async () => {
    for (const index of [0, 2, 3, 4, 5]) {
        const { ui, requests, defaults } = await setup(index);
        const { request, response } = read[index];
        assert.deepEqual(defaults, { metric: request.metric, from: '2025-01-01', to: shopDate, currency: 'ILS', party_code: '' });
        await ui.readStatement();
        const { body } = requests.at(-1);
        assert.deepEqual(body, { ...request, request_key: body.request_key });
        assert.deepEqual(ui.statementPage, { ...response, request_key: body.request_key });
        assert.equal(ui.lines.length, 0);
        ui.leaveStatement();
        assert.equal(ui.statementPage, null);
        assert.equal(ui.statementForm, null);
        if (index === 2) {
            ui.chooseStatement('customers.statement');
            assert.equal(ui.statementForm, null);
        }
    }
});

test('new page reads pin identity both ways and never merge balances across reads', async () => {
    const { ui, requests } = await setup(0, { respond(result, body) {
        if (body.page === 2) {
            Object.assign(result.card.summary, { opening: '-6.00', closing: '-10.75' });
            result.card.rows[0].balance = '-10.75';
        }
        return result;
    } });
    await ui.readStatement();
    const first = ui.statementPage;
    await ui.readStatement(1);
    assert.equal(ui.statementPage.rows.length, 1);
    assert.equal(ui.statementPage.summary.closing, '-10.75');
    assert.equal(ui.statementPage.as_of, read[1].response.as_of);
    await ui.readStatement(-1);
    assert.equal(ui.statementPage.rows.length, 5);
    const bodies = requests.slice(-3).map(r => r.body);
    assert.deepEqual(bodies.map(b => b.party_id), [null, first.party.id, first.party.id]);
    assert.equal(new Set(bodies.map(b => b.request_key)).size, 3);
});

test('invalid periods, padded codes and malformed currencies fail before sending', async () => {
    for (const [field, value] of [['party_code', '001 '], ['party_code', 'A\u200f'], ['currency', 'UsD'],
        ['from', '2024-02-30'], ['to', '2025-01-01'], ['to', '2025-01-03'], ['to', '2023-12-31']]) {
        const { ui, requests } = await setup();
        ui.statementForm[field] = value;
        await ui.readStatement();
        assert.ok(ui.statementProblem);
        assert.ok(!requests.some(r => r.action === 'statements/read'));
    }
});

test('reject scope, freshness, filter, row and arithmetic mismatches before disclosure', async () => {
    for (const change of [
        c => c.actor.id = c.party.id, c => c.company.id = c.party.id, c => c.party.id = c.actor.id,
        c => c.request_key = crypto.randomUUID(), c => c.party_code += '0', c => c.currency = 'USD',
        c => c.from = '2024-01-02', c => c.to = '2024-12-30', c => c.page = 2, c => c.timezone = 'UTC',
        c => c.as_of = '2024-12-31T23:59:59Z', c => c.as_of = '2025-01-02T13:00:00Z',
        c => c.rows.pop(), c => c.rows.reverse(), c => c.rows[0].balance = '95.26',
        c => c.summary.closing = '9.75', c => c.rows[0].credit = '-0.00', c => c.summary = null,
    ]) {
        const { ui } = await setup(0, { respond(result) { change(result.card); return result; } });
        await ui.readStatement();
        assert.equal(ui.statementPage, null);
        assert.ok(ui.error);
    }
    const { ui } = await setup(2, { respond(result) { result.card.summary.closing = '5.50'; return result; } });
    await ui.readStatement();
    assert.equal(ui.statementPage, null);
});

test('reassigned codes, revocation and late responses cannot restore a previous page', async () => {
    for (const mode of ['reassigned', 'revoked', 'switch', 'close', 'invalidate']) {
        let release;
        const { ui, cfg } = await setup(0, { respond(result, body) {
            if (body.page === 1) return result;
            if (mode === 'revoked') throw denied();
            if (mode === 'reassigned') {
                result.card.party.id = read[2].response.party.id;
                return result;
            }
            return new Promise(resolve => { release = () => resolve(result); });
        } });
        ui.detach = () => {};
        await ui.readStatement();
        assert.ok(ui.statementPage);
        const pending = ui.readStatement(1);
        assert.equal(ui.statementPage, null);
        if (mode === 'switch') cfg.company = read[2].response.company.id;
        if (mode === 'close') ui.close();
        if (mode === 'invalidate') ui.invalidate();
        release?.();
        await pending;
        assert.equal(ui.statementPage, null);
        if (mode !== 'reassigned') {
            assert.equal(ui.statementForm, null);
            assert.deepEqual(ui.statementMetrics, []);
        }
    }
});

test('going offline clears the statement without disabling unrelated controls on late completion', async () => {
    for (const rejected of [false, true]) {
        let release;
        const { ui } = await setup(0, { respond: result => new Promise((resolve, reject) => {
            release = () => rejected ? reject(Error('UNAVAILABLE')) : resolve(result);
        }) });
        const pending = ui.readStatement();
        ui.resetStatements();
        release();
        await pending;
        assert.equal(ui.statementPage, null);
        assert.equal(ui.phase, 'idle');
        assert.equal(ui.error, '');
    }
});

test('changed account or shop invalidates discovery before transmitting the party code', async () => {
    for (const key of ['actor', 'company']) {
        const { ui, cfg, requests } = await setup();
        cfg[key] = read[2].response[key].id;
        await ui.readStatement();
        assert.equal(ui.phase, 'blocked');
        assert.equal(ui.statementForm, null);
        assert.ok(!requests.some(r => r.action === 'statements/read'));
    }
});

test('a one-cent mismatch above safe integer range is rejected without rounding', async () => {
    for (const closing of ['99999999999999.99', '99999999999999.98']) {
        const { ui } = await setup(5, { respond(result) {
            Object.assign(result.card.summary, { opening: '99999999999999.99', closing });
            return result;
        } });
        await ui.readStatement();
        assert.equal(!!ui.statementPage, closing.endsWith('.99'));
    }
});

test('sharing stays local until explicit read and offers only the verified customer and period', async () => {
    for (const [locale, message] of [['ar', 'ابعت كشف الحساب لزبوني'], ['en', 'Send my customer a statement to Pat'],
        ['en', 'Please resend the customer statement to pat@example.com'],
        ['ar', 'أرسل بياناً لحساب الزبون إلى أحمد'], ['ar', 'ارسل بيان حساب الزبون إلى أحمد'],
        ['en', 'Please deliver my customer statement to pat@example.com'], ['ar', 'حول كشف حساب الزبون إلى أحمد']]) {
        const { ui, requests, cfg } = await setup(0, { config: { locale, statementReview: '/customers/RECORD_ID/statement' } });
        const form = { ...ui.statementForm };
        ui.leaveStatement();
        ui.actions = ['sale'];
        ui.message = message;
        const before = requests.length;
        await ui.sendMessage();
        assert.equal(requests.length, before);
        assert.equal(ui.message, '');
        assert.equal(ui.statementForm.party_code, '');
        assert.equal(ui.statementReviewUrl(), '');
        Object.assign(ui.statementForm, form);
        await ui.readStatement();
        assert.equal(requests.length, before + 1);
        assert.equal(requests.at(-1).action, 'statements/read');
        assert.equal(ui.statementReviewUrl(), '/customers/' + read[0].response.party.id
            + '/statement?from=' + form.from + '&to=' + form.to);
        ui.statementForm.to = '';
        assert.equal(ui.statementReviewUrl(), '');
        ui.statementForm.to = form.to;
        cfg.actor = 'different';
        assert.equal(ui.statementReviewUrl(), '');
        ui.leaveStatement();
        assert.equal(ui.sharingStatement, false);
    }
});

test('no sharing grant or missing statement access keeps the request local and ordinary reads unchanged', async () => {
    for (const config of [{}, { statements: false, statementReview: '/customers/RECORD_ID/statement' }]) {
        const { ui, requests } = await setup(0, { config });
        if (ui.statementForm) {
            await ui.readStatement();
            assert.equal(ui.statementReviewUrl(), '');
            ui.leaveStatement();
        }
        ui.actions = ['sale'];
        ui.message = 'Share a customer statement with Pat';
        const before = requests.length;
        await ui.sendMessage();
        assert.equal(ui.error, 'share_guidance');
        assert.equal(ui.statementForm, null);
        assert.equal(requests.length, before);
    }
});

test('an ordinary statement question does not start a sharing review', async () => {
    for (const [locale, question] of [['en', 'Whats my customer statement balance?'], ['ar', 'لدي سؤال حول كشف حساب الزبون'],
        ['ar', 'حول كشف حساب الزبون، كم الرصيد؟'], ['en', 'How do I send a customer statement?']]) {
        const { ui, requests } = await setup(0, { config: { locale, statementReview: '/customers/RECORD_ID/statement' } });
        ui.leaveStatement();
        ui.actions = ['sale'];
        ui.message = question;
        const before = requests.length;
        await ui.sendMessage();
        assert.equal(ui.sharingStatement, false);
        assert.equal(ui.statementForm?.metric, 'customers.statement');
        assert.equal(requests.length, before);
    }
});

test('unknown statement wording cannot leak a recipient to chat', async () => {
    const { ui, requests } = await setup();
    ui.leaveStatement();
    ui.actions = ['sale'];
    const before = requests.length;
    ui.message = 'Route my customer statement via Pat at pat@example.com';
    await ui.sendMessage();
    assert.equal(requests.length, before);
    assert.equal(ui.sharingStatement, false);
});

test('noncustomer share requests never transmit a recipient or select a customer', async () => {
    for (const [locale, message] of [
        ['en', 'Email my bank statement to pat@example.com'], ['ar', 'أرسل كشف البنك إلى أحمد'],
        ['en', 'Share my supplier statement with Pat'], ['ar', 'ابعث كشف المورد للزبون'],
        ['en', 'Send my credit union statement to Pat'], ['en', 'Please resend the statement to pat@example.com'],
        ['en', 'Forward my employee statement'], ['ar', 'أعد إرسال بيان حساب الموظف'],
    ]) {
        const { ui, requests } = await setup(0, { config: { locale, statementReview: '/customers/RECORD_ID/statement' } });
        ui.leaveStatement();
        ui.actions = ['sale'];
        const before = requests.length;
        ui.message = message;
        await ui.sendMessage();
        assert.equal(requests.length, before);
        assert.equal(ui.error, 'share_guidance');
        assert.equal(ui.statementForm, null);
        assert.equal(ui.sharingStatement, false);
    }
});

test('Arabic account details stay distinct from statements and sharing stays local', async () => {
    for (const message of ['كيف أعدل بيانات الحساب؟', 'اعرض بيانات حساب الزبون', 'أرسل بيانات حساب الزبون إلى أحمد', 'يرجى تحويل بيانات حساب الزبون إلى أحمد']) {
        const { ui, requests } = await setup(0, { config: { locale: 'ar', statementReview: '/customers/RECORD_ID/statement' } });
        ui.leaveStatement();
        ui.actions = ['sale'];
        ui.message = message;
        const before = requests.length;
        await ui.sendMessage();
        assert.ok(!ui.statementForm);
        if (message.includes('إلى أحمد')) {
            assert.equal(requests.length, before);
            assert.equal(ui.error, 'share_guidance');
        } else {
            assert.equal(requests.length, before + 1);
        }
    }
});

const { company, actor, party, party_code, from, to, currency } = read[0].response;
const versions = { protocol_version: 1, sharing_version: 1 };
const scope = { channel: 'synthetic_whatsapp', scope: 'all_currencies' };
const reviewBody = { ...versions, ...scope, request_key: crypto.randomUUID(), party_id: party.id, party_code, from, to };
const frozen = body => ({ ...body, company, actor, party, kind: 'sharing_review',
    share_id: '01J00000000000000000000009', recipient: '•••• 1234', locale: 'ar',
    issued_at: time, expires_at: '2025-01-03T12:00:00Z', review_expires_at: '2025-01-02T12:05:00Z',
    review_digest: 'sha256:' + 'a'.repeat(64), currencies: [
        { currency, opening: '-1.00', debits: '0.00', credits: '0.00', closing: '-1.00', rows: [] },
        { currency: 'USD', opening: '9007199254740992.00', debits: '0.01', credits: '0.00', closing: '9007199254740992.01',
            rows: [{ number: 'A1', date: from, debit: '0.01', credit: '0.00', balance: '9007199254740992.01' }] },
    ] });
const receipt = ({ approved, ...body }, simulated = true) => ({ ...body, company, actor, kind: 'sharing_receipt',
    state: simulated ? 'simulated' : 'not_simulated', simulated_at: simulated ? time : null });

test('sharing transport closes request and response shapes and verifies all frozen rows exactly', async () => {
    const send = (verb, body, card) => post('sharing/' + verb, body, 'csrf', async (path, options) => {
        assert.equal(path, '/api/assistant/v1/sharing/' + verb);
        assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
        assert.deepEqual(JSON.parse(options.body), body);
        return Response.json(card, { headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time } });
    });
    const card = frozen(reviewBody);
    await send('capabilities', versions, { ...versions, company, actor, available: true, kind: 'sharing_capabilities' });
    await send('review', reviewBody, card);
    for (const patch of [{ party_id: null }, { password: 'x' }, { scope: 'USD' }, { channel: 'whatsapp' }]) {
        await assert.rejects(send('review', { ...reviewBody, ...patch }, card), /INVALID_REQUEST/);
    }
    for (const change of [
        value => delete value.party_id, value => value.party_code = 'OTHER', value => value.url = 'unexpected',
        value => value.recipient = '123456789', value => value.review_expires_at = '2025-01-02T12:05:01Z',
        value => value.currencies.reverse(), value => value.currencies[0].credits = '-0.00',
        value => value.currencies[1].rows[0].balance = '9007199254740992.00',
        value => value.currencies[1].rows[0].date = shopDate,
        value => value.currencies[1].rows = Array(101).fill(value.currencies[1].rows[0]),
    ]) {
        const bad = structuredClone(card);
        change(bad);
        await assert.rejects(send('review', reviewBody, bad), /UNVERIFIED/);
    }
    const status = { ...versions, ...scope, request_key: crypto.randomUUID(), review_ref: card.request_key,
        share_id: card.share_id, review_digest: card.review_digest };
    const approval = { ...status, approved: true };
    await send('approve', approval, receipt(status));
    await send('status', status, receipt(status, false));
    await assert.rejects(send('status', approval, receipt(status)), /INVALID_REQUEST/);
    await send('approve', approval, receipt(status, false));
    await assert.rejects(send('approve', approval, { ...receipt(status, false), simulated_at: time }), /UNVERIFIED/);
    await assert.rejects(send('status', status, { ...receipt(status), request_key: crypto.randomUUID() }), /UNVERIFIED/);
});

function proofStore() {
    return {
        read() { return this.saved; },
        save(value) { this.saved = structuredClone(value); },
        forget(value) { assert.deepEqual(value, this.saved); this.saved = null; },
    };
}

async function sharingSetup(sharingStore = proofStore(), respond, elapsed, refuseReview, reread) {
    const result = await setup(0, { config: { sharing: true, statementReview: '/customers/RECORD_ID/statement' },
        sharingStore, elapsed, respond: reread, async sharing(verb, body) {
            if (verb === 'capabilities') return reply({ ...versions, company, actor, kind: 'sharing_capabilities', available: true });
            if (verb === 'review' && refuseReview) throw denied();
            if (verb === 'review') return reply(frozen(body));
            assert.equal((await sharingStore.read()).status.request_key, body.request_key);
            return respond ? respond(verb, body) : reply(receipt(body));
        } });
    const { ui } = result;
    ui.leaveStatement();
    ui.actions = ['sale'];
    ui.message = 'أرسل كشف حساب الزبون';
    await ui.sendMessage();
    Object.assign(ui.statementForm, { party_code, currency, from, to });
    await ui.readStatement();
    return result;
}

test('share intent and reading a page do not opt in or approve the all-currency simulation', async () => {
    const { ui, requests } = await sharingSetup();
    assert.ok(ui.statementReviewUrl());
    assert.equal(requests.at(-1).action, 'statements/read');
    await ui.reviewSharing();
    assert.equal(ui.sharingReview.currencies.length, 2);
    const review = requests.at(-1);
    assert.equal(review.action, 'sharing/review');
    await Promise.all([ui.approveSharing(), ui.approveSharing()]);
    assert.equal(ui.sharingOutcome, 'simulated');
    assert.equal(requests.filter(request => request.action === 'sharing/approve').length, 1);
    assert.equal(requests.at(-1).body.review_ref, review.body.request_key);
    assert.notEqual(requests.at(-1).body.request_key, review.body.request_key);
});

test('uncertain approval survives restart, 404 and mismatched receipts until matching locked absence', async () => {
    const store = proofStore();
    const first = await sharingSetup(store, () => { throw Error('UNAVAILABLE'); });
    await first.ui.reviewSharing();
    await first.ui.approveSharing();
    assert.ok(first.ui.sharingPending);
    assert.deepEqual(Object.keys(store.saved.status).sort(), ['channel', 'protocol_version', 'request_key', 'review_digest',
        'review_ref', 'scope', 'share_id', 'sharing_version']);
    first.ui.invalidate();
    let lookups = 0;
    const { ui, requests } = await sharingSetup(store, (verb, body) => {
        if (++lookups === 1) throw Object.assign(Error('NOT_FOUND'), { status: 404 });
        if (lookups === 2) return reply({ ...receipt(body), review_ref: crypto.randomUUID() });
        return reply(receipt(body, false));
    });
    await ui.reviewSharing();
    await ui.approveSharing();
    const proof = structuredClone(store.saved);
    for (let i = 0; i < 3; i++) {
        assert.deepEqual(store.saved, proof);
        assert.ok(ui.sharingPending);
        await ui.lookupSharing();
        assert.deepEqual(requests.at(-1), { action: 'sharing/status', body: proof.status });
    }
    assert.equal(store.saved, null);
    assert.equal(ui.sharingOutcome, 'not_simulated');
    assert.equal(requests.some(request => request.action === 'sharing/approve'), false);
});

test('changed inputs, scope, expiry, edited review and failed storage block approval', async () => {
    for (const mode of ['input', 'actor', 'expiry', 'edited', 'storage', 'clear']) {
        let tick = 0;
        const store = proofStore();
        const { ui, cfg, requests } = await sharingSetup(store, undefined, () => tick);
        await ui.reviewSharing();
        assert.ok(ui.sharingReview);
        if (mode === 'input') ui.statementForm.currency = 'USD';
        if (mode === 'actor') cfg.actor = party.id;
        if (mode === 'expiry') tick = 300000;
        if (mode === 'edited') ui.sharingReview.recipient = '•••• 5678';
        if (mode === 'storage') store.save = () => { throw Error('storage'); };
        if (mode === 'clear') ui.clearStatementPage();
        await ui.approveSharing();
        assert.equal(ui.sharingReview, null);
        assert.equal(requests.at(-1).action, 'sharing/review');
    }
});

test('a scope change while saving prevents dispatch and leaves only recoverable proof', async () => {
    const store = proofStore();
    const { ui, cfg, requests } = await sharingSetup(store);
    await ui.reviewSharing();
    store.save = value => {
        store.saved = structuredClone(value);
        cfg.company = party.id;
    };
    await ui.approveSharing();
    assert.ok(store.saved);
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.statementPage, null);
    assert.equal(ui.sharingReview, null);
    assert.equal(ui.sharingPending, false);
    assert.equal(requests.at(-1).action, 'sharing/review');
});

test('ordinary customer statement stays local to the statements profile even with the simulation flag', async () => {
    const { ui, requests } = await setup(0, { config: { sharing: true, statementReview: '/customers/RECORD_ID/statement' } });
    await ui.readStatement();
    await ui.discoverSharing();
    await ui.reviewSharing();
    assert.ok(ui.statementPage);
    assert.equal(requests.some(request => request.action.startsWith('sharing/')), false);
});

test('encrypted recovery reopens only the saved status request and clears a verified simulation', async () => {
    const entries = new Map();
    const storage = {
        get length() { return entries.size; },
        key: index => [...entries.keys()][index],
        getItem: key => entries.get(key) ?? null,
        setItem: (key, value) => entries.set(key, value),
        removeItem: key => entries.delete(key),
    };
    const secret = btoa('x'.repeat(32));
    const reopen = () => recoveryStore(secret, storage, 'assistant.web.sharing.v1');
    const first = await sharingSetup(reopen(), () => { throw Error('UNAVAILABLE'); });
    await first.ui.reviewSharing();
    await first.ui.approveSharing();
    assert.equal(entries.size, 1);
    const proof = await reopen().read();
    assert.ok(proof.status.request_key);
    assert.equal(JSON.stringify([...entries]).includes(proof.status.request_key), false);
    const { ui, requests } = await sharingSetup(reopen());
    assert.ok(ui.sharingPending);
    await ui.lookupSharing();
    assert.deepEqual(requests.at(-1), { action: 'sharing/status', body: proof.status });
    assert.equal(ui.sharingOutcome, 'simulated');
    assert.equal(entries.size, 0);
});

test('an unreadable sharing proof remains protected while another tab’s attempt can be checked', async () => {
    const store = proofStore();
    const first = await sharingSetup(store, () => { throw Error('UNAVAILABLE'); });
    await first.ui.reviewSharing();
    await first.ui.approveSharing();
    const damaged = { saved: null, damaged: true, position: 1 };
    store.browse = async (_, direction) => direction === 1
        ? { saved: store.saved, position: 2, count: 2 } : { ...damaged, count: store.saved ? 2 : 1 };
    const { ui, requests } = await sharingSetup(store);
    assert.ok(ui.sharingDamaged && ui.sharingPending);
    await ui.lookupSharing();
    assert.equal(requests.some(r => r.action === 'sharing/status'), false);
    await ui.moveSharing(1);
    assert.equal(ui.sharingPosition, 2);
    await ui.lookupSharing();
    assert.equal(ui.sharingOutcome, 'simulated');
    assert.ok(ui.sharingDamaged && ui.sharingPending && !ui.canReviewSharing());
    assert.equal(ui.sharingCount, 1);
});

test('the next unresolved sharing attempt never inherits a completed receipt', async () => {
    const store = proofStore();
    const first = await sharingSetup(store, () => { throw Error('UNAVAILABLE'); });
    await first.ui.reviewSharing();
    await first.ui.approveSharing();
    const key = crypto.randomUUID();
    const next = { ...store.saved, client_event_id: key, status: { ...store.saved.status, request_key: key } };
    store.forget = () => { store.saved = next; };
    const { ui } = await sharingSetup(store, (_, body) => {
        if (body.request_key === key) throw Error('UNAVAILABLE');
        return reply(receipt(body));
    });
    await ui.lookupSharing();
    assert.equal(ui.sharingOutcome, 'simulated');
    ui.showSharingPending();
    assert.equal(ui.sharingOutcome, '');
    await ui.lookupSharing();
    assert.ok(ui.sharingPending && !ui.sharingOutcome);
    assert.deepEqual(store.saved, next);
});

test('optional simulation refusal retains only a freshly authorized identical statement', async () => {
    for (const mode of ['unchanged', 'revoked', 'renamed']) {
        let reads = 0;
        const { ui, requests } = await sharingSetup(undefined, undefined, undefined, true, result => {
            if (++reads > 1) {
                if (mode === 'revoked') throw denied();
                if (mode === 'renamed') result.card.party.label += ' changed';
            }
            return result;
        });
        const original = ui.statementPage;
        await ui.reviewSharing();
        assert.equal(requests.at(-1).action, 'statements/read');
        assert.equal(requests.at(-1).body.party_id, original.party.id);
        assert.notEqual(requests.at(-1).body.request_key, original.request_key);
        assert.equal(ui.sharingReview, null);
        if (mode === 'unchanged') {
            assert.equal(ui.statementPage.party.id, original.party.id);
            assert.equal(ui.sharingOutcome, 'unavailable');
            assert.equal(ui.canReviewSharing(), false);
        } else {
            assert.equal(ui.statementPage, null);
            assert.equal(ui.phase, 'blocked');
        }
    }
});

test('cancel closes only the reviewed simulation and keeps the read-only statement', async () => {
    const store = proofStore();
    const { ui, requests } = await sharingSetup(store, (verb, body) => {
        assert.equal(verb, 'status');
        assert.ok(!('approved' in body));
        return reply(receipt(body, false));
    });
    const page = structuredClone(ui.statementPage);
    await ui.reviewSharing();
    const ref = ui.sharingReview.request_key;
    await Promise.all([ui.cancelSharing(), ui.approveSharing()]);
    assert.equal(ui.sharingReview, null);
    assert.equal(ui.sharingOutcome, 'not_simulated');
    assert.equal(ui.sharingPending, false);
    assert.equal(store.saved, null);
    assert.deepEqual(ui.statementPage, page);
    assert.equal(requests.at(-1).body.review_ref, ref);
    assert.ok(!requests.some(r => r.action === 'sharing/approve'));
});

test('a lost cancel acknowledgement can only retry status with the original proof', async () => {
    const store = proofStore();
    let first = true;
    const { ui, requests } = await sharingSetup(store, (verb, body) => {
        assert.equal(verb, 'status');
        if (first) { first = false; throw Error('UNAVAILABLE'); }
        return reply(receipt(body, false));
    });
    await ui.reviewSharing();
    await ui.cancelSharing();
    assert.ok(ui.sharingPending);
    const proof = structuredClone(store.saved.status);
    await ui.approveSharing();
    await ui.lookupSharing();
    assert.equal(ui.sharingOutcome, 'not_simulated');
    assert.deepEqual(requests.slice(-2).map(r => r.body), [proof, proof]);
    assert.ok(!requests.some(r => r.action === 'sharing/approve'));
});

test('a fresh customer answer carries the exact identity and previous shop month into a read only', async t => {
    const original = globalThis.document;
    const page = globalThis.document = new EventTarget();
    t.after(() => {
        if (original === undefined) delete globalThis.document;
        else globalThis.document = original;
    });
    for (const reason of ['fresh', 'expired', 'interrupted', 'refresh-hidden', 'refresh-expired']) {
        let elapsed = 0, loaded = false;
        const { ui, requests } = await setup(0, { elapsed: () => elapsed,
            discovery() {
                if (loaded && reason === 'refresh-hidden') {
                    page.hidden = true;
                    page.dispatchEvent(new Event('visibilitychange'));
                    page.hidden = false;
                }
                if (loaded && reason === 'refresh-expired') elapsed = 1_200_000;
                loaded = true;
                return reply(structuredClone(capabilities[0].response));
            },
            config: { statementReview: '/customers/RECORD_ID/statement' },
            respond(result, body) {
                Object.assign(result.card, { from: body.from, summary: null, rows: [], total: 0 });
                return result;
            } });
        ui.leaveStatement();
        ui.actions = ['record.balance'];
        const { company, actor, party, currency, party_code } = read[0].response;
        const answer = { protocol_version: 1, card_version: 1, kind: 'answer', metric: 'record.balance',
            company, actor, record: party, currency, as_of: time, balance: '12.00', direction: 'owed_to_shop' };
        ui.profile.actions = ['ask'];
        ui.balanceEnabled = true;
        ui.statementDate = '2024-12-31'; // Discovery predated the new shop month.
        const ask = 'قديش إلي عند أحمد؟ وآخر مرة متى دفعلي؟';
        ui.init();
        ui.profileCall = async () => {
            if (reason === 'interrupted') {
                page.hidden = true;
                page.dispatchEvent(new Event('visibilitychange'));
                page.hidden = false;
            }
            return { card: answer, time, history: { date: '2024-12-28', code: party_code } };
        };
        ui.message = ask;
        await ui.sendMessage();
        assert.equal(ui.lines.at(-1)?.payment, '2024-12-28');
        if (reason === 'expired') elapsed = 1_200_000;
        ui.message = 'طيب ابعتله كشف الشهر الماضي.';
        await ui.sendMessage();
        if (reason !== 'fresh') {
            assert.ok(!requests.some(r => r.action === 'statements/read'), reason);
            assert.equal(ui.error, 'share_guidance');
            assert.equal(ui.statementForm, null);
            continue;
        }
        assert.equal(requests.at(-1).action, 'statements/read');
        const { party_id, from, to } = requests.at(-1).body;
        assert.deepEqual([party_id, from, to], [party.id, '2024-12-01', '2024-12-31']);
        assert.equal(ui.statementPage?.party.id, party.id);
        assert.equal(ui.sharingReview, null);
    }
});

test('Palestinian correction closes the review, removes the previous identity and never transfers approval', async () => {
    const { ui, requests } = await sharingSetup(proofStore(), (_, body) => reply(receipt(body, false)));
    ui.customerConversation = true;
    await ui.reviewSharing();
    ui.customerPrompt = 'لا استنى، قصدي أحمد تبع المكتبة.';
    await ui.reviseStatement();
    assert.equal(requests.at(-1).action, 'sharing/status');
    assert.equal(ui.statementPage, null);
    assert.equal(ui.statementForm.party_code, '');
    assert.equal(ui.sharingStatement, false);
    assert.equal(ui.sharingReview, null);
    ui.customerPrompt = 'خلص بس ورجيني الكشف بدون ما تبعته.';
    await ui.reviseStatement();
    assert.equal(ui.statementProblem, 'party_code');
    assert.ok(!requests.some(r => r.action === 'sharing/approve'));
});

test('failed cancellation storage keeps the review retryable but disallows approval', async () => {
    const store = proofStore();
    const save = store.save;
    const { ui, requests } = await sharingSetup(store, (_, body) => reply(receipt(body, false)));
    await ui.reviewSharing();
    const ref = ui.sharingReview.request_key;
    store.save = () => { throw Error('storage'); };
    await ui.cancelSharing();
    assert.equal(ui.sharingReview.request_key, ref);
    await ui.approveSharing();
    assert.equal(requests.at(-1).action, 'sharing/review');
    store.save = save;
    await ui.cancelSharing();
    assert.equal(requests.at(-1).body.review_ref, ref);
    assert.equal(ui.sharingOutcome, 'not_simulated');
});
