import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { enqueueDocumentOperation, enqueueQuantityStep, isDocumentBlocked } from '../../resources/js/document-operations.js';

const template = name => readFileSync(new URL('../../resources/views/livewire/pages/sales/' + name + '.blade.php', import.meta.url), 'utf8');
const form = template('quotation-form');
const handler = (html, attribute) => html.split(attribute + '="')[1].split('"')[0];

test('implicit submit, Alt+N, key repeat and modal shortcuts never save a quotation', async () => {
    const calls = [];
    const wire = {
        $id: 'quotation-shortcuts', $el: { dataset: {} },
        lines: [{ row_key: 'pack', product_id: 6, product_unit_id: 12, quantity: '1' }],
        async batchStepQuantity(index, expected, identity, directions) {
            calls.push(['step', expected, identity.product_unit_id, ...directions]);
            this.lines[index].quantity = '2';
            return { ok: true, quantity: '2' };
        },
        async saveDraft() { calls.push(['draft', this.lines[0].quantity]); },
    };
    const context = {
        $wire: wire,
        window: { enqueueDocumentOperation, isDocumentBlocked },
        document: { querySelectorAll: () => [], getElementById: id => ({ focus: () => calls.push(['focus', id]) }) },
    };
    const state = vm.runInNewContext('(' + handler(form, 'x-data') + ')', context);
    const fire = (attribute, repeat = false) => vm.runInNewContext('with (state) { ' + handler(form, attribute) + ' }',
        { ...context, state, $event: { repeat, stopPropagation() {} } });

    fire('@submit.prevent');
    fire('@keydown.window.prevent.alt.n');
    fire('@keydown.window.prevent.ctrl.s', true);
    wire.showQuickCustomerModal = true;
    fire('@keydown.window.prevent.meta.s');
    assert.deepEqual(calls, [['focus', 'quotation-product-search']]);

    wire.showQuickCustomerModal = false;
    const pending = enqueueQuantityStep(wire, 0, 'up', { debounceMs: 100 });
    fire('@keydown.window.prevent.ctrl.s');
    fire('@keydown.window.prevent.meta.s');
    await pending;
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(calls.slice(1), [['step', '1', 12, 'up'], ['draft', '2']]);
    assert.equal(state.saving, false);
});

test('Back keeps the quotation list filters and row, or returns to the same customer only', () => {
    const origin = 'https://example.test';
    const list = origin + '/quotations';
    const customer = origin + '/customers/one';
    const back = referrer => {
        const $el = { href: list, dataset: { list, customer, row: 'return-quotation-abc' } };
        vm.runInNewContext(handler(template('partials/quotation-back'), 'x-init'), {
            $el, URL, document: { referrer }, location: { origin },
        });
        return $el.href;
    };
    assert.equal(back(list + '?q=tea&status=sent&page=2'), list + '?q=tea&status=sent&page=2#return-quotation-abc');
    assert.equal(back(customer + '?tab=quotations'), customer + '?tab=quotations');
    assert.equal(back(origin + '/customers/two?tab=quotations'), list);
    assert.equal(back('https://another.test/quotations?q=tea'), list);
    assert.equal(back(''), list);
});
