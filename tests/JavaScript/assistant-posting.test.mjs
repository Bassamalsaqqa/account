import test from 'node:test';
import assert from 'node:assert/strict';
import posting from '../../contracts/assistant/posting/v1/examples.json' with { type: 'json' };
import records from '../../contracts/assistant/records/v1/examples.json' with { type: 'json' };
import drafts from '../../contracts/assistant/drafts/v1/examples.json' with { type: 'json' };
import { digest, validRecord } from '../../resources/js/assistant/protocol.js';
import { actionDigest, checkRecordReview, endpoint, event, postingAction as action, postingVersion as version,
    targetProof } from '../../resources/js/assistant/record-terms.js';
import { references } from '../../resources/js/assistant/sale.js';
import { workspace } from '../../resources/js/assistant/workspace.js';

const time = '2026-12-29T09:02:00Z';
const reply = (card, recordStatus) => ({ card, recordStatus, time, started: time, shopDate: time.slice(0, 10) });
const { company, actor } = records.capabilities[0].response;
const config = { enabled: true, workflows: true, records: true, drafts: true, posting: true,
    company: company.id, actor: actor.id, canChangePrice: true };
const memory = pending => ({
    pending, read() { return this.pending; }, save(data) { this.pending = structuredClone(data); },
    forget() { this.pending = null; return 0; },
});

test('posting accepts all pinned warnings only for matching invoice terms', () => {
    assert.equal(posting.prepare.length, 6);
    for (const { response } of posting.prepare) {
        assert.ok(validRecord(response, 'Review'));
        const card = structuredClone(response);
        const hasDueDate = card.terms.invoice.form.due_date !== null;
        for (const warnings of [hasDueDate ? ['no_due_date'] : [],
            ['credit_limit_exceeded', 'credit_limit_check_unavailable'], ['no_due_date', 'credit_limit_exceeded'],
            ['no_due_date', 'no_due_date'], ['unrecognized']]) {
            card.terms.warnings = warnings;
            assert.equal(validRecord(card, 'Review'), false);
        }
        const malformed = structuredClone(response);
        delete malformed.terms.invoice.form.due_date;
        assert.equal(validRecord(malformed, 'Review'), false);
    }
});

async function fixture(edit = false, legacy = false, status = 'draft') {
    const examples = edit ? drafts : records;
    const index = examples.confirm.findIndex(pair => pair.response.action === (edit ? 'sale.edit' : 'sale.draft'));
    const receipt = examples.confirm[index].response;
    const original = examples.revise[index].response;
    const invoice = original.terms.after ?? original.terms;
    const proof = { ...await targetProof(original), ...references(receipt), ...event(receipt),
        ...(edit ? { draft_version: 1 } : { record_version: 1 }), protocol_version: 1,
        company_id: company.id, action_digest: await actionDigest(receipt), review_digest: receipt.review_digest,
        dispatched: time, expires_at: original.expires_at };
    if (legacy) delete proof.invoice_digest;
    const terms = { source: { ...receipt.record, operation_ref: receipt.operation_ref }, invoice, settlement: 'deferred',
        paid: '0.00', amount_due: invoice.total, warnings: edit ? [] : ['credit_limit_exceeded', 'no_due_date'] };
    const review = { ...version, company, actor, action, kind: 'record_review', state: 'awaiting_confirmation',
        operation_ref: crypto.randomUUID(), review_ref: crypto.randomUUID(), revision: 1,
        action_ref: original.action_ref, expires_at: original.expires_at, terms, review_digest: await digest({ action, terms }) };
    const calls = [];
    const services = {
        elapsed: () => 0, store: memory(), postingStore: memory(), [edit ? 'draftStore' : 'recordStore']: memory(proof),
        async send(path, body) {
            calls.push([path, body]);
            if (path === (edit ? 'drafts/status' : 'records/status')) return reply(receipt, status);
            if (path === 'drafts/capabilities') return reply(drafts.capabilities[0].response);
            if (path === 'posting/capabilities') return reply({ ...version, company, actor, kind: 'record_capabilities', actions: [action] });
            if (path === 'posting/prepare') return reply(review);
            if (path === 'posting/cancel') return reply({ ...version, ...references(review), kind: 'record_status', state: 'cancelled' });
            if (path === 'posting/status') return services.observation;
            throw Error('UNAVAILABLE');
        },
    };
    const options = { ...config };
    const ui = workspace(options, services);
    await ui.start();
    await ui.checkRecord();
    assert.equal(ui.phase, 'recordSaved');
    return { ui, options, calls, services, review, receipt, invoiceDigest: proof.invoice_digest ?? receipt.review_digest };
}

for (const edit of [false, true]) {
    test('credit review is receipt-only and withdraws back to the saved ' + (edit ? 'edit' : 'draft'), async () => {
        const { ui, calls, review, receipt } = await fixture(edit);
        assert.equal(ui.newRecordActions().includes(action), false);
        assert.equal(ui.reopenAction(), 'sale.edit');
        assert.equal(ui.canReviewCredit(), true);
        const count = calls.length;
        ui.recordCard = { ...receipt, operation_ref: crypto.randomUUID() };
        await ui.reviewCredit();
        ui.recordCard = receipt;
        ui.recordStatus = 'changed';
        await ui.reviewCredit();
        assert.equal(calls.length, count);
        ui.recordStatus = 'draft';
        await ui.reviewCredit();
        assert.equal(ui.phase, 'recordReview');
        assert.deepEqual(calls.at(-1)[1].form, { source: receipt.operation_ref });
        ui.editRecord();
        await ui.saveRecord(review.review_ref);
        await ui.saveRecord(review.review_ref, { type: 'click', isTrusted: false });
        assert.equal(calls.length, count + 1);
        await ui.cancelRecord();
        assert.equal(calls.at(-1)[0], 'posting/cancel');
        assert.equal(ui.reopenAction(), 'sale.edit');
        assert.deepEqual(ui.recordCard, receipt);
    });
}

