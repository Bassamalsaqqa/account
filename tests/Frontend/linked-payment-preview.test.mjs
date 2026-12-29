import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { enqueueDocumentOperation } from '../../resources/js/document-operations.js';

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

test('after Save the queue focuses the inline amount once, without a banner or focus after dismissal', async t => {
    const frames = [];
    globalThis.window = { dispatchEvent() {}, requestAnimationFrame(callback) { frames.push(callback); } };
    t.after(() => { delete globalThis.window; });
    let focusCount = 0;
    const field = { disabled: true, getClientRects: () => [1], focus() { focusCount++; }, scrollIntoView() {} };
    const wire = {
        $id: 'collection-correction', async save() {},
        $el: {
            isConnected: true,
            querySelector: selector => selector.includes('[data-payment-amount]') ? field : null,
            querySelectorAll: selector => selector === '[aria-invalid=true]' ? [field] : [],
        },
    };
    for (const connected of [true, false]) {
        await enqueueDocumentOperation(wire, 'save');
        frames.shift()();
        field.disabled = false;
        wire.$el.isConnected = connected;
        frames.shift()();
        assert.equal(focusCount, 1);
    }
});

test('a linked preview uses the latest local edit and ignores other forms', () => {
    const form = mount();
    for (const value of ['1', '10', '100']) form.input(value);
    form.busy('another-payment');
    assert.deepEqual(form.calls, []);
    form.debounceElapsed();
    assert.deepEqual(form.calls, ['100']);
});

test('the full balance shortcut rejects activation during a preview and repeated clicks while busy', () => {
    const button = template.match(/<button [^>]*useFullBalance[^>]*>/)[0];
    const click = button.match(/@click="([^"]+)"/)[1].replaceAll('&amp;', '&');
    const { state, calls } = mount();
    state.$el.hasAttribute = name => name === 'aria-disabled';
    state.run = method => { calls.push(method); state.documentBusy = true; };
    vm.runInContext(click, state);
    assert.deepEqual(calls, []);
    state.$el.hasAttribute = () => false;
    vm.runInContext(click, state);
    vm.runInContext(click, state);
    assert.deepEqual(calls, ['useFullBalance']);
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

function previewMatches(inputs, draft) {
    const guard = template.match(/x-effect="(previewCurrent = [^"]+)"/);
    assert.ok(guard, 'the shared preview must check returned values independently of wire:dirty');
    const context = {
        previewCurrent: false,
        $wire: {
            paymentPreviewInputs: inputs,
            $get: field => draft[field],
        },
    };
    vm.runInNewContext(guard[1], context);
    return context.previewCurrent;
}

test('a late credit response stays hidden after an amount, account or date change', () => {
    const draft = { amount: '120', money_account_id: '5', exchange_rate: '1.0000000000', payment_date: '2026-10-01' };
    const earlier = Object.entries(draft);
    assert.equal(previewMatches(earlier, draft), true);
    draft.amount = '40';
    assert.equal(previewMatches(earlier, draft), false);
    const latest = Object.entries(draft);
    assert.equal(previewMatches(latest, draft), true);
    draft.money_account_id = 6;
    assert.equal(previewMatches(latest, draft), false);
    draft.money_account_id = 5;
    assert.equal(previewMatches(latest, draft), true);
    draft.payment_date = '2026-09-30';
    assert.equal(previewMatches(latest, draft), false);
    const response = Object.entries({ ...draft, money_account_id: '5' });
    assert.equal(previewMatches(response, draft), true);
});

test('neither side of a foreign pair nor a rate edit can reuse the previous preview before blur', () => {
    const draft = {
        amount: '12.50', money_account_id: '8', exchange_rate: '3.6000000000',
        'allocations.0.allocated_amount': '40.000000',
        'allocations.0.payment_currency_amount': '11.35',
        'allocations.1.allocated_amount': '0.00',
    };
    const earlier = Object.entries(draft);
    for (const [field, value] of earlier) {
        for (const changed of ['', '-', value + '1']) {
            assert.equal(previewMatches(earlier, { ...draft, [field]: changed }), false, field);
        }
    }
    assert.equal(previewMatches(earlier, draft), true);
});

for (const area of ['sales', 'purchasing']) {
    test(`${area} keeps Enter in the input and submits the latest draft once from the keyboard`, () => {
        const page = readFileSync(new URL(`../../resources/views/livewire/pages/${area}/payment-form.blade.php`, import.meta.url), 'utf8');
        const handler = name => page.split(name + '="')[1].split('"')[0].replaceAll('&amp;', '&');
        const form = mount();
        const saves = [];
        form.state.$el.querySelectorAll = () => [];
        form.state.window.enqueueDocumentOperation = async (wire, action) => {
            saves.push([action, wire.amount]);
            form.busy(wire.$id);
        };
        const editor = vm.runInContext('(' + handler('x-data') + ')', form.state);
        form.state.run = editor.run.bind({ ...editor, $el: form.state.$el });
        form.input('120');
        form.debounceElapsed();
        form.input('40');
        let prevented = false;
        form.state.$event = { target: { tagName: 'INPUT' }, preventDefault() { prevented = true; } };
        vm.runInContext(handler('@keydown.enter'), form.state);
        assert.equal(prevented, true);
        assert.deepEqual(saves, []);
        form.state.$event.target.tagName = 'BUTTON';
        prevented = false;
        vm.runInContext(handler('@keydown.enter'), form.state);
        assert.equal(prevented, false);
        vm.runInContext(handler('@submit.prevent'), form.state);
        vm.runInContext(handler('@submit.prevent'), form.state);
        form.debounceElapsed();
        assert.deepEqual(form.calls, ['120']);
        assert.deepEqual(saves, [['save', '40']]);
    });
}
