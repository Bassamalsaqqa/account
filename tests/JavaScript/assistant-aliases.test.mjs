import assert from 'node:assert/strict';
import test from 'node:test';
import examples from '../../contracts/assistant/statements/v1/examples.json' with { type: 'json' };
import { workspace } from '../../resources/js/assistant/workspace.js';

const page = examples.read[0].response;
const { company, actor, timezone, party, party_code, metric, currency, from, to } = page;
const time = '2025-01-02T12:00:00Z';
const revision = crypto.randomUUID();
const memory = crypto.randomUUID();
const match = { party, party_code, source: 'web', confirmed_at: time, expires_at: '2025-01-03T12:00:00Z' };

async function setup(aliases = '1', config = {}, refusals = []) {
    const requests = [];
    const lookup = { match, revision };
    const ui = workspace({ enabled: true, profiles: true, privacy: true, statements: true, timezone,
        actor: actor.id, company: company.id, baseCurrency: currency, ...config }, {
        store: { read: async () => null },
        async send(action, body) {
            requests.push({ action, body });
            if (action === 'aliases/remember' && refusals.length) {
                const code = refusals.shift();
                throw Object.assign(Error(code), { status: code === 'CONFLICT' ? 409 : 503 });
            }
            const response = card => ({ card, time: card.as_of ?? time, started: time, shopDate: '2025-01-02' });
            if (action === 'profiles/capabilities') return { aliases, ...response({ company, actor,
                actions: ['consent'], metrics: [], consent: [{ purpose: 'memory', allowed: true, revision: memory }] }) };
            if (action === 'capabilities') return response({ company, actor, actions: ['record.balance'] });
            if (action === 'statements/capabilities') return response(examples.capabilities[0].response);
            if (action === 'statements/read') return response({ ...page, request_key: body.request_key });
            const base = { company, actor, request_key: body.request_key, protocol_version: 1, alias_version: 1 };
            if (action === 'aliases/lookup') return response({ ...base, nickname: body.nickname, kind: 'alias_lookup', ...lookup });
            return response({ ...base, kind: action === 'aliases/remember' ? 'alias_saved' : 'alias_forgotten' });
        },
    });
    await ui.start();
    requests.length = 0;
    return { ui, requests, lookup };
}

test('only a displayed customer statement supplies the identity and consent for remembering', async () => {
    const { ui, requests } = await setup();
    ui.chooseStatement(metric);
    Object.assign(ui.statementForm, { party_code, currency, from, to });
    ui.aliasInput = 'Al Nada';
    await ui.aliasAction('remember');
    assert.equal(requests.length, 0);
    await ui.readStatement();
    ui.aliasInput = '  Cafe\u0301  ';
    await ui.aliasAction('remember');
    assert.equal(ui.aliasStatus, 'saved');
    assert.deepEqual(requests[1], { action: 'aliases/remember', body: { protocol_version: 1, alias_version: 1,
        request_key: requests[1].body.request_key, nickname: 'Café', party_id: party.id, party_label: party.label, party_code, memory_revision: memory } });
});

test('a suggestion needs selection and a new lookup before a separately requested pinned read', async () => {
    const { ui, requests } = await setup();
    ui.chooseStatement(metric);
    ui.aliasInput = 'الندى';
    await ui.aliasAction('lookup');
    assert.equal(ui.statementForm.party_code, '');
    await ui.aliasAction('select');
    assert.equal(requests.length, 2);
    assert.notEqual(requests[0].body.request_key, requests[1].body.request_key);
    assert.equal(ui.statementForm.party_code, party_code);
    Object.assign(ui.statementForm, { from, to });
    await ui.readStatement();
    assert.equal(requests[2].body.party_id, party.id);
    assert.equal(requests[2].body.party_code, party_code);
    assert.equal(ui.statementPage.party.id, party.id);
    ui.clearStatementPage(true);
    assert.equal(ui.aliasChoice, null);
});

test('rechecked suggestions cannot substitute another revision, identity, label or code', async () => {
    for (const patch of [{ revision: crypto.randomUUID() }, { match: null }, { match: { ...match, party_code: 'other' } },
        { match: { ...match, party: { ...party, label: 'other' } } }, { match: { ...match, party: { ...party, id: actor.id } } }]) {
        const { ui, lookup } = await setup();
        ui.chooseStatement(metric);
        ui.aliasInput = 'Al Nada';
        await ui.aliasAction('lookup');
        Object.assign(lookup, patch);
        await ui.aliasAction('select');
        assert.equal(ui.statementForm.party_code, '');
        assert.equal(ui.aliasResult, null);
        assert.equal(ui.aliasChoice, null);
    }
});

test('typed commands stay local, require an unambiguous shortcut and bind deletion to its revision', async () => {
    for (const [named, current, nickname] of [['Forget shortcut Al Nada', 'Forget this shortcut', 'Al Nada'],
        ['انسَ اختصار الندى', 'انسَ هالاختصار', 'الندى']]) {
        const { ui, requests, lookup } = await setup();
        for (const message of ['Forget', 'انسَ', current]) {
            ui.message = message;
            await ui.sendMessage();
        }
        assert.equal(requests.length, 0);
        ui.message = named;
        await ui.sendMessage();
        assert.deepEqual(ui.aliasResult, { nickname, revision });
        ui.message = current;
        await ui.sendMessage();
        assert.deepEqual(requests.map(row => row.action), ['aliases/lookup', 'aliases/lookup']);
        assert.deepEqual(ui.lines, []);
        await ui.aliasAction('forget');
        assert.equal(requests[2].body.revision, revision);
        assert.equal(ui.aliasStatus, 'forgotten');
        ui.message = named;
        await ui.sendMessage();
        lookup.revision = crypto.randomUUID();
        ui.message = current;
        await ui.sendMessage();
        assert.equal(ui.aliasStatus, 'changed');
        assert.equal(ui.aliasResult, null);
    }
});

