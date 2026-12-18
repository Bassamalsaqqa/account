import test from 'node:test';
import assert from 'node:assert/strict';
import { focusCreateField, preserveEntryDisclosure, restoreEntryButton } from '../../resources/js/entry-disclosures.js';

function disclosure({ open = false, auto = '0', marked = true, errors = false } = {}) {
    const attrs = new Map([['data-auto-open', auto]]);
    if (open) attrs.set('open', '');
    if (marked) attrs.set('data-entry-disclosure', '');
    return {
        tagName: 'DETAILS',
        get open() { return attrs.has('open'); },
        hasAttribute: key => attrs.has(key),
        getAttribute: key => attrs.get(key) ?? null,
        setAttribute: (key, value) => attrs.set(key, value),
        removeAttribute: key => attrs.delete(key),
        querySelector: () => errors ? {} : null,
    };
}

test('an unrelated Livewire commit preserves a manually opened native disclosure', () => {
    const el = disclosure({ open: true });
    const toEl = disclosure();
    preserveEntryDisclosure({ el, toEl });
    assert.equal(toEl.open, true);
});

test('new server validation opens a previously closed disclosure', () => {
    const toEl = disclosure({ auto: '1' });
    preserveEntryDisclosure({ el: disclosure(), toEl });
    assert.equal(toEl.open, true);
});

test('closed optional disclosure stays closed without server attention', () => {
    const toEl = disclosure();
    preserveEntryDisclosure({ el: disclosure(), toEl });
    assert.equal(toEl.open, false);
});

test('an unrelated commit preserves a manually closed populated disclosure', () => {
    const toEl = disclosure({ open: true, auto: '1' });
    preserveEntryDisclosure({ el: disclosure({ auto: '1' }), toEl });
    assert.equal(toEl.open, false);
});

test('validation errors reopen a manually closed populated disclosure', () => {
    const toEl = disclosure({ open: true, auto: '1', errors: true });
    preserveEntryDisclosure({ el: disclosure({ auto: '1' }), toEl });
    assert.equal(toEl.open, true);
});

test('unmarked details and other component markup remain untouched', () => {
    const toEl = disclosure();
    preserveEntryDisclosure({ el: disclosure({ open: true, marked: false }), toEl });
    preserveEntryDisclosure({ el: { tagName: 'DIV' }, toEl });
    assert.equal(toEl.open, false);
});

test('entry focus follows payment context and yields to mobile, dialogs, errors and navigation', () => {
    const focused = [];
    const form = { dataset: {}, querySelector: selector => ({
        getClientRects: () => [{}], focus: () => focused.push(selector),
    }) };
    const body = {};
    const page = { body, activeElement: body, querySelectorAll: () => [{ getClientRects: () => [] }], querySelector: selector => selector === '[data-entry-start]' ? form : null };
    const browser = { location: {}, matchMedia: () => ({ matches: true }), performance: { getEntriesByType: () => [] } };
    for (const value of ['party', 'amount', 'name']) {
        form.dataset.entryStart = value;
        focusCreateField(page, browser);
    }
    assert.deepEqual(focused, ['input[role="combobox"]', 'input[id$="-amount"]', 'input:not([type]), input[type="text"]']);
    focusCreateField(page, { ...browser, matchMedia: () => ({ matches: false }) });
    focusCreateField({ ...page, activeElement: {} }, browser);
    focusCreateField({ ...page, querySelectorAll: () => [{ getClientRects: () => [{}] }] }, browser);
    focusCreateField({ ...page, querySelector: () => form }, browser);
    focusCreateField(page, { ...browser, location: { hash: '#errors' } });
    focusCreateField(page, { ...browser, performance: { getEntriesByType: () => [{ type: 'back_forward' }] } });
    assert.equal(focused.length, 3);
});

test('desktop entry skips hidden or unavailable controls and suppresses only the automatic browse', () => {
    const body = {};
    const focused = [];
    const target = {
        matches: () => false, getClientRects: () => [{}], dataset: {}, getAttribute: () => 'combobox',
        focus() { focused.push(this.dataset.entryFocusing); },
    };
    const root = { dataset: { entryStart: 'first' }, querySelectorAll: () => [
        { matches: () => true }, { matches: () => false, getClientRects: () => [] }, target,
    ] };
    focusCreateField({
        body, activeElement: body, querySelectorAll: () => [],
        querySelector: s => s === '[data-entry-start]' ? root : null,
    }, { location: {}, matchMedia: () => ({ matches: true }), performance: { getEntriesByType: () => [] } });
    assert.deepEqual(focused, ['1']);
    assert.equal(target.dataset.entryFocusing, undefined);
});

test('temporary disable restores a payment button unless focus or user intent changed', () => {
    let resume;
    class MutationObserver {
        constructor(callback) { resume = callback; }
        observe() {}
        disconnect() { resume = null; }
    }
    const page = new EventTarget();
    page.defaultView = { MutationObserver };
    page.activeElement = page.body = {};
    let restored = 0;
    const button = {
        tagName: 'BUTTON', isConnected: true, ownerDocument: page, closest: () => true,
        getClientRects: () => [{}], focus: () => restored++,
    };
    for (const event of [null, 'pointerdown', 'keydown', 'focusin', 'livewire:navigating']) {
        button.disabled = true;
        restoreEntryButton({ target: button });
        if (event) page.dispatchEvent(new Event(event));
        button.disabled = false;
        resume?.();
        assert.equal(restored, 1);
        assert.equal(resume, null);
    }
});
