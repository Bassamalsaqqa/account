import test from 'node:test';
import assert from 'node:assert/strict';
import { openProblemReporter } from '../../resources/js/problem-reporter.js';

test('opt-out sends rendered proof once and keeps the draft on context conflict', async (t) => {
    const controls = new Map();
    const control = (selector) => {
        if (!controls.has(selector)) controls.set(selector, {
            addEventListener(event, handler) { this[event] = handler; },
            focus() {},
        });
        return controls.get(selector);
    };
    const dialog = Object.assign(control('dialog'), {
        dataset: { contextProof: 'rendered-proof' },
        querySelector: control,
        querySelectorAll: () => [],
        showModal() {},
    });
    globalThis.window = { addEventListener() {} };
    globalThis.document = {
        addEventListener() {},
        body: { appendChild() {} },
        getElementById: (id) => id === 'problem-reporter-template'
            ? { content: { cloneNode() {} } } : dialog,
        querySelector: () => ({ getAttribute: () => 'csrf' }),
    };
    t.after(() => {
        delete globalThis.window;
        delete globalThis.document;
    });
    const request = t.mock.method(globalThis, 'fetch', async () =>
        Response.json({ reopen: true, message: 'Reopen Help' }, {
            status: 409, headers: { 'X-Request-Id': 'private-reference' },
        }));
    const trigger = { isConnected: true, closest: () => ({}), getClientRects: () => [{}] };
    openProblemReporter(trigger);
    const note = control('[data-pr-note]');
    note.value = 'Unsaved draft';
    note.input();
    await control('[data-pr-form]').submit({ preventDefault() {} });
    assert.equal(request.mock.callCount(), 1);
    const options = request.mock.calls[0].arguments[1];
    assert.equal(options.headers['X-Reporter-Context'], 'rendered-proof');
    assert.equal(options.headers['X-CSRF-TOKEN'], 'csrf');
    assert.equal(JSON.parse(options.body).include_diagnostics, false);
    assert.equal(control('[data-pr-error]').textContent, 'Reopen Help');
    assert.equal(note.value, 'Unsaved draft');
    assert.equal(control('[data-pr-success]').hidden, true);

    const focus = t.mock.fn();
    document.querySelector = () => ({
        isConnected: true, closest: () => null, getClientRects: () => [{}], focus,
    });
    dialog.close();
    assert.equal(focus.mock.callCount(), 1);
});
