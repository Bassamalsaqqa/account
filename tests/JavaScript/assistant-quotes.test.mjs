import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/quotes/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, recordRequest, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-30T09:02:00Z';
const reply = (card, recordStatus) => ({ card, time, started: time, shopDate: time.slice(0, 10), recordStatus });
const config = { company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, records: true };
const empty = { read: async () => null };

test('all quotation exchanges use the closed profile and record status header', async () => {
    for (const [verb, pairs] of Object.entries(examples)) {
        for (const { request, response } of pairs) {
            const result = await post('quotes/' + verb, request, 'csrf', async () => Response.json(response, {
                headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time, 'X-Assistant-Started-At': time,
                    'X-Assistant-Shop-Date': time.slice(0, 10), 'X-Assistant-Record-Status': 'changed' },
            }));
            assert.deepEqual(result, reply(response, 'changed'));
        }
    }
    const request = examples.prepare[0].request;
    await assert.rejects(post('catalog/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('quotes/prepare', { ...request, catalog_version: 1 }, 'csrf', assert.fail), /INVALID_REQUEST/);
});

test('only explicit quotation discovery grants the returned actions', async () => {
    for (const [records, quotes] of [[false, true], [true, undefined], [true, false], [true, true]]) {
        const calls = [];
        const ui = workspace({ ...config, records, quotes }, {
            store: empty, recordStore: empty, quoteStore: empty,
            send: async path => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'quotes/capabilities') return reply({ ...examples.capabilities[0].response, actions: ['quotation.mark_sent'] });
                throw Error('NOT_FOUND');
            },
        });
        await ui.start();
        assert.equal(calls.includes('quotes/capabilities'), records && quotes === true);
        assert.deepEqual(ui.newRecordActions(), records && quotes ? ['quotation.mark_sent'] : []);
        ui.chooseRecord('quotation.reject');
        assert.equal(ui.recordForm, null);
    }
});

test('preserves the exact number, rejects hidden changes and checks shop dates', async () => {
    const { action, form } = examples.prepare[0].request;
    for (const quotation_number of [null, '', ' 001', '001 ', '0\u202e1', 'a'.repeat(65)]) {
        assert.throws(() => recordRequest(action, { quotation_number }), /quote_number/);
    }
    assert.throws(() => recordRequest(action, { ...form, warehouse: 'A' }));
    for (const pair of examples.prepare.filter(item => ['quotation.reopen', 'quotation.reject'].includes(item.request.action))) {
        await assert.rejects(checkRecordReview({ ...reply(pair.response), shopDate: '2026-12-01' }, config, pair.request), /STALE_REVIEW/);
        await checkRecordReview({ ...reply(pair.response), shopDate: '2027-02-01' }, config, pair.request);
    }
    for (const pair of [examples.prepare[0], examples.prepare[2]]) {
        for (const shopDate of ['2026-12-01', '2027-02-01']) {
            await assert.rejects(checkRecordReview({ ...reply(pair.response), shopDate }, config, pair.request), /STALE_REVIEW/);
        }
    }
});

