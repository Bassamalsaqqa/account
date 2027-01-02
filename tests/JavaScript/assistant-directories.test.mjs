import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/directories/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post, validRecord } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, emptyForm, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const reply = (card, recordStatus) => ({ card, time, started: time, shopDate: time.slice(0, 10), recordStatus });
const config = { company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, records: true };
const empty = { read: async () => null };

test('all directory exchanges use the closed profile and record status header', async () => {
    for (const [verb, pairs] of Object.entries(examples)) {
        for (const { request, response } of pairs) {
            const result = await post('directories/' + verb, request, 'csrf', async () => Response.json(response, {
                headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
                    'X-Assistant-Shop-Date': time.slice(0, 10), 'X-Assistant-Record-Status': 'changed' },
            }));
            assert.deepEqual(result, reply(response, 'changed'));
        }
    }
    const request = examples.prepare[0].request;
    await assert.rejects(post('catalog/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('directories/prepare', { ...request, catalog_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('only explicit directory discovery grants the returned actions', async () => {
    for (const directories of [undefined, false, true]) {
        const calls = [];
        const ui = workspace({ ...config, directories }, {
            store: empty, recordStore: empty, directoryStore: empty,
            send: async path => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'directories/capabilities') return reply({ ...examples.capabilities[0].response, actions: ['unit.create'] });
                throw Error('NOT_FOUND');
            },
        });
        await ui.start();
        assert.equal(calls.includes('directories/capabilities'), directories === true);
        assert.deepEqual(ui.newRecordActions(), directories ? ['unit.create'] : []);
        ui.chooseRecord('warehouse.create');
        assert.equal(ui.recordForm, null);
    }
});

test('exact codes, nonblank changes, name limits and creation precision are enforced before sending', () => {
    const edit = (code, changes) => recordRequest('warehouse.edit', { code, changes });
    for (const code of [' 001', '001 ', 'wh-TRANSIT', 'a'.repeat(33), '0\u202e1']) {
        assert.throws(() => edit(code, { name_ar: 'مخزن' }));
    }
    for (const changes of [{}, { name_ar: '' }, { name_ar: ' A' }, { name_en: null }, { name_en: 'A', is_default: true }]) {
        assert.throws(() => edit('001', changes));
    }
    const form = { ...emptyForm('unit.create'), code: '001', name_ar: 'قطعة' };
    assert.equal(recordRequest('unit.create', form).form.name_en, null);
    for (const invalid of [{ decimal_places: 1 }, { allows_fraction: true, decimal_places: 7 },
        { name_ar: 'a'.repeat(129) }, { quantity: '1' }, { name_ar: '', name_en: 'A' }]) {
        assert.throws(() => recordRequest('unit.create', { ...form, ...invalid }));
    }
    const before = examples.prepare[1].response;
    for (const changes of [{ name_ar: before.terms.before.name_ar }, { name_en: 'Box', decimal_places: 0 }]) {
        assert.throws(() => recordRequest('unit.edit', { code: '002', changes }, before));
    }
    const result = examples.confirm[2].response;
    assert.equal(validRecord({ ...result, record: { ...result.record, number: 'wh-transit' } }, 'Result'), false);
});

for (const [index, { request, response }] of examples.prepare.entries()) {
    const { action } = request;
    const revision = examples.revise[index];
    const receipt = examples.confirm[index].response;
    test(action + ' rejects substituted terms even with a recomputed digest', async () => {
        const prior = revision.response.terms.before;
        const mutations = [
            terms => { terms.code = '999'; },
            terms => { terms.after.name_en = 'Unexpected'; },
            terms => { terms.form.code = terms.code = '999'; },
        ];
        if (prior) mutations.push(
            terms => { terms.before.id = config.actor; },
            terms => { terms.after.name_ar = terms.form.changes.name_ar = prior.name_ar; },
        );
        if (action.startsWith('unit.')) mutations.push(terms => {
            terms.after.allows_fraction = true;
            terms.after.decimal_places = 6;
        });
        for (const mutate of mutations) {
            const card = structuredClone(revision.response);
            mutate(card.terms);
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, { ...revision.request, form: card.terms.form }, response));
        }
        assert.throws(() => recordRequest(action, { ...request.form, code: '999' }, response));
        for (const status of ['changed', 'inactive', undefined, 'posted']) {
            assert.equal(await verifyResult(reply(receipt, status), revision.response),
                ['changed', 'inactive'].includes(status) ? status : 'unverified');
        }
    });

    test(action + ' revises and recovers a lost save without rediscovery or duplicate dispatch', async () => {
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const directoryStore = recoveryStore(btoa('x'.repeat(32)), storage, 'assistant.web.directories.v1');
        let pending, observed;
        const calls = [];
        const services = {
            store: empty, recordStore: empty, catalogStore: empty, directoryStore, elapsed: () => 0,
            send: async (path, body) => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'records/capabilities') throw Error('NOT_FOUND');
                if (path === 'directories/capabilities') return reply(examples.capabilities[index % 2].response);
                if (path === 'directories/prepare') return reply(response);
                if (path === 'directories/revise') return reply(revision.response);
                if (path === 'directories/confirm') {
                    const { request_key, client_event_id, payload_digest } = body;
                    pending = { ...receipt, request_key, client_event_id, payload_digest };
                    throw Error('UNAVAILABLE');
                }
                if (path === 'directories/status') return reply(observed, 'active');
                throw Error('Unexpected route');
            },
        };
        const ui = workspace({ ...config, directories: true }, services);
        await ui.start();
        ui.chooseRecord(action);
        assert.ok(ui.isDirectory());
        Object.assign(ui.recordForm, request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        ui.editRecord();
        Object.assign(ui.recordForm, revision.request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        await ui.saveRecord(ui.recordCard.review_ref);
        assert.equal(ui.phase, 'recordPending', ui.error);
        const proof = await directoryStore.read();
        assert.equal(proof.directory_version, 1);
        for (const key of ['action_ref', 'code', 'form', 'terms', 'action']) assert.ok(!(key in proof));
        const restored = workspace({ ...config, enabled: false, records: false, directories: false }, services);
        await restored.start();
        const wrong = [{ ...receipt.record, number: receipt.record.number.slice(1) }];
        if (action.endsWith('.edit')) wrong.push({ ...receipt.record, id: config.actor });
        for (const record of wrong) {
            observed = { ...pending, record };
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending');
            assert.equal(items.size, 1);
        }
        observed = pending;
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved', restored.error);
        assert.equal(restored.recordStatus, 'active');
        assert.equal(restored.savedRecordUrl(), null);
        assert.equal(items.size, 0);
        for (const verb of ['confirm', 'capabilities']) assert.equal(calls.filter(path => path === 'directories/' + verb).length, 1);
    });
}
