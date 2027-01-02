import assert from 'node:assert/strict';
import test from 'node:test';
import { post } from '../../resources/js/assistant/protocol.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const versions = { protocol_version: 1, staff_report_version: 1 };
const metric = 'payroll.statement';
const company = { id: '01J00000000000000000000001', label: 'Sample Shop' };
const actor = { id: '01J00000000000000000000002', label: 'Demo Reader' };
const employee = { id: '01J00000000000000000000003', label: 'سمر أحمد', code: '0004' };
const other = '01J00000000000000000000004';
const shopDate = '2025-01-02';
const time = shopDate + 'T12:00:00Z';
const reply = card => ({ card, shopDate, started: time, time });
const denied = () => Object.assign(Error('DENIED_WITHOUT_DATA'), { status: 403 });
const headers = { 'Cache-Control': 'private, no-store', 'X-Assistant-Time': time,
    'X-Assistant-Started-At': time, 'X-Assistant-Shop-Date': shopDate };

function response(verb, body) {
    const base = { ...versions, company, actor };
    if (verb === 'capabilities') return { ...base, kind: 'staff_report_capabilities', metrics: [metric] };
    const { request_key, query, party_code, currency, from, to, page } = body;
    if (verb === 'search') return { ...base, kind: 'staff_matches', request_key, query, matches: [employee], more: false };
    const types = ['employee_advance', 'salary_entry', 'salary_payment',
        'employee_advance_reversal', 'salary_entry_reversal', 'salary_payment_reversal'];
    const rows = types.map((type, i) => ({ date: i ? to : from, type, number: '00' + i,
        amount: ['1.00', '0.00', '5.00', '-1.00', '0.00', '-5.00'][i] }));
    return { ...base, kind: 'staff_statement', request_key, metric, party_code, currency, from, to, page,
        party: { id: employee.id, label: employee.label }, timezone: 'UTC', as_of: time, total: 6,
        summary: { salary_outstanding: page === 1 ? '99999999999999.99' : '0.00', advance_outstanding: '8.17' },
        rows: rows.slice((page - 1) * 5, page * 5) };
}

async function setup(options = {}) {
    const cfg = { enabled: true, profiles: true, statements: true, staffReports: true, timezone: 'UTC',
        company: company.id, actor: actor.id, locale: 'ar', baseCurrency: 'ILS', ...options.config };
    const requests = [];
    const ui = workspace(cfg, {
        store: { read: async () => null },
        async send(action, body) {
            if (action === 'profiles/capabilities') return reply({ company, actor, actions: ['consent'], consent: [], metrics: [] });
            if (action === 'capabilities') throw denied();
            if (action === 'statements/capabilities') {
                if (options.tradeDenied) throw denied();
                return reply({ protocol_version: 1, statement_version: 1, kind: 'statement_capabilities',
                    company, actor, metrics: ['customers.statement'] });
            }
            if (!action.startsWith('staff_reports/')) throw Error('unexpected operation');
            const verb = action.split('/')[1];
            requests.push({ verb, body });
            const card = structuredClone(response(verb, body));
            return options.respond ? options.respond(card, verb, body) : reply(card);
        },
    });
    await ui.start();
    ui.chooseStatement(metric);
    return { ui, cfg, requests };
}

async function search(ui) {
    ui.toggleStaffSearch();
    ui.staffQuery = 'سم';
    await ui.searchStaff();
}

test('staff discovery is optional, strictly gated and independent of trade grants', async () => {
    for (const config of [{ staffReports: undefined }, { staffReports: 1 }, { staffReports: 'true' },
        { staffReports: false }, { profiles: false }, { enabled: false }, { statements: false }]) {
        const { ui, requests } = await setup({ config });
        assert.deepEqual(requests, []);
        assert.equal(ui.statementForm, null);
    }
    for (const respond of [() => { throw denied(); }, () => { throw Error('NOT_FOUND'); },
        card => reply({ ...card, metrics: [] }), card => reply({ ...card, staff_report_version: 2 })]) {
        const { ui } = await setup({ respond });
        assert.deepEqual(ui.statementMetrics, ['customers.statement']);
        assert.equal(ui.statementForm, null);
    }
    const { ui, requests } = await setup({ tradeDenied: true });
    assert.deepEqual(ui.statementMetrics, [metric]);
    assert.deepEqual(requests, [{ verb: 'capabilities', body: versions }]);
});

