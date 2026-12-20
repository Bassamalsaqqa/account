import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const template = readFileSync(new URL('../../resources/views/livewire/partials/payment-entry-fields.blade.php', import.meta.url), 'utf8');
const linked = template.split('@if ($simplePayment)')[1].split('@else')[0];
const expression = name => linked.split(name + '="')[1].split('"')[0];

function mount() {
    const calls = [];
    const state = vm.createContext({
        $el: { isConnected: true },
        $wire: { $id: 'receipt', $commit() { calls.push(this.amount); } },
        window: { isDocumentBlocked: () => false },
        saving: false, documentBusy: false,
    });
    Object.assign(state, vm.runInContext('(' + expression('x-data') + ')', state));
    return {
        calls, state,
        input(value) {
            state.$wire.amount = value;
            vm.runInContext(expression('@input'), state);
        },
        busy(id) {
            state.$event = { detail: { id, busy: true } };
            vm.runInContext(expression('@document-operation-state.window'), state);
        },
        debounceElapsed() { vm.runInContext(expression('@input.debounce.300ms'), state); },
    };
}

test('a linked preview uses the latest local edit and ignores other forms', () => {
    const form = mount();
    for (const value of ['1', '10', '100']) form.input(value);
    form.busy('another-payment');
    assert.deepEqual(form.calls, []);
    form.debounceElapsed();
    assert.deepEqual(form.calls, ['100']);
});

test('an immediate save consumes the pending edit even if it finishes before the debounce', () => {
    const form = mount();
    form.input('100');
    form.busy('receipt');
    form.debounceElapsed();
    assert.deepEqual(form.calls, []);
    form.input('');
    form.debounceElapsed();
    assert.deepEqual(form.calls, ['']);
});

test('a detached amount or a blocked payment never dispatches a delayed preview', () => {
    const form = mount();
    form.input('99');
    form.state.$el.isConnected = false;
    form.debounceElapsed();
    form.state.$el.isConnected = true;
    form.state.window.isDocumentBlocked = () => true;
    form.input('104');
    form.debounceElapsed();
    assert.deepEqual(form.calls, []);
});
