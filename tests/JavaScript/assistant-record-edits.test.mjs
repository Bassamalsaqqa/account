import test from 'node:test';
import assert from 'node:assert/strict';
import reselect from '../../contracts/assistant/sale_reselect/v1/cases.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import catalog from '../../contracts/assistant/catalog/v1/examples.json' with { type: 'json' };
import drafts from '../../contracts/assistant/drafts/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { digest, post, validRecord } from '../../resources/js/assistant/protocol.js';
import { checkRecordReview, recordRequest, targetProof, verifyResult } from '../../resources/js/assistant/record-terms.js';
import { recordRecovery } from '../../resources/js/assistant/record-recovery.js';
import { recoveryStore } from '../../resources/js/assistant/recovery.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-29T09:02:00Z';
const result = card => ({ card, started: time, time, shopDate: time.slice(0, 10), recordStatus: 'draft' });
const scope = { company: sale.enabled.company.id, actor: sale.enabled.actor.id };

test('stock changes require an exact SKU and nonempty, bounded changes', () => {
    const edit = (changes, sku = 'A-1') => recordRequest('product.edit', { sku, changes });
    const request = edit({ name_en: '', sale_price: '0' });
    assert.equal(request.catalog_version, 1);
    assert.deepEqual(request.form, { sku: 'A-1', changes: { sale_price: '0.00' } });
    for (const changes of [{}, { name_ar: ' ' }, { sale_price: '100000000000000.00' }, { phone: '123' }]) {
        assert.throws(() => edit(changes));
    }
    assert.throws(() => edit({ name_en: 'New' }, ' A-1'));
});

for (const [i, { request, response }] of drafts.prepare.entries()) {
    test(request.action + ' binds the exact source and rejects remapped or inconsistent terms', async () => {
        const source = drafts.open[i].response;
        assert.ok(validRecord(source, 'OpenResponse'));
        const check = card => checkRecordReview(result(card), scope, request, null, false, source);
        await check(response);
        for (const mutate of [
            terms => { terms.source.id = scope.actor; },
            terms => { terms.before.total = '0.00'; },
            terms => { terms.after.customer.id = scope.actor; },
            terms => { terms.after.lines[0].product.id = scope.actor; },
        ]) {
            const card = structuredClone(response);
            mutate(card.terms);
            card.review_digest = await digest({ action: card.action, terms: card.terms });
            await assert.rejects(check(card));
        }
        const receipt = drafts.confirm[i].response;
        const proof = await targetProof(response);
        const parent = { ...receipt, ...proof, dispatched: time,
            action_digest: await digest({ action: receipt.action, review_digest: receipt.review_digest }) };
        assert.equal(await verifyResult(result(receipt), parent), 'draft');
        await assert.rejects(verifyResult(result({ ...receipt, record: { ...receipt.record, id: scope.actor } }), parent));
    });

    test(request.action + ' recovered receipt reopens only through the latest operation', async () => {
        const receipt = drafts.confirm[i].response;
        const proof = { ...await targetProof(response), dispatched: time,
            action_digest: await digest({ action: receipt.action, review_digest: receipt.review_digest }) };
        for (const key of ['protocol_version', 'draft_version', 'operation_ref', 'review_ref', 'revision',
            'company_id', 'request_key', 'client_event_id', 'payload_digest', 'review_digest']) proof[key] = receipt[key];
        const opened = structuredClone(drafts.open[i].response);
        opened.source.operation_ref = receipt.operation_ref;
        opened.terms = drafts.revise[i].response.terms.after;
        const calls = [];
        let failure;
        const ui = workspace({ ...scope, enabled: true, records: true, drafts: true, canChangePrice: true }, {
            store: { read: async () => null }, recordStore: { read: async () => null },
            draftStore: { read: async () => proof, forget: async () => i ? 2 : 0 },
            send: async (path, body) => {
                calls.push([path, body]);
                if (failure && path === 'drafts/open') throw failure;
                return result({ 'drafts/status': receipt, 'drafts/capabilities': drafts.capabilities[0].response,
                    'drafts/open': opened }[path]);
            },
        });
        await ui.start();
        await ui.checkRecord();
        assert.equal(ui.phase, 'recordSaved');
        await ui.openDraft();
        assert.equal(ui.phase, 'recordEdit');
        assert.deepEqual(calls.at(-1), ['drafts/open', { ...drafts.open[i].request, source: receipt.operation_ref }]);
        assert.deepEqual(ui.recordForm, opened.terms.form);
        ui.recordForm.due_date = '2027-01-20';
        let focused = false;
        ui.$nextTick = callback => callback();
        ui.$refs = { recordTitle: { closest: () => null, focus: () => focused = true, scrollIntoView() {} } };
        ui.cancelRecord();
        assert.ok(focused);
        assert.ok(ui.terminal);
        assert.equal(ui.attemptCount, i ? 2 : 0);
        assert.deepEqual(ui.recordCard, receipt);
        assert.equal(ui.recordForm, null);
        assert.equal(ui.reopenAction(), request.action);
        failure = Object.assign(Error('CANNOT_PREPARE'), { status: 422 });
        await ui.openDraft();
        assert.equal(ui.error, 'record_draft_unavailable');
        assert.equal(ui.reopenAction(), '');
        assert.deepEqual(ui.recordCard, receipt);
        await ui.newConversation();
        assert.equal(ui.phase, 'recordPending');
        await ui.checkRecord();
        failure = Object.assign(Error('DENIED_WITHOUT_DATA'), { status: i ? 403 : 401 });
        await ui.openDraft();
        assert.equal(ui.phase, 'blocked');
        assert.equal(ui.error, 'DENIED_WITHOUT_DATA');
        assert.equal(ui.recordCard, null);
    });
}

