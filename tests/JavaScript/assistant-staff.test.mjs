import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/staff/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post, validRecord } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, emptyForm, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const reply = (card, recordStatus) => ({ card, time, started: time, shopDate: time.slice(0, 10), recordStatus });
const config = { company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, records: true, staff: true };
const empty = { read: async () => null };

test('all staff exchanges use the closed profile and record status header', async () => {
    for (const [verb, pairs] of Object.entries(examples)) {
        for (const { request, response } of pairs) {
            const result = await post('staff/' + verb, request, 'csrf', async () => Response.json(response, {
                headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
                    'X-Assistant-Shop-Date': time.slice(0, 10), 'X-Assistant-Record-Status': 'changed' },
            }));
            assert.deepEqual(result, reply(response, 'changed'));
        }
    }
    const request = examples.prepare[0].request;
    await assert.rejects(post('catalog/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('staff/prepare', { ...request, catalog_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('only explicit staff discovery grants the returned actions', async () => {
    for (const staff of [undefined, false, 'true', true]) {
        const calls = [];
        const ui = workspace({ ...config, staff }, {
            store: empty, recordStore: empty, staffStore: empty,
            send: async path => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'staff/capabilities') return reply({ ...examples.capabilities[0].response, actions: ['employee.create'] });
                throw Error('NOT_FOUND');
            },
        });
        await ui.start();
        assert.equal(calls.includes('staff/capabilities'), staff === true);
        assert.deepEqual(ui.newRecordActions(), staff === true ? ['employee.create'] : []);
        ui.chooseRecord('employee.edit');
        assert.equal(ui.recordForm, null);
    }
});

test('the combined record menu preserves the employee grant and rejects extra receipt fields', async () => {
    let profiles;
    const actor = { ...sale.enabled.actor, label: 'محل\u200cنا' };
    const staff = { ...examples.capabilities[0].response, actor, actions: ['employee.edit'] };
    assert.equal(validRecord(staff, 'Capabilities'), true);
    const ui = workspace({ ...config, recordMenu: true }, {
        store: empty, recordStore: empty, staffStore: empty,
        send: async (path, body) => {
            if (path === 'capabilities') return reply({ ...sale.enabled, actor });
            if (path !== 'records/menu') throw Error('Unexpected route');
            profiles = body.profiles;
            return reply({ protocol_version: 1, record_version: 1, menu_version: 1, kind: 'record_menu',
                cards: [{ ...records.capabilities[0].response, actor }, staff] });
        },
    });
    await ui.start();
    assert.deepEqual(profiles, ['records', 'staff']);
    assert.deepEqual(ui.newRecordActions().filter(action => action.startsWith('employee.')), ['employee.edit']);
    const result = examples.confirm[0].response;
    assert.equal(validRecord({ ...result, record: { ...result.record, number: '0\u200b1' } }, 'Result'), false);
    for (const field of ['salary', 'currency', 'notes']) {
        assert.equal(validRecord({ ...result, record: { ...result.record, [field]: 'x' } }, 'Result'), false);
    }
});

test('identity only, exact text and real calendar dates, with explicit clear distinct from omission', () => {
    const create = fields => recordRequest('employee.create', {
        ...emptyForm('employee.create'), code: '001', name: 'سلمى', ...fields,
    }).form;
    const edit = changes => recordRequest('employee.edit', { code: '002', changes }).form.changes;
    assert.deepEqual(create({}), { code: '001', name: 'سلمى', phone: null, job_title: null, hire_date: null });
    assert.deepEqual(edit({ name: '', phone: null, job_title: '', hire_date: null }), { phone: null, hire_date: null });
    assert.deepEqual(edit({ phone: '0001', hire_date: '2024-02-29' }), { phone: '0001', hire_date: '2024-02-29' });
    assert.equal(create({ hire_date: '1000-01-01' }).hire_date, '1000-01-01');
    assert.equal(create({ code: '0'.repeat(32), name: '𐐀'.repeat(255) }).code.length, 32);
    for (const fields of [{ code: ' 001' }, { code: '001 ' }, { code: '0'.repeat(33) }, { code: '0\u202e1' },
        { name: '' }, { name: null }, { name: 'a'.repeat(256) }, { job_title: 'x'.repeat(256) },
        { name: 'A\u{e0001}B' }, { phone: '0'.repeat(65) }, { phone: '00\u00851' }, { job_title: ' A' }, { phone: undefined },
        { salary: '1' }, { currency: 'ILS' }, { notes: 'x' }]) assert.throws(() => create(fields));
    for (const changes of [{}, { name: '' }, { name: null }, { code: '003' }, { name: 'A', notes: '' },
        { hire_date: '0000-01-01' }, { hire_date: '0999-12-31' }, { name: 'A\u200bB' },
        { phone: '00\u00ad1' }, { job_title: 'A\u2060B' }, { hire_date: '2025-02-29' }, { hire_date: '2024-2-9' }]) {
        assert.throws(() => edit(changes));
    }
    const previous = examples.prepare[1].response;
    assert.throws(() => recordRequest('employee.edit', { code: previous.terms.code,
        changes: { name: previous.terms.before.name } }, previous));
});