test('disabled recovery retains only deletion proof and clears it on exit', async () => {
    const { ui, requests } = await setup('erase', { profiles: false, enabled: false });
    assert.equal(ui.canUseAlias(), false);
    ui.aliasInput = 'Al Nada';
    await ui.aliasAction('lookup');
    assert.deepEqual(ui.aliasResult, { nickname: 'Al Nada', revision });
    await ui.aliasAction('select');
    await ui.aliasAction('remember');
    assert.equal(requests.length, 1);
    await ui.aliasAction('forget');
    assert.equal(requests[1].action, 'aliases/forget');
    ui.aliasInput = 'Al Nada';
    await ui.aliasAction('lookup');
    ui.invalidate();
    assert.equal(ui.aliasResult, null);
    assert.equal(ui.aliasInput, '');
    assert.equal(ui.aliasMode, null);
});

test('absent discovery, invalid nicknames and stale responses cannot supply a choice', async () => {
    const disabled = await setup(null);
    disabled.ui.chooseStatement(metric);
    disabled.ui.aliasInput = 'Al Nada';
    await disabled.ui.aliasAction('lookup');
    assert.equal(disabled.requests.length, 0);
    const { ui, requests, lookup } = await setup();
    ui.chooseStatement(metric);
    for (const value of ['A--B', 'A  B', '1-A', 'A -B', 'A'.repeat(49)]) {
        ui.aliasInput = value;
        await ui.aliasAction('lookup');
        assert.equal(ui.aliasStatus, 'invalid');
    }
    assert.equal(requests.length, 0);
    ui.aliasInput = 'Al Nada';
    const pending = ui.aliasAction('lookup');
    ui.clearAlias();
    await pending;
    assert.equal(ui.aliasResult, null);
    lookup.company = actor;
    ui.aliasInput = 'Al Nada';
    await ui.aliasAction('lookup');
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.aliasResult, null);
});

test('privacy instructions stay local in an active transaction composer', async () => {
    for (const text of ['Forget shortcut Al Nada', 'انسَ اختصار الندى']) {
        const { ui, requests } = await setup();
        ui.workActions = ['customer.receipt'];
        ui.chooseWork('customer.receipt');
        ui.cashText = true;
        assert.equal(ui.canSend, true);
        ui.message = text;
        await ui.sendMessage();
        assert.equal(ui.message, '');
        assert.equal(ui.error, 'alias_guidance');
        assert.deepEqual(requests, []);
    }
});

test('an unavailable shortcut offers revision-bound removal without exposing a customer', async () => {
    const { ui, requests, lookup } = await setup();
    ui.chooseStatement(metric);
    ui.aliasInput = 'الندى';
    lookup.match = null;
    await ui.aliasAction('lookup');
    assert.equal(ui.aliasStatus, 'inactive');
    assert.deepEqual(ui.aliasResult, { revision, nickname: 'الندى' });
    await ui.aliasAction('select');
    assert.equal(requests.length, 1);
    await ui.aliasAction('forget');
    assert.equal(requests[1].body.revision, revision);
    assert.equal(ui.aliasStatus, 'forgotten');
    lookup.revision = null;
    ui.aliasInput = 'الندى';
    await ui.aliasAction('lookup');
    assert.equal(ui.aliasStatus, 'missing');
    await ui.aliasAction('forget');
    assert.equal(requests.length, 3);
});

test('definitive refusal keeps the statement and nickname but only lost saves reuse keys', async () => {
    const { ui, requests } = await setup('1', {}, ['CONFLICT', 'UNAVAILABLE']);
    ui.chooseStatement(metric);
    Object.assign(ui.statementForm, { party_code, currency, from, to });
    await ui.readStatement();
    ui.aliasInput = 'Shop One';
    await ui.aliasAction('remember');
    assert.equal(ui.aliasStatus, 'collision');
    assert.equal(ui.aliasInput, 'Shop One');
    assert.equal(ui.statementPage.party.id, party.id);
    await ui.aliasAction('remember');
    assert.notEqual(requests[1].body.request_key, requests[2].body.request_key);
    await ui.aliasAction('remember');
    assert.deepEqual(requests[2].body, requests[3].body);
    assert.equal(ui.aliasStatus, 'saved');
});

test('shortcut searches preserve the previous customer until a new selection is verified', async () => {
    for (const outcome of ['inactive', 'missing', 'failed', 'suggestion']) {
        const { ui, lookup } = await setup();
        ui.chooseStatement(metric);
        ui.statementForm.party_code = 'C-OLD';
        const selected = { id: crypto.randomUUID(), code: 'C-OLD', label: 'Previous' };
        ui.aliasChoice = selected;
        ui.aliasInput = 'الندى';
        if (outcome === 'inactive') lookup.match = null;
        if (outcome === 'missing') Object.assign(lookup, { revision: null, match: null });
        if (outcome === 'failed') Object.defineProperty(lookup, 'match', { enumerable: true, get() { throw Error('UNAVAILABLE'); } });
        await ui.aliasAction('lookup');
        assert.equal(ui.statementForm.party_code, 'C-OLD');
        assert.deepEqual(ui.aliasChoice, selected);
        if (outcome === 'suggestion') {
            await ui.aliasAction('select');
            assert.equal(ui.statementForm.party_code, party_code);
            assert.equal(ui.aliasChoice.id, party.id);
        }
    }
});