test('closed staff transport rejects extra fields and uses the private statement clock', async () => {
    const { ui, requests } = await setup();
    await search(ui);
    ui.chooseStaff(employee.id);
    await ui.readStatement();
    assert.equal(requests.length, 3);
    for (const { verb, body } of requests) {
        const action = 'staff_reports/' + verb;
        const card = response(verb, body);
        const result = await post(action, body, 'csrf', async (path, options) => {
            assert.equal(path, '/api/assistant/v1/' + action);
            assert.equal(options.cache, 'no-store');
            assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
            assert.deepEqual(JSON.parse(options.body), body);
            return Response.json(card, { headers });
        });
        assert.deepEqual(result, reply(card));
        await assert.rejects(post(action, { ...body, statement_version: 1 }, 'csrf',
            () => assert.fail('invalid body reached transport')), /INVALID_REQUEST/);
        await assert.rejects(post(action, body, 'csrf', async () =>
            Response.json({ ...card, notes: 'private' }, { headers })), /UNVERIFIED/);
    }
});

test('search never chooses a sole match and pins the selected identity on every fresh read', async () => {
    const { ui, requests } = await setup();
    await search(ui);
    assert.deepEqual(ui.staffResults.matches, [employee]);
    ui.chooseStaff(other);
    await ui.readStatement();
    assert.equal(requests.length, 2);
    assert.equal(ui.statementForm.party_code, '');
    ui.chooseStaff(employee.id);
    assert.equal(ui.staffResults, null);
    assert.equal(ui.staffQuery, '');
    assert.equal(ui.statementForm.party_code, '0004');
    await ui.readStatement();
    assert.equal(ui.statementPage.summary.salary_outstanding, '99999999999999.99');
    const pending = ui.readStatement(1);
    assert.equal(ui.statementPage, null);
    await pending;
    assert.deepEqual(ui.statementPage.summary, { salary_outstanding: '0.00', advance_outstanding: '8.17' });
    assert.deepEqual(ui.statementPage.rows.map(row => row.amount), ['-5.00']);
    await ui.readStatement(-1);
    assert.deepEqual(requests.slice(2).map(r => r.body.party_id), [employee.id, employee.id, employee.id]);
    assert.equal(new Set(requests.slice(1).map(r => r.body.request_key)).size, 4);
    assert.deepEqual(ui.lines, []);
    ui.leaveStatement();
    assert.equal(ui.staffChoice, null);
    assert.equal(ui.statementPage, null);
});

test('exact codes preserve leading zeros, invalid inputs never send, empty periods keep both balances', async () => {
    const { ui, requests } = await setup({ config: { locale: 'en' }, respond(card) {
        if (card.kind === 'staff_statement') Object.assign(card, { total: 0, rows: [] });
        return reply(card);
    } });
    ui.toggleStaffSearch();
    for (const query of ['x', ' ab', 'ab ', 'aa\u200b', 'a\u2028b', 'x'.repeat(65)]) {
        ui.staffQuery = query;
        await ui.searchStaff();
        assert.equal(ui.statementProblem, 'staffQuery');
    }
    ui.toggleStaffSearch();
    for (const code of ['', ' 004', '00\u200d4', 'x'.repeat(33)]) {
        ui.statementForm.party_code = code;
        await ui.readStatement();
        assert.equal(ui.statementProblem, 'party_code');
    }
    assert.equal(requests.length, 1);
    ui.statementForm.party_code = employee.code;
    await ui.readStatement();
    assert.equal(requests[1].body.party_id, null);
    assert.equal(requests[1].body.party_code, '0004');
    assert.equal(ui.statementPage.total, 0);
    assert.equal(ui.statementPage.summary.advance_outstanding, '8.17');
});

test('search rejects ambiguous, unrelated, stale or over-disclosing responses', async () => {
    for (const change of [c => c.matches.push({ ...employee, id: other }), c => c.matches.push({ ...employee, code: '0005' }),
        c => c.matches[0].id = actor.id, c => c.matches[0].label = 'Different', c => c.matches[0].phone = '000',
        c => c.matches[0].label += '\u200e', c => c.more = true, c => c.query += 'ر',
        c => c.request_key = crypto.randomUUID(), c => c.company.id = other]) {
        const { ui } = await setup({ respond(card, verb) {
            if (verb === 'search') change(card);
            return reply(card);
        } });
        await search(ui);
        assert.equal(ui.staffResults, null);
        assert.equal(ui.staffChoice, null);
        assert.ok(ui.error);
    }
});

