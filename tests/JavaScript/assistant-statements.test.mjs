import assert from 'node:assert/strict';
import test from 'node:test';
import examples from '../../contracts/assistant/statements/v1/examples.json' with { type: 'json' };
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
        store: { read: async () => null },
        async send(action, body) {
            requests.push({ action, body });
            if (action === 'profiles/capabilities') return reply({ company, actor, actions: ['consent'], consent: [], metrics: [] });
            if (action === 'capabilities') throw denied();
            if (action === 'statements/capabilities') {
                if (options.discovery) return options.discovery();
                return reply(structuredClone(capabilities[ar ? 1 : 0].response));
            }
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