test('an older edit receipt without a saved-side comparison still supports editing', async () => {
    const { ui, calls } = await fixture(true, true);
    assert.equal(ui.reopenAction(), 'sale.edit');
    assert.equal(ui.canReviewCredit(), false);
    assert.ok(!calls.some(([path]) => path.startsWith('posting/')));
});

test('pausing an open review removes the invoice details and leaves only withdrawal', async () => {
    const { ui, options, review, calls } = await fixture();
    await ui.reviewCredit();
    options.posting = false;
    await ui.start();
    assert.equal(ui.phase, 'recordPaused');
    assert.equal(ui.recordCard, null);
    await ui.saveRecord(review.review_ref, { type: 'click', isTrusted: true });
    await ui.cancelRecord();
    assert.equal(ui.phase, 'recordCancelled');
    assert.deepEqual(calls.slice(-2).map(([path]) => path), ['posting/prepare', 'posting/cancel']);
});

test('even a fresh digest cannot substitute a different invoice, source, settlement or warnings', async () => {
    const { receipt, invoiceDigest, review } = await fixture();
    const request = { ...version, action, request_key: crypto.randomUUID(), form: { source: receipt.operation_ref } };
    const check = (card, scope = config) => checkRecordReview(reply(card), scope, request, null, false, { receipt, invoiceDigest });
    await check(review);
    for (const gate of ['posting', 'enabled', 'records', 'drafts', 'workflows']) await assert.rejects(check(review, { ...config, [gate]: false }));
    for (const mutate of [
        t => { t.source.operation_ref = crypto.randomUUID(); }, t => { t.source.id = actor.id; },
        t => { t.invoice.customer.id = actor.id; }, t => { t.invoice.warehouse.id = actor.id; },
        t => { t.invoice.lines[0].product.id = actor.id; }, t => { t.invoice.lines[0].total = '0.00'; },
        t => { t.amount_due = '0.00'; }, t => { t.paid = '1.00'; }, t => { t.settlement = 'cash'; },
        t => t.warnings.reverse(), t => t.warnings.pop(), t => t.warnings.push('no_due_date'),
        t => t.warnings.splice(1, 0, 'credit_limit_check_unavailable'),
    ]) {
        const card = structuredClone(review);
        mutate(card.terms);
        card.review_digest = await digest({ action, terms: card.terms });
        await assert.rejects(check(card));
    }
    for (const verb of ['open', 'revise']) assert.throws(() => endpoint(version, verb));
});

for (const lifecycle of ['posted', 'void']) test(lifecycle + ' — a lost confirmation survives a pause and clears only on proof of the original numbered invoice', async () => {
    const { ui, services, calls, review, receipt } = await fixture();
    await ui.reviewCredit();
    await ui.saveRecord(review.review_ref, { type: 'click', isTrusted: true });
    assert.equal(ui.phase, 'recordPending');
    const [path, command] = calls.at(-1);
    assert.equal(path, 'posting/confirm');
    assert.ok(validRecord(command, 'ConfirmRequest'));
    const saved = services.postingStore.pending;
    assert.equal(saved.source_ref, receipt.operation_ref);
    assert.ok(!('terms' in saved || 'action_ref' in saved));
    const next = workspace({ ...config, enabled: false, posting: false }, services);
    await next.start();
    assert.equal(next.phase, 'recordPending');
    const result = { ...version, ...event(command), ...references(review), action, kind: 'record_result', state: 'saved',
        review_digest: review.review_digest, company_id: company.id, saved_at: time, record: { id: receipt.record.id, number: 'INV-2026-000001' } };
    for (const observation of [reply(result, 'draft'), reply({ ...result, client_event_id: crypto.randomUUID() }, 'posted'),
        reply({ ...result, record: { ...result.record, id: actor.id } }, 'posted')]) {
        services.observation = observation;
        await next.checkRecord();
        assert.equal(next.phase, 'recordPending');
        assert.equal(services.postingStore.pending, saved);
    }
    services.observation = reply(result, lifecycle);
    await next.checkRecord();
    assert.equal(next.phase, 'recordSaved');
    assert.equal(next.recordStatus, lifecycle);
    assert.equal(services.postingStore.pending, null);
    assert.equal(calls.filter(([path]) => path === 'posting/confirm').length, 1);
    assert.deepEqual(event(calls.at(-1)[1]), event(command));
});

for (const edit of [false, true]) test('removed sale cannot be reopened or posted, edit=' + edit, async () => {
    const { ui } = await fixture(edit, false, 'removed');
    assert.equal(ui.recordStatus, 'removed');
    assert.equal(ui.savedRecordUrl(), null);
    assert.equal(ui.canReviewCredit(), false);
    assert.equal(ui.reopenAction(), '');
});
