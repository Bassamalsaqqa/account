import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { enqueueDocumentOperation, enqueueQuantityStep, isDocumentBlocked } from '../../resources/js/document-operations.js';

const template = readFileSync(new URL('../../resources/views/livewire/pages/sales/invoice-form.blade.php', import.meta.url), 'utf8');
const formData = template.match(/x-data="([^"]+)"/)[1];

function invoice() {
    const calls = [];
    const controls = new Map();
    const status = { dataset: { retryLabel: 'Try again' } };
    const document = { body: {}, getElementById: id => controls.get(id), querySelectorAll: () => [] };
    const window = { enqueueDocumentOperation, isDocumentBlocked };
    let intercept;
    const wire = {
        $el: { dataset: {}, querySelector: () => status },
        $interceptMessage(handler) { intercept = handler; return () => { intercept = null; }; },
        lines: [{row_key: 'retained', quantity: '1', unit_price: '42.50'}],
        async batchStepQuantity(index) {
            calls.push('quantity');
            this.lines[index].quantity = '2';
            return { ok: true, quantity: '2' };
        },
        async saveDraft() { calls.push(['draft', this.lines[0].quantity]); },
        async addLine(manual) { calls.push(['line', manual]); this.descriptionRowKey = 'manual'; },
    };
    const form = Function('$wire', 'document', 'window', 'return (' + formData + ')')(wire, document, window);
    form.$nextTick = callback => callback();
    form.init();
    function event(name, event = {}) {
        const attribute = template.split('@' + name + '="')[1].split('"')[0];
        Function('$wire', 'document', '$event', 'form', 'with(form) { ' + attribute + ' }')(wire, document, event, form);
    }
    function response(effects, actions = []) {
        intercept({message: {actions}, onSuccess: handler => handler({payload: {effects}, onRender: render => render()})});
    }
    return { form, wire, document, calls, controls, status, event, response };
}

test('Alt+N returns to search without adding a row and respects dialog and mutation locks', () => {
    const page = invoice();
    let focused = 0;
    page.controls.set('invoice-product-search', {focus() { focused++; }});
    const shortcut = 'keydown.window.prevent.alt.n';
    page.event(shortcut);
    page.event(shortcut, {repeat: true});
    page.wire.showQuickProductModal = true;
    page.event(shortcut);
    page.event('keydown.window.prevent.ctrl.s');
    page.wire.showQuickProductModal = false;
    page.wire.$el.dataset.rowMutationBusy = 'true';
    page.event(shortcut);
    assert.equal(page.status.textContent, 'Try again');
    assert.equal(focused, 1);
    assert.deepEqual(page.calls, []);
});

test('draft waits for pending quantity and ignores a second shortcut while saving', async () => {
    const page = invoice();
    const quantity = enqueueQuantityStep(page.wire, 0, 'up');
    page.event('keydown.window.prevent.ctrl.s');
    page.event('keydown.window.prevent.meta.s');
    await quantity;
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(page.calls, ['quantity', ['draft', '2']]);
    assert.equal(page.form.saving, false);
});

test('the optional description action uses the queue then focuses the keyed editor', async () => {
    const page = invoice();
    const details = {open: false};
    let focused = false;
    page.controls.set('invoice-line-manual-item-description', {closest: () => details, focus: () => { focused = details.open; }});
    page.form.describeItem();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(page.calls, [['line', true]]);
    assert.equal(focused, true);
});

test('Back protects edits after failed validation, but a successful redirect can leave', () => {
    const page = invoice();
    let prompts = 0;
    const back = () => page.event('beforeunload.window', {preventDefault() { prompts++; }});
    page.event('input', {target: {closest: () => true}}); // Browsing search results.
    back();
    assert.equal(prompts, 0);
    page.event('click', {target: {closest: () => true}}); // Stepper button on a saved draft.
    back();
    page.response({html: '<div></div>'});
    back();
    assert.equal(prompts, 2);
    page.response({redirect: '/invoices/example'});
    back();
    assert.equal(prompts, 2);
    page.wire.showQuickCustomerModal = true;
    back();
    page.wire.showQuickCustomerModal = false;
    page.response({}, [{name: 'saveQuickCustomer'}]);
    back();
    assert.equal(prompts, 4);
    page.form.destroy();
});

test('discard approval covers one navigation and leaves cached edits protected', () => {
    const page = invoice();
    page.form.edited = true;
    page.form.discardOnce = true;
    let prompts = 0;
    const unload = () => page.event('beforeunload.window', {preventDefault() { prompts++; }});
    unload();
    assert.equal(prompts, 0);
    assert.equal(page.form.discardOnce, false);
    assert.equal(page.form.edited, true);
    unload();
    assert.equal(prompts, 1);
    assert.deepEqual(page.calls, []);
    page.form.destroy();
});

test('restored pages only refocus a retained row when the browser has left focus unset', () => {
    const page = invoice();
    let focused = 0;
    const field = {
        isConnected: true,
        closest: selector => selector === '[data-document-row]',
        focus(options) { assert.equal(options.preventScroll, true); focused++; },
    };
    page.event('focusin', {target: field});
    page.document.activeElement = page.document.body;
    page.event('pageshow.window', {persisted: false});
    page.event('pageshow.window', {persisted: true});
    page.document.activeElement = {};
    page.event('pageshow.window', {persisted: true});
    page.document.activeElement = page.document.body;
    field.isConnected = false;
    page.event('pageshow.window', {persisted: true});
    assert.equal(focused, 1);
});
