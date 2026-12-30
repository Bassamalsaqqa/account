import test from 'node:test';
import assert from 'node:assert/strict';
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import updates from '../../contracts/assistant/updates/v1/examples.json' with { type: 'json' };
import { workspace } from '../../resources/js/assistant/workspace.js';
import { recordControls } from '../../resources/js/assistant/records.js';
import { post } from '../../resources/js/assistant/protocol.js';

const base = records.capabilities[0].response;
const edits = updates.capabilities[0].response;
const versions = { protocol_version: 1, record_version: 1, menu_version: 1 };
const request = { ...versions, profiles: ['records', 'updates'] };
const menu = { ...versions, kind: 'record_menu', cards: [base, edits] };
const time = '2026-12-29T09:00:00Z';
const result = card => ({ card, time, started: time, shopDate: time.slice(0, 10) });

function fixture(options = {}, reply = () => result(menu), active = () => true, individual = {}) {
    const calls = [];
    const config = { enabled: true, records: true, updates: true, inventory: false, recordMenu: true,
        actor: base.actor.id, company: base.company.id, ...options };
    const ui = recordControls(config, {}, async (_, path, body) => {
        calls.push({ path, body });
        if (path === 'records/menu') return reply();
        return result(individual[path] ?? (path === 'records/capabilities' ? base : edits));
    }, active);
    return { calls, ui };
}

test('grouped discovery replaces two calls with one and preserves legacy and single-profile discovery', async () => {
    for (const options of [{ recordMenu: undefined }, { updates: false }, {}]) {
        const { calls, ui } = fixture(options);
        assert.equal(await ui.loadRecords(1), 'verified');
        const single = options.updates === false;
        assert.deepEqual(ui.recordActions, single ? base.actions : [...base.actions, ...edits.actions]);
        if (!Object.keys(options).length) assert.deepEqual(calls, [{ path: 'records/menu', body: request }]);
        else assert.deepEqual(calls.map(c => c.path), single ? ['records/capabilities']
            : ['records/capabilities', 'updates/capabilities']);
    }
    const { ui } = fixture({}, () => result({ ...menu, cards: [base, { ...edits, actions: [] }] }));
    await ui.loadRecords(1);
    assert.deepEqual(ui.recordActions, base.actions);
});

test('all nine enabled profiles retain the same ordered grants in one request', async () => {
    const profiles = ['records', 'updates', 'drafts', 'catalog', 'directories', 'quotes', 'purchases', 'inventory', 'amendments'];
    const cards = [], individual = {};
    for (const name of profiles) {
        const { default: examples } = await import(`../../contracts/assistant/${name}/v1/examples.json`, { with: { type: 'json' } });
        const card = { ...examples.capabilities[0].response, company: base.company, actor: base.actor };
        cards.push(card);
        individual[name + '/capabilities'] = card;
    }
    const options = Object.fromEntries(profiles.map(name => [name, true]));
    const legacy = fixture({ ...options, recordMenu: false }, undefined, undefined, individual);
    const grouped = fixture(options, () => result({ ...menu, cards }));
    await legacy.ui.loadRecords(1);
    await grouped.ui.loadRecords(1);
    assert.equal(legacy.calls.length, 9);
    assert.deepEqual(grouped.calls, [{ path: 'records/menu', body: { ...versions, profiles } }]);
    assert.deepEqual(grouped.ui.recordActions, legacy.ui.recordActions);
});

test('invalid batches publish nothing and never fall back to individual reads', async () => {
    for (const change of [
        m => m.cards.pop(), m => m.cards.reverse(), m => m.cards.push(base), m => m.cards[1] = base,
        m => m.menu_version++, m => m.record_version++, m => m.protocol_version++, m => m.extra = true,
        m => m.cards[1].update_version++, m => m.cards[1].actions.push('stock.transfer'),
        m => m.cards[1].actions.push(edits.actions[0]), m => m.cards[1].actor.id = base.company.id,
        m => m.cards[1].company.id = base.actor.id, m => m.cards[1].extra = true,
    ]) {
        const card = structuredClone(menu);
        change(card);
        const { ui, calls } = fixture({}, () => result(card));
        await assert.rejects(ui.loadRecords(1), /UNVERIFIED|DENIED_WITHOUT_DATA/);
        assert.deepEqual(ui.recordActions, []);
        assert.equal(calls.length, 1);
    }
    const { ui } = fixture({}, () => ({ ...result(menu), shopDate: '2026-02-30' }));
    await assert.rejects(ui.loadRecords(1), /UNVERIFIED/);
    assert.deepEqual(ui.recordActions, []);
});

test('stale menu cannot replace newer grants and a stop preserves interrupted work', async () => {
    let current = 1;
    const { ui } = fixture({}, () => result(menu), token => token === current);
    const pending = ui.loadRecords(1);
    current++;
    ui.recordActions = ['vendor.create'];
    await pending;
    assert.deepEqual(ui.recordActions, ['vendor.create']);
    const stopped = fixture({}, () => { throw Object.assign(Error('STOPPED'), { status: 503 }); });
    Object.assign(stopped.ui, { phase: 'recordInterrupted', inRecords: true, recordAction: 'vendor.edit' });
    assert.equal(await stopped.ui.loadRecords(1), 'paused');
    assert.equal(stopped.ui.phase, 'recordInterrupted');
    assert.equal(stopped.calls.length, 1);
});