test('typed codes remain bound on retry and cannot follow a reassignment after a rejected page', async () => {
    for (const failure of ['INVALID_REQUEST', 'UNAVAILABLE']) {
        const { ui, requests } = await setup({ respond(card) {
            if (card.page === 2) throw Error(failure);
            return reply(card);
        } });
        ui.statementForm.party_code = employee.code;
        await ui.readStatement();
        assert.equal(requests.at(-1).body.party_id, null);
        await ui.readStatement(1);
        assert.equal(ui.statementPage, null);
        assert.equal(requests.at(-1).body.party_id, employee.id);
        await ui.readStatement();
        if (failure === 'UNAVAILABLE') {
            assert.equal(requests.length, 4);
            assert.equal(requests.at(-1).body.party_id, employee.id);
        } else {
            assert.equal(requests.length, 3);
            assert.equal(ui.statementForm.party_code, '');
        }
    }
});

test('search respects exact prefixes and ascending Unicode code points', async () => {
    for (const [query, codes, valid] of [['Ab', ['ab123'], false], ['سم', ['a1', 'Z1'], false],
        ['سم', ['Z1', 'a1'], true], ['سم', ['\uE001', '𐀀'], true], ['سم', ['𐀀', '\uE001'], false]]) {
        const { ui } = await setup({ respond(card, verb) {
            if (verb === 'search') card.matches = codes.map((code, i) => ({ ...employee, id: i ? other : employee.id, code }));
            return reply(card);
        } });
        ui.toggleStaffSearch();
        ui.staffQuery = query;
        await ui.searchStaff();
        assert.equal(Boolean(ui.staffResults), valid);
    }
});

test('employee, filters, freshness, signed amounts and page boundaries must all agree', async () => {
    for (const change of [c => c.party.id = other, c => c.party.label += ' Smith', c => c.party_code = '4',
        c => c.actor.id = other, c => c.currency = 'USD', c => c.timezone = 'Asia/Hebron',
        c => c.as_of = '2025-01-02T11:59:59Z', c => c.summary = null, c => c.summary.salary_outstanding = '-0.01',
        c => c.rows.reverse(), c => c.rows.pop(), c => c.rows[0].amount = '0.00', c => c.rows[1].amount = '-0.00',
        c => c.rows[3].amount = '1.00', c => c.rows[2].amount = '-1.00', c => c.rows[1].amount = '01.00',
        c => c.rows[1].number += '\u200b', c => c.rows[2].balance = '0.00']) {
        const { ui } = await setup({ respond(card, verb) {
            if (verb === 'read') change(card);
            return reply(card);
        } });
        await search(ui);
        ui.chooseStaff(employee.id);
        await ui.readStatement();
        assert.equal(ui.statementPage, null);
        assert.equal(ui.staffChoice, null);
        assert.ok(ui.error);
    }
    for (const patch of [{ rows: [], total: 5 }, { party: { id: other, label: employee.label } },
        { party: { id: employee.id, label: 'Changed' } }]) {
        const { ui } = await setup({ respond(card) {
            if (card.page === 2) Object.assign(card, patch);
            return reply(card);
        } });
        ui.statementForm.party_code = employee.code;
        await ui.readStatement();
        assert.ok(ui.statementPage);
        await ui.readStatement(1);
        assert.equal(ui.statementPage, null);
        assert.ok(ui.error);
    }
});

test('edits, revocation, close and scope changes discard late matches and payroll pages', async () => {
    for (const verb of ['search', 'read']) {
        for (const mode of ['edit', 'reset', 'close', 'company', 'switch', 'denied']) {
            let finish;
            const { ui, cfg } = await setup({ respond(card, action) {
                if (verb !== action) return reply(card);
                return new Promise((resolve, reject) => {
                    finish = () => mode === 'denied' ? reject(denied()) : resolve(reply(card));
                });
            } });
            ui.detach = () => {};
            ui.statementForm.party_code = employee.code;
            const pending = verb === 'search' ? search(ui) : ui.readStatement();
            if (mode === 'edit') ui.clearStatementPage(true);
            if (mode === 'reset') ui.resetStatements();
            if (mode === 'close') ui.close();
            if (mode === 'company') cfg.company = other;
            if (mode === 'switch') cfg.staffReports = false;
            finish();
            await pending;
            assert.equal(ui.statementPage, null);
            assert.equal(ui.staffResults, null);
            if (mode !== 'edit') assert.equal(ui.statementForm, null);
        }
    }
});