for (const [index, { request, response }] of examples.prepare.entries()) {
    const { action } = request;
    const revision = examples.revise[index];
    const receipt = examples.confirm[index].response;
    test(action + ' binds the full status change and verifies the current lifecycle separately', async () => {
        assert.deepEqual(recordRequest(action, request.form).form, request.form);
        assert.throws(() => recordRequest(action, { quotation_number: 'other' }, response));
        for (const mutate of [
            terms => { delete terms.source; },
            terms => { terms.source.id = config.actor; },
            terms => { terms.form.quotation_number = 'other'; },
            terms => { terms.customer.label = 'other'; },
            terms => { terms.total = '999.99'; },
            terms => { terms.effect = 'contact'; },
            terms => { terms.after_status = terms.before_status; },
            terms => { terms.source.expiry_date = '2001-01-01'; },
        ]) {
            const card = structuredClone(revision.response);
            mutate(card.terms);
            card.review_digest = await digest({ action, terms: card.terms });
            await assert.rejects(checkRecordReview(reply(card), config, { ...revision.request, form: card.terms.form }, response));
        }
        for (const status of ['changed', 'expired', 'draft', 'sent', 'accepted', 'rejected', 'converted']) {
            assert.equal(await verifyResult(reply(receipt, status), revision.response), status);
        }
        for (const status of ['active', 'posted', 'cancelled', undefined]) {
            assert.equal(await verifyResult(reply(receipt, status), revision.response), 'unverified');
        }
    });

    test(action + ' revises and recovers a lost save without rediscovery or duplicate dispatch', async () => {
        const items = new Map();
        const storage = { get length() { return items.size; }, key: i => [...items.keys()][i],
            getItem: key => items.get(key), setItem: (key, value) => items.set(key, value), removeItem: key => items.delete(key) };
        const quoteStore = recoveryStore(btoa('x'.repeat(32)), storage, 'assistant.web.quotes.v1');
        let pending, observed, interrupted, elapsed = 0;
        const calls = [];
        const services = {
            store: empty, recordStore: empty, quoteStore, elapsed: () => elapsed,
            send: async (path, body) => {
                calls.push(path);
                if (path === 'capabilities') return reply(sale.enabled);
                if (path === 'records/capabilities') throw Error('NOT_FOUND');
                if (path === 'quotes/capabilities') return reply(examples.capabilities[index % 2].response);
                if (path === 'quotes/prepare') return reply(response);
                if (path === 'quotes/revise') {
                    if (!interrupted) {
                        interrupted = structuredClone(body);
                        throw Error('UNAVAILABLE');
                    }
                    assert.deepEqual(body, interrupted);
                    return reply(revision.response);
                }
                if (path === 'quotes/confirm') {
                    const { request_key, client_event_id, payload_digest } = body;
                    pending = { ...receipt, request_key, client_event_id, payload_digest };
                    throw Error('UNAVAILABLE');
                }
                if (path === 'quotes/status') return reply(observed, 'changed');
                throw Error('Unexpected route');
            },
        };
        const ui = workspace({ ...config, quotes: true }, services);
        await ui.start();
        ui.chooseRecord(action);
        assert.ok(ui.isQuoteStatus());
        Object.assign(ui.recordForm, request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        elapsed = 180000;
        await ui.saveRecord(ui.recordCard.review_ref);
        assert.equal(ui.phase, 'recordStale');
        assert.equal(items.size, 0);
        await ui.editRecord();
        assert.equal(ui.phase, 'recordInterrupted');
        await ui.retryRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        await ui.saveRecord(ui.recordCard.review_ref);
        assert.equal(ui.phase, 'recordPending', ui.error);
        const proof = await quoteStore.read();
        assert.equal(proof.quote_version, 1);
        assert.equal(proof.target_digest, await digest(receipt.record));
        for (const key of ['action_ref', 'quotation_number', 'form', 'customer', 'total', 'terms', 'action']) assert.ok(!(key in proof));
        const restored = workspace({ ...config, enabled: false, records: false, quotes: false }, services);
        await restored.start();
        const wrong = [null, { ...receipt.record, number: receipt.record.number.slice(1) },
            { ...receipt.record, id: config.actor }];
        for (const record of wrong) {
            observed = { ...pending, record };
            await restored.checkRecord();
            assert.equal(restored.phase, 'recordPending');
            assert.equal(items.size, 1);
        }
        observed = pending;
        await restored.checkRecord();
        assert.equal(restored.phase, 'recordSaved', restored.error);
        assert.equal(restored.recordStatus, 'changed');
        assert.equal(restored.savedRecordUrl(), null);
        assert.equal(items.size, 0);
        for (const verb of ['confirm', 'capabilities']) assert.equal(calls.filter(path => path === 'quotes/' + verb).length, 1);
    });
}
