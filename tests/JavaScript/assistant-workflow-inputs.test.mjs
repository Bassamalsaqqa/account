import test from 'node:test';
import assert from 'node:assert/strict';
import examples from '../../contracts/assistant/workflows/v1/examples.json' with { type: 'json' };
import sale from '../../contracts/assistant/v1/examples/sale.json' with { type: 'json' };
import { cashDraft, composeCash } from '../../resources/js/assistant/workflow-inputs.js';
import { workspace } from '../../resources/js/assistant/workspace.js';
import { cashInstruction, checkWorkReview } from '../../resources/js/assistant/workflows.js';
import { digest } from '../../resources/js/assistant/protocol.js';

const time = '2026-12-29T08:02:00Z';
const scope = { company: sale.enabled.company.id, actor: sale.enabled.actor.id, enabled: true, workflows: true };
const receipt = examples.prepare[0].response;

test('every guided direction round-trips through the existing English and Arabic review checks', async () => {
    for (const { response: card } of examples.prepare) {
        for (const locale of ['en', 'ar']) {
            const draft = cashDraft(card.terms);
            if (locale === 'ar') draft.amount = draft.amount.replace(/\d/g, n => '٠١٢٣٤٥٦٧٨٩'[n]).replace('.', '٫');
            const { text } = composeCash(card.action, draft, locale);
            assert.equal(cashInstruction(text), card.action);
            assert.ok(text.includes(locale === 'ar' ? 'شيكل' : 'ILS'));
            await checkWorkReview(card, scope, card.action, null, text, time, time.slice(0, 10));
        }
    }
});

test('both payments require an explicit choice and bind the invoice literally', async () => {
    for (const { response } of examples.prepare.slice(0, 2)) {
        const card = structuredClone(response);
        const { action, terms } = card;
        const draft = cashDraft(terms);
        draft.allocation = '';
        assert.equal(composeCash(action, draft).field, 'allocation');
        draft.allocation = 'invoice';
        assert.equal(composeCash(action, draft).field, 'invoice');
        draft.invoice = '00042';
        terms.allocations = [{ ...terms.counterparty, label: draft.invoice, amount: terms.amount, outstanding: terms.amount }];
        terms.unallocated = '0.00';
        card.review_digest = await digest({ action, terms });
        for (const locale of ['ar', 'en']) {
            const { text } = composeCash(action, draft, locale);
            assert.ok(text.endsWith('"00042"'));
            await checkWorkReview(card, scope, action, null, text, time, terms.date);
            await assert.rejects(checkWorkReview(card, scope, action, null, text.replace('00042', '42'), time, terms.date));
        }
    }
});

test('rejects unsafe labels, overlong or inexact amounts and identical accounts before review', () => {
    const draft = cashDraft(receipt.terms);
    for (const other of [' A', 'A ', 'A" into "B', 'A\nB', 'A\u202eB', '<A>', 'A'.repeat(121), '---']) {
        assert.equal(composeCash(receipt.action, { ...draft, other }).field, 'other');
    }
    for (const amount of ['', '0', '١٫٢٣٤', '-1', '1e2', '1234567890123', '1 today']) {
        assert.equal(composeCash(receipt.action, { ...draft, amount }).field, 'amount');
    }
    const transfer = examples.prepare[3].response;
    const move = cashDraft(transfer.terms);
    assert.equal(composeCash(transfer.action, { ...move, other: move.account }).field, 'other');
    assert.equal(composeCash(transfer.action, { ...move, amount: '12345678901234.99' }).text,
        'Record internal transfer 12345678901234.99 ILS from "Cash - ILS" to "Main Bank" today');
});

async function fixture(denial) {
    const calls = [];
    const ui = workspace(scope, {
        store: { read: async () => undefined },
        send: async (path, body) => {
            calls.push({ path, body });
            if (denial === 'DENIED_WITHOUT_DATA' && path === 'workflows/prepare') throw Error(denial);
            if (['lost', 'CANNOT_PREPARE'].includes(denial) && path === 'workflows/revise'
                && calls.filter(c => c.path === path).length === 1) throw Error(denial);
            if (denial === 'stale' && path === 'workflows/revise') throw Error('STALE_REVIEW');
            const card = path === 'capabilities' ? sale.enabled : examples[path.split('/')[1]][0].response;
            return { card: structuredClone(card), time, started: time, shopDate: time.slice(0, 10) };
        },
    });
    await ui.start();
    ui.chooseWork(receipt.action);
    return { ui, calls };
}