test('web wire binds a closed menu to ordered known profiles', async () => {
    const send = card => async () => Response.json(card, { headers: {
        'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
        'X-Assistant-Shop-Date': time.slice(0, 10),
    } });
    assert.deepEqual((await post('records/menu', request, 'csrf', send(menu))).card, menu);
    for (const profiles of [[], ['updates'], ['records', 'records'], ['records', 'other'], ['records', 'profiles']]) {
        await assert.rejects(post('records/menu', { ...request, profiles }, 'csrf', assert.fail), /INVALID_REQUEST/);
    }
    await assert.rejects(post('records/menu', request, 'csrf', send({ ...menu, cards: [edits, base] })), /UNVERIFIED/);
});

test('only verified denials preserve independent access and failed menus are never retried', async () => {
    for (const [message, status] of [['DENIED_WITHOUT_DATA', 403], ['STOPPED', 503], ['NOT_FOUND', 404],
        ['UNAVAILABLE', 503], ['DENIED_WITHOUT_DATA', 401], ['UNVERIFIED'], ['network']]) {
        const { ui, calls } = fixture({}, () => { throw Object.assign(Error(message), { status }); });
        if (status && status !== 401) assert.equal(await ui.loadRecords(1), undefined);
        else await assert.rejects(ui.loadRecords(1), { message });
        assert.deepEqual(ui.recordActions, []);
        assert.equal(calls.length, 1);
    }
});

for (const interrupted of [false, true]) {
    test('grouped discovery protects ' + (interrupted ? 'an interrupted revision' : 'a populated form') + ' until reauthorized', async () => {
        for (const outcome of ['granted', 'revoked', 'forbidden', 'session', 'scope']) {
            let discovery = menu;
            const writes = [];
            const ui = workspace({ enabled: true, records: true, updates: true, recordMenu: true,
                company: base.company.id, actor: base.actor.id }, {
                elapsed: () => 0, store: { read: async () => null },
                send: async (path, body) => {
                    if (path === 'capabilities') return result(sale.enabled);
                    if (path === 'records/menu') {
                        if (discovery instanceof Error) throw discovery;
                        return result(discovery);
                    }
                    writes.push({ path, body });
                    if (path === 'records/prepare') return result(records.prepare[0].response);
                    if (path === 'records/revise' && writes.length === 2) throw Error('UNAVAILABLE');
                    return result(records.revise[0].response);
                },
            });
            await ui.start();
            ui.chooseRecord('customer.create');
            ui.recordForm = structuredClone(records.prepare[0].request.form);
            if (interrupted) {
                await ui.prepareRecord();
                ui.editRecord();
                ui.recordForm = structuredClone(records.revise[0].request.form);
                await ui.prepareRecord();
            }
            const phase = interrupted ? 'recordInterrupted' : 'recordEdit';
            assert.equal(ui.phase, phase, ui.error);
            ui.detach = () => {};
            ui.close();
            discovery = Object.assign(Error('UNAVAILABLE'), { status: 503 });
            for (let attempt = 0; attempt < 2; attempt++) {
                await ui.start();
                assert.equal(ui.phase, 'unavailable');
                assert.equal(ui.recordForm, null);
                assert.equal(ui.recordCard, null);
                assert.deepEqual(ui.recordActions, []);
                await ui.prepareRecord();
                await ui.retryRecord();
                await ui.cancelRecord();
                await ui.saveRecord(records.prepare[0].response.review_ref);
            }
            discovery = menu;
            if (outcome === 'revoked') discovery = { ...menu, cards: [{ ...base, actions: [] }, edits] };
            if (outcome === 'forbidden' || outcome === 'session') {
                discovery = Object.assign(Error('DENIED_WITHOUT_DATA'), { status: outcome === 'session' ? 401 : 403 });
            }
            if (outcome === 'scope') ui.invalidate();
            await ui.start();
            assert.equal(writes.length, interrupted ? 2 : 0);
            if (outcome !== 'granted') {
                if (outcome !== 'scope') assert.equal(ui.phase, 'blocked');
                discovery = menu;
                await ui.start();
                assert.equal(ui.phase, 'idle');
                assert.equal(ui.recordForm, null);
                await ui.retryRecord();
                assert.equal(writes.length, interrupted ? 2 : 0);
            } else {
                assert.equal(ui.phase, phase);
                if (interrupted) {
                    await ui.retryRecord();
                    assert.deepEqual(writes[2], writes[1]);
                    assert.equal(ui.phase, 'recordReview', ui.error);
                } else assert.deepEqual(ui.recordForm, records.prepare[0].request.form);
            }
        }
    });
}