for (const [index, { request, response }] of examples.prepare.entries()) {
    const { action } = request;
    const revision = examples.revise[index];
    const receipt = examples.confirm[index].response;
    test(action + ' ' + request.form.code + ' rejects substituted terms even with a recomputed digest', async () => {
        const prior = revision.response.terms.before;
        const mutations = [
            terms => { terms.code = '999'; },
            terms => { terms.after.name = 'Unexpected'; },
            terms => { terms.form.code = terms.code = '999'; },
        ];
        if (prior) mutations.push(
            terms => { terms.before.id = config.actor; },
            terms => { terms.after.name = terms.form.changes.name = prior.name; },
        );
        for (const mutate of mutations) {
            const card = structuredClone(revision.response);
            mutate(card.terms);
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, { ...revision.request, form: card.terms.form }, response));
        }
        assert.throws(() => recordRequest(action, { ...request.form, code: '999' }, response));
        for (const status of ['active', 'changed', 'inactive', undefined, 'posted']) {
            assert.equal(await verifyResult(reply(receipt, status), revision.response),
                ['active', 'changed', 'inactive'].includes(status) ? status : 'unverified');
        }
    });

    test(action + ' ' + request.form.code + ' revises and recovers a lost save without rediscovery or duplicate dispatch', async () => {
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const staffStore = recoveryStore(btoa('x'.repeat(32)), storage, 'assistant.web.staff.v1');
        let pending, observed;
        const calls = [];
        const services = {
            store: empty, recordStore: empty, catalogStore: empty, staffStore, elapsed: () => 0,
            send: async (path, body) => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'records/capabilities') throw Error('NOT_FOUND');
                if (path === 'staff/capabilities') return reply(examples.capabilities[Math.floor(index / 2)].response);
                if (path === 'staff/prepare') return reply(response);
                if (path === 'staff/revise') return reply(revision.response);
                if (path === 'staff/confirm') {
                    const { request_key, client_event_id, payload_digest } = body;
                    pending = { ...receipt, request_key, client_event_id, payload_digest };
                    throw Error('UNAVAILABLE');
                }
                if (path === 'staff/status') return reply(observed, 'active');
                throw Error('Unexpected route');
            },
        };
        const ui = workspace({ ...config, staff: true }, services);
        await ui.start();
        ui.chooseRecord(action);
        assert.ok(ui.isStaff());
        Object.assign(ui.recordForm, request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        ui.editRecord();
        Object.assign(ui.recordForm, revision.request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        const click = { type: 'click', isTrusted: true };
        await ui.saveRecord(response.review_ref, click);
        await ui.saveRecord(ui.recordCard.review_ref, { type: 'keydown', key: 'Enter', isTrusted: true });
        await ui.saveRecord(ui.recordCard.review_ref, { type: 'click', isTrusted: false });
        assert.equal(calls.includes('staff/confirm'), false);
        await ui.saveRecord(ui.recordCard.review_ref, click);
        assert.equal(ui.phase, 'recordPending', ui.error);
        const proof = await staffStore.read();
        assert.equal(proof.staff_version, 1);
        assert.equal(proof.target_digest, await digest({ id: response.terms.before?.id ?? null, number: response.terms.code }));
        for (const key of ['action_ref', 'code', 'form', 'terms', 'action']) assert.ok(!(key in proof));
        const restored = workspace({ ...config, enabled: false, records: false, staff: false }, services);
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
        for (const verb of ['confirm', 'capabilities']) assert.equal(calls.filter(path => path === 'staff/' + verb).length, 1);
    });
}
