import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { enqueueDocumentOperation, isDocumentBlocked, resyncDocumentQueue } from '../../resources/js/document-operations.js';

const template = readFileSync(new URL('../../resources/views/livewire/pages/purchasing/purchase-form.blade.php', import.meta.url), 'utf8');
const expression = template.match(/x-data="([\s\S]*?)"\n/)[1];

function mount() {
    let finishSave;
    let interceptor;
    let commits = 0;
    const timers = new Map();
    const context = {
        $wire: {
            $commit: () => commits++,
            $interceptMessage: (callback) => { interceptor = callback; return () => {}; },
        },
        document: { querySelectorAll: () => [] },
        window: {
            isDocumentBlocked: () => false,
            enqueueDocumentOperation: () => new Promise((resolve) => { finishSave = resolve; }),
        },
        setTimeout: (fn) => { const id = Symbol(); timers.set(id, fn); return id; },
        clearTimeout: (id) => timers.delete(id),
    };
    const state = vm.runInNewContext(`(${expression})`, context);
    state.init();
    return {
        state, context,
        get commits() { return commits; },
        finishSave: () => finishSave(),
        runTimers: () => { for (const fn of [...timers.values()]) fn(); timers.clear(); },
        messageCreated: (...actions) => {
            let send = () => {};
            interceptor({ message: { actions: actions.map(name => ({ name })) }, onSend: (fn) => { send = fn; } });
            return send;
        },
    };
}

for (const action of ['draft', 'confirm']) {
    test(`an edit during ${action} save refreshes once after the save becomes idle`, async () => {
        const form = mount();
        if (action === 'draft') form.state.handleSaveDraft();
        else {
            const confirm = template.match(/data-mobile-confirm\b[^>]*x-on:click="([^"]*)"/g) ?? [];
            assert.equal(confirm.length, 1, 'one confirmation control must drive the purchase queue');
            const handler = confirm[0].match(/x-on:click="([^"]*)"/)[1];
            assert.equal(handler, "submitPurchase('saveAndConfirm')");
            vm.runInNewContext(`with (state) { ${handler} }`, { ...form.context, state: form.state });
        }
        form.state.documentBusy = true;
        form.state.schedulePurchasePreview();
        form.runTimers();
        assert.equal(form.commits, 0);
        // The queue announces idle before the caller's promise finally handler.
        form.state.documentBusy = false;
        form.state.flushPendingPreview();
        assert.equal(form.commits, 0);
        form.finishSave();
        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(form.state.saving, false);
        assert.equal(form.state.previewPending, false);
        assert.equal(form.commits, 1);
    });
}

for (const [control, action, binding] of [
    ['Save Draft', 'saveDraft', /x-on:click="([^"]+)" aria-keyshortcuts="Control\+s Meta\+s"/],
    ['Ctrl+S', 'saveDraft', /@keydown\.window\.prevent\.ctrl\.s="([^"]+)"/],
    ['Cmd+S', 'saveDraft', /@keydown\.window\.prevent\.meta\.s="([^"]+)"/],
    ['Confirm', 'saveAndConfirm', /data-mobile-confirm\b[^>]*x-on:click="([^"]+)"/],
]) {
    test(control + ' retries the original warehouse after recovery disables its option', async () => {
        const { state, context } = mount();
        const wire = context.$wire;
        const calls = [];
        const option = { disabled: false };
        const select = { value: '42', selectedOptions: [option], focus() {}, reportValidity() {} };
        Object.assign(context.window, { enqueueDocumentOperation, isDocumentBlocked });
        Object.assign(wire, {
            warehouse_id: 42,
            $el: { querySelector: selector => selector === '#purchase-warehouse' ? select : null },
            async [action]() {
                calls.push(this.warehouse_id);
                if (calls.length === 1) throw new Error('Response lost');
            },
            async $refresh() { option.disabled = true; },
        });
        const handler = template.match(binding)[1];
        const submit = async () => {
            vm.runInNewContext('with (state) { ' + handler + ' }', { ...context, state, $event: { repeat: false } });
            await new Promise(resolve => setImmediate(resolve));
        };

        await submit();
        assert.equal(isDocumentBlocked(wire), true);
        await resyncDocumentQueue(wire, true);
        assert.equal(option.disabled, true);
        assert.deepEqual(calls, [42]);
        await submit();
        assert.deepEqual(calls, [42, 42]);
        assert.equal(state.operationFailed, false);
    });
}

test('an older outgoing message does not discard a newer pending edit', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    const send = form.messageCreated();
    form.state.schedulePurchasePreview();
    send();
    form.runTimers();
    assert.equal(form.commits, 1);
});

test('a renderless vendor or product lookup cannot cancel the pending price preview', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    form.messageCreated('searchSelector')();
    form.runTimers();
    assert.equal(form.commits, 1);
    assert.equal(form.state.previewPending, false);
});

test('a product selection rendering the current price still consumes the pending preview', () => {
    const form = mount();
    form.state.schedulePurchasePreview();
    form.messageCreated('quickAddProduct')();
    form.runTimers();
    assert.equal(form.commits, 0);
    assert.equal(form.state.previewPending, false);
});
