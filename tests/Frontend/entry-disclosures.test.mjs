import test from 'node:test';
import assert from 'node:assert/strict';
import { preserveEntryDisclosure } from '../../resources/js/entry-disclosures.js';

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