test('only the pinned draft and catalog operations and disjoint references travel on the wire', async () => {
    for (const [family, examples] of Object.entries({ drafts, catalog })) {
        for (const [verb, pairs] of Object.entries(examples)) {
            for (const { request, response } of pairs) {
                const reply = await post(family + '/' + verb, request, 'csrf', async () => Response.json(response, {
                    headers: { 'Cache-Control': 'no-store', 'X-Assistant-Time': time,
                        'X-Assistant-Started-At': time, 'X-Assistant-Shop-Date': time.slice(0, 10) },
                }));
                assert.deepEqual(reply.card, response);
            }
        }
    }
    const { request } = drafts.prepare[0];
    await assert.rejects(post('drafts/prepare', { ...request, request_key: request.form.source }, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('drafts/open', { ...drafts.open[0].request, request_key: request.request_key }, 'csrf', assert.fail), /INVALID_REQUEST/);
    await assert.rejects(post('catalog/prepare', request, 'csrf', assert.fail), /INVALID_REQUEST/);
});

const memory = () => ({
    read() { return this.pending; },
    save(data) { this.pending = structuredClone(data); },
    forget() { this.pending = null; },
});
const event = ({ request_key, client_event_id, payload_digest }) => ({ request_key, client_event_id, payload_digest });

test('catalog revision, lost save, restricted lookup and target binding survive unavailable sibling profiles', async () => {
    const config = { ...scope, enabled: true, records: true, drafts: true, catalog: true };
    let receipt;
    const calls = [];
    const services = {
        store: memory(), recordStore: memory(), catalogStore: memory(),
        send: async (path, body) => {
            calls.push(path);
            if (path === 'capabilities') return result(sale.enabled);
            if (!path.startsWith('catalog/')) throw Error('NOT_FOUND');
            const verb = path.split('/')[1];
            if (verb === 'confirm') {
                receipt = { ...catalog.confirm[0].response, ...event(body) };
                throw Error('UNAVAILABLE');
            }
            const card = verb === 'status' ? receipt : catalog[verb][0].response;
            const stamp = '2026-12-30T09:02:00Z';
            return { card, started: stamp, time: stamp, shopDate: stamp.slice(0, 10), recordStatus: 'active' };
        },
    };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord('product.edit');
    for (const verb of ['prepare', 'revise']) {
        if (verb === 'revise') ui.editRecord();
        ui.recordForm = structuredClone(catalog[verb][0].request.form);
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
    }
    await ui.saveRecord(ui.recordCard.review_ref);
    assert.equal(ui.phase, 'recordPending');
    assert.equal(services.recordStore.pending, undefined);
    for (const key of ['action_ref', 'form', 'terms', 'sku', 'action']) assert.ok(!(key in services.catalogStore.pending));
    const restored = workspace({ ...config, enabled: false, records: false, catalog: false }, services);
    await restored.start();
    const original = receipt;
    receipt = { ...receipt, record: { ...receipt.record, number: '105' } };
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordPending');
    receipt = original;
    await restored.checkRecord();
    assert.equal(restored.phase, 'recordSaved');
    assert.equal(restored.recordStatus, 'active');
    assert.equal(calls.filter(path => path === 'catalog/confirm').length, 1);
});

test('a sale draft can be edited twice only from the latest receipt, without manual price substitution', async () => {
    const config = { ...scope, enabled: true, records: true, drafts: true, canChangePrice: false };
    let current = structuredClone(drafts.open[0].response);
    let review, original, proof, manual = false;
    const sources = [];
    const attempts = [];
    let supported = false;
    const services = {
        store: memory(), recordStore: memory(), draftStore: memory(),
        send: async (path, body) => {
            if (path === 'capabilities') return result(sale.enabled);
            if (path === 'records/capabilities') return result(records.capabilities[0].response);
            if (path === 'drafts/capabilities') return { ...result(drafts.capabilities[0].response), reselection: supported };
            if (path === 'records/status') return result(original);
            if (path === 'drafts/open') {
                sources.push(body.source);
                if (body.source !== current.source.operation_ref) throw Object.assign(Error('STALE_REVIEW'), { status: 409 });
                const opened = structuredClone(current);
                if (manual) {
                    opened.terms.form.lines[0].unit_price = opened.terms.lines[0].unit_price;
                    opened.terms.lines[0].basis = 'manual';
                }
                return result(opened);
            }
            if (path.endsWith('/prepare')) {
                if (body.reselect_lines) {
                    attempts.push(structuredClone(body));
                    if (attempts.length > 1) return { ...result(review), reselection: true };
                }
                const create = path === 'records/prepare';
                review = structuredClone(create ? records.prepare[4].response : drafts.prepare[0].response);
                review.operation_ref = create ? current.source.operation_ref : crypto.randomUUID();
                review.review_ref = crypto.randomUUID();
                if (create) review.terms = current.terms;
                else {
                    review.terms.source = current.source;
                    review.terms.before = current.terms;
                    review.terms.after = structuredClone(current.terms);
                    review.terms.after.form = body.form.proposed;
                }
                review.review_digest = await digest({ action: review.action, terms: review.terms });
                return result(review);
            }
            if (path.endsWith('/confirm')) {
                const receipt = structuredClone(path === 'records/confirm' ? records.confirm[4].response : drafts.confirm[0].response);
                Object.assign(receipt, event(body), { operation_ref: body.operation_ref, review_ref: body.review_ref,
                    revision: body.revision, review_digest: body.review_digest, record: { id: current.source.id, number: null } });
                if (path === 'records/confirm') {
                    original = receipt;
                    proof = services.recordStore.pending;
                }
                current = { ...current, source: { ...current.source, operation_ref: body.operation_ref },
                    terms: review.terms.after ?? review.terms };
                return result(receipt);
            }
            throw Error('unexpected path');
        },
    };
    const ui = workspace(config, services);
    await ui.start();
    ui.chooseRecord('sale.edit');
    assert.equal(ui.phase, 'idle');
    ui.chooseRecord('sale.draft');
    ui.recordForm = structuredClone(current.terms.form);
    const save = async () => {
        await ui.prepareRecord();
        assert.equal(ui.phase, 'recordReview', ui.error);
        await ui.saveRecord(ui.recordCard.review_ref);
        assert.equal(ui.phase, 'recordSaved', ui.error);
    };
    await save();
    const initial = current.source.operation_ref;
    manual = true;
    await ui.openDraft();
    assert.equal(ui.error, 'record_manual_price');
    assert.equal(ui.recordForm, null);
    manual = false;
    for (const due of ['2027-01-10', '2027-01-12']) {
        const latest = current.source.operation_ref;
        await ui.openDraft();
        assert.equal(ui.phase, 'recordEdit', ui.error);
        assert.equal(sources.at(-1), latest);
        assert.deepEqual(ui.recordForm, current.terms.form);
        ui.recordForm.due_date = due;
        if (due === '2027-01-10') {
            // An edited selector is untrusted even if typed back verbatim.
            const product = ui.recordForm.lines[0].product;
            ui.editSaleProduct(0);
            ui.recordForm.lines[0].product = 'different';
            ui.recordForm.lines[0].product = product;
            await ui.prepareRecord();
            assert.equal(ui.phase, 'recordEdit');
            assert.equal(attempts.length, 0);
            supported = true;
            await ui.prepareRecord();
            assert.equal(ui.phase, 'recordInterrupted');
            assert.equal(attempts.length, 1);
            assert.deepEqual(attempts[0].reselect_lines, [0]);
            await ui.retryRecord();
            assert.equal(attempts.length, 2);
            assert.deepEqual(attempts[0], attempts[1]);
            assert.equal(ui.phase, 'recordReview', ui.error);
            await ui.saveRecord(ui.recordCard.review_ref);
            assert.equal(ui.phase, 'recordSaved', ui.error);
        } else {
            await save();
            assert.equal(attempts.length, 2);
        }
        assert.notEqual(current.source.operation_ref, latest);
    }
    // A second tab saw the receipt before the first tab saved either change.
    services.recordStore.pending = proof;
    const stale = workspace(config, services);
    await stale.start();
    await stale.checkRecord();
    await stale.openDraft();
    assert.equal(sources.at(-1), initial);
    assert.equal(stale.error, 'record_draft_unavailable');
    assert.equal(stale.phase, 'recordSaved');
    assert.equal(stale.reopenAction(), '');
    assert.equal(stale.recordForm, null);
});

test('encrypted attempts remain reachable across damaged entries, profiles and disabled discovery', async () => {
    const data = new Map();
    const browser = {
        get length() { return data.size; },
        key: i => [...data.keys()][i],
        getItem: key => data.get(key),
        setItem: (key, value) => data.set(key, value),
        removeItem: key => data.delete(key),
    };
    const store = name => recoveryStore(btoa('a'.repeat(32)), browser, 'assistant.web.' + name + '.v1');
    const services = { recordStore: store('records'), draftStore: store('drafts'), catalogStore: store('catalog') };
    const recovery = recordRecovery(scope, services);
    for (const key of ['record_version', 'draft_version', 'draft_version', 'catalog_version']) {
        await recovery.save({ [key]: 1, company_id: scope.company, client_event_id: crypto.randomUUID(),
            target_digest: await digest('test') });
    }
    for (const key of data.keys()) if (key.startsWith('assistant.web.drafts.')) data.set(key, 'broken');
    const restored = recordRecovery(scope, services);
    let page = await restored.browse(null, 0);
    assert.equal(page.count, 4);
    for (const position of [2, 3, 4, 3, 2, 1]) {
        page = await restored.browse(page.saved, position > page.position ? 1 : -1);
        assert.equal(page.position, position);
        if ([2, 3].includes(position)) assert.ok(page.damaged);
        else assert.equal(position === 1 ? page.saved.record_version : page.saved.catalog_version, 1);
    }
    assert.equal(data.size, 4);
});

test('a quantity revision keeps both same-name sale products in their original positions', async () => {
    const index = records.prepare.findIndex(example => example.request.action === 'sale.draft');
    const previous = structuredClone(records.prepare[index].response);
    const { request, response } = structuredClone(records.revise[index]);
    const second = structuredClone(previous.terms.lines[0]);
    second.product.id = '01JSZX6QRP3T8X14AA00000035';
    for (const [card, total] of [[previous, '16.00'], [response, '20.00']]) {
        card.terms.lines.push(structuredClone(second));
        card.terms.form.lines.push(structuredClone(previous.terms.form.lines[0]));
        card.terms.subtotal = card.terms.total = total;
        card.review_digest = await digest({ action: card.action, terms: card.terms });
    }
    const check = async card => {
        card.review_digest = await digest({ action: card.action, terms: card.terms });
        return checkRecordReview(result(card), scope, { ...request, form: card.terms.form }, previous);
    };
    await check(response);
    const bySku = structuredClone(response);
    bySku.terms.form.lines[1].product = 'ST-302';
    await check(bySku);
    bySku.terms.lines[1].product.id = scope.actor;
    await assert.rejects(check(bySku));
    const swapped = structuredClone(response);
    swapped.terms.lines[0].product.id = second.product.id;
    swapped.terms.lines[1].product.id = previous.terms.lines[0].product.id;
    await assert.rejects(check(swapped));
    response.terms.form.lines.pop();
    response.terms.lines.pop();
    response.terms.subtotal = response.terms.total = '12.00';
    await assert.rejects(check(response));
});

function sameNameEditor(selectors, saved = false) {
    const ui = workspace({ ...scope, enabled: true, records: true, drafts: true });
    const snapshot = names => ({
        form: { lines: names.map(product => ({ product, quantity: '1' })) },
        lines: ['A', 'B'].map(id => ({ product: { id, label: 'A4 paper' } })),
    });
    const current = snapshot(selectors);
    const terms = saved ? { before: snapshot(['A4 paper', 'A4 paper']), after: current } : current;
    const action = saved ? 'sale.edit' : 'sale.draft';
    return Object.assign(ui, {
        phase: 'recordEdit', recordActions: [action], recordAction: action,
        recordCard: { terms }, recordForm: structuredClone(current.form),
        run: stage => stage,
    });
}

test('a shifted same-name row keeps its own reference and cannot reuse a saved positional pin', () => {
    const ui = sameNameEditor(['ST-301', 'A4 paper'], true);
    ui.recordForm.lines[1].quantity = '3';
    assert.equal(ui.prepareRecord(), 'recordPrepare');
    ui.changeRecordLine(0);
    ui.changeRecordLine();
    ui.recordForm.lines[1].product = 'ST-302';
    assert.equal(ui.saleEditReference(0), 'B');
    assert.equal(ui.saleEditReference(1), '');
    assert.equal(ui.prepareRecord(), undefined);
    assert.equal(ui.error, 'record_reselect_product');
    assert.equal(ui.recordProblem, '0-product');
    ui.recordForm.lines[0].product = 'ST-302';
    assert.equal(ui.saleEditReference(0), '');
    assert.equal(ui.prepareRecord(), 'recordPrepare');
});

test('replacing a duplicate requires a code on the surviving name, even without removing a row', () => {
    const ui = sameNameEditor(['A4 paper', 'A4 paper']);
    ui.recordForm.lines[1].product = 'ST-303';
    assert.equal(ui.prepareRecord(), undefined);
    assert.equal(ui.recordProblem, '0-product');
    ui.recordForm.lines[0].product = 'ST-301';
    assert.equal(ui.prepareRecord(), 'recordPrepare');
});

test('reentering a unique SKU after recreating its row allows review', () => {
    const ui = sameNameEditor(['ST-301', 'ST-302']);
    ui.changeRecordLine(1);
    ui.changeRecordLine();
    ui.recordForm.lines[1].product = 'ST-302';
    assert.equal(ui.saleEditReference(1), '');
    assert.equal(ui.prepareRecord(), 'recordPrepare');
});

for (const saved of [false, true]) {
    const kind = saved ? 'saved' : 'fresh';

    test(kind + ' recreated row accepts a unique SKU identical to its display name', () => {
        const ui = sameNameEditor(['ST-301', 'ST-302'], saved);
        const terms = ui.recordCard.terms;
        for (const snapshot of saved ? [terms.before, terms.after] : [terms]) {
            snapshot.lines[1].product.label = 'ST-302';
            snapshot.form.lines[1].product = 'ST-302';
        }
        ui.changeRecordLine(1);
        ui.changeRecordLine();
        ui.recordForm.lines[1].product = 'ST-302';
        assert.equal(ui.prepareRecord(), 'recordPrepare');
    });

    test(kind + ' recreated row blocks a SKU matching another product name', () => {
        const ui = sameNameEditor(['ST-301', 'ST-302'], saved);
        const terms = ui.recordCard.terms;
        (terms.before ?? terms).lines[0].product.label = 'ST-302';
        ui.changeRecordLine(1);
        ui.changeRecordLine();
        ui.recordForm.lines[1].product = 'ST-302';
        assert.equal(ui.prepareRecord(), undefined);
        assert.equal(ui.recordProblem, '1-product');
    });
}

test('sale reselection requires a strict mask, scoped action and matching acknowledgement', async () => {
    const headers = { 'Cache-Control': 'no-store', 'X-Assistant-Time': time,
        'X-Assistant-Started-At': time, 'X-Assistant-Shop-Date': time.slice(0, 10) };
    for (const path of reselect.discovery) {
        const { request, response } = (path.startsWith('drafts/') ? drafts : records).capabilities[0];
        for (const echo of [null, '1']) {
            const answer = await post(path, request, 'csrf', async (_, options) => {
                assert.equal(options.headers[reselect.header], '1');
                assert.deepEqual(JSON.parse(options.body), request);
                return Response.json(response, { headers: echo ? { ...headers, [reselect.header]: echo } : headers });
            });
            assert.equal(answer.reselection, !!echo);
        }
    }
    for (const [path, action] of Object.entries(reselect.actions)) {
        const [family, verb] = path.split('/');
        const { request, response } = (family === 'drafts' ? drafts : records)[verb].find(x => x.request.action === action);
        const flagged = { ...request, reselect_lines: [0] };
        for (const echo of [null, '2', '1, 1', '1']) {
            let sends = 0;
            const attempt = post(path, flagged, 'csrf', async (_, options) => {
                sends++;
                assert.equal(options.headers[reselect.header], '1');
                assert.deepEqual(JSON.parse(options.body), flagged);
                return Response.json(response, { headers: echo ? { ...headers, [reselect.header]: echo } : headers });
            });
            if (echo === '1') assert.deepEqual((await attempt).card, response);
            else await assert.rejects(attempt, /UNAVAILABLE/);
            assert.equal(sends, 1);
        }
        for (const mask of [...reselect.invalidForTwoLines, Array(1), [0, ,], Array(13)]) {
            await assert.rejects(post(path, { ...request, reselect_lines: mask }, 'csrf', assert.fail), /INVALID_REQUEST/);
        }
    }
    await assert.rejects(post('records/prepare', { ...records.prepare[4].request, reselect_lines: [0] }, 'csrf', assert.fail), /INVALID_REQUEST/);
});