test('local edits and validation never send, Review uses prepare and correction replaces the same review', async () => {
    const { ui, calls } = await fixture();
    assert.deepEqual(ui.cashInputs, cashDraft());
    let focused;
    ui.$nextTick = fn => fn();
    ui.$refs = { cashForm: { querySelector: selector => ({ focus: () => { focused = selector; } }) } };
    await ui.reviewCash();
    assert.equal(focused, '#aw-cash-amount');
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    ui.composing = true;
    await ui.reviewCash();
    ui.composing = false;
    assert.equal(calls.length, 2);
    await ui.reviewCash();
    assert.equal(ui.phase, 'review', ui.error);
    assert.equal(ui.cashInputs, null);
    ui.editWork();
    assert.deepEqual(ui.cashInputs, cashDraft(receipt.terms));
    ui.cashInputs.amount = '٤٠';
    await ui.reviewCash();
    assert.equal(ui.card.revision, 2, ui.error);
    assert.deepEqual(calls.slice(2).map(call => call.path), ['workflows/prepare', 'workflows/revise']);
    ui.invalidate();
});

test('reset, back, loss of permission and invalidation drop private fields without a request', async () => {
    const { ui, calls } = await fixture();
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    ui.resetCash();
    assert.deepEqual(ui.cashInputs, cashDraft());
    ui.chooseWork('');
    assert.equal(ui.cashInputs, null);
    ui.chooseWork(receipt.action);
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    ui.workActions = [];
    await ui.reviewCash();
    assert.equal(ui.cashInputs, null);
    ui.chooseWork(receipt.action);
    assert.equal(ui.cashInputs, null);
    ui.invalidate();
    assert.equal(calls.length, 2);
});

test('a server denial clears the guide and never reaches approval', async () => {
    const { ui, calls } = await fixture('DENIED_WITHOUT_DATA');
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    await ui.reviewCash();
    assert.equal(ui.phase, 'blocked');
    assert.equal(ui.cashInputs, null);
    assert.equal(ui.workAction, '');
    assert.equal(ui.ready, false);
    assert.equal(calls.at(-1).path, 'workflows/prepare');
});

test('switching to free text uses only the typed statement and retains typed editing', async () => {
    const { ui, calls } = await fixture();
    ui.cashInputs.other = 'Unused name';
    ui.cashText = true;
    ui.message = examples.prepare[0].request.text;
    await ui.reviewCash();
    assert.equal(calls.length, 2);
    await ui.sendMessage();
    assert.equal(calls.at(-1).body.text, examples.prepare[0].request.text);
    assert.equal(ui.cashInputs, null);
    ui.editWork();
    assert.equal(ui.message, examples.prepare[0].request.text);
    assert.equal(ui.guidingCash, false);
    ui.invalidate();
});

test('closing or expiring a guide drops private fields without reviving the old review', async () => {
    const { ui, calls } = await fixture('stale');
    ui.detach = () => {};
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    ui.close();
    assert.equal(ui.cashInputs, null);
    ui.resetCash();
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    await ui.reviewCash();
    ui.editWork();
    ui.cashInputs.amount = '40';
    await ui.reviewCash();
    assert.equal(ui.phase, 'stale');
    assert.equal(ui.cashInputs, null);
    assert.equal(ui.ready, false);
    assert.equal(calls.at(-1).path, 'workflows/revise');
    ui.invalidate();
});

test('a rejected or interrupted correction keeps the fields but never restores the old approval', async () => {
    for (const reason of ['CANNOT_PREPARE', 'lost']) {
        const { ui, calls } = await fixture(reason);
        Object.assign(ui.cashInputs, cashDraft(receipt.terms));
        await ui.reviewCash();
        const old = ui.card.review_ref;
        ui.editWork();
        ui.cashInputs.amount = reason === 'lost' ? '40' : '60';
        await ui.reviewCash();
        assert.equal(ui.phase, 'stale');
        assert.equal(ui.guidingCash, true);
        assert.equal(ui.cashInputs.amount, reason === 'lost' ? '40' : '60');
        assert.equal(ui.cashInputs.other, receipt.terms.counterparty.label);
        assert.equal(ui.ready, false);
        await ui.approve(old);
        const attempted = calls.at(-1);
        assert.equal(attempted.path, 'workflows/revise');
        ui.cashInputs.amount = '40';
        await ui.reviewCash();
        assert.equal(ui.phase, 'review', ui.error);
        assert.equal(calls.at(-1).body.request_key === attempted.body.request_key, reason === 'lost');
        assert.equal(calls.some(c => c.path.endsWith('/confirm')), false);
        ui.invalidate();
    }
});

test('closing the entry guide clears local data, while an authorized review remains editable', async () => {
    const { ui } = await fixture();
    Object.assign(ui.cashInputs, cashDraft(receipt.terms));
    await ui.reviewCash();
    ui.detach = () => {};
    ui.close();
    assert.equal(ui.cashInputs, null);
    await ui.start();
    ui.editWork();
    assert.deepEqual(ui.cashInputs, cashDraft(receipt.terms));
    ui.invalidate();
});
