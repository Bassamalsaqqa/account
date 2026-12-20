import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { exactMoney } from '../../resources/js/money-display.js';

const template = readFileSync(new URL('../../resources/views/platform/subscriptions/show.blade.php', import.meta.url), 'utf8');
const payment = template.split('id="pay_charge_id"')[1].split('</form>')[0];
const [review, edit] = Array.from(payment.matchAll(/@click="([^"]+)"/g), match => match[1]);
const values = Array.from(payment.split('x-ref="reviewPanel"')[1].matchAll(/x-text="([^"]+)"/g), match => match[1]);

function mount() {
    const elements = {
        charge_id: { value: '41' }, amount: { value: '12.340001' }, currency: { value: 'ILS' },
        received_on: { value: '2026-01-10' }, reference: { value: 'إيصال <A> & 42' },
    };
    const form = { elements, reportValidity: () => true };
    const state = {
        $el: { form }, window: { accountingExactMoney: exactMoney }, review: false, summary: {},
        selectedChargeId: elements.charge_id.value, amount: elements.amount.value, currency: elements.currency.value,
        charges: {
            41: { starts_on: '2026-01-01', ends_before: '2026-02-01', outstanding: '150.00' },
            42: { starts_on: '2026-02-01', ends_before: '2026-03-01', outstanding: '150.00' },
        },
    };
    const run = expression => vm.runInNewContext(expression, state);
    return { form, state, show: () => { run(review); return values.map(run); }, edit: () => run(edit) };
}

test('payment review uses the selected period and exact partial receipt on every edit', () => {
    const { form, state, show, edit } = mount();
    assert.deepEqual(show(), ['12.340001 ILS', '41', '2026-01-01', '2026-02-01', '2026-01-10', 'إيصال <A> & 42']);
    assert.equal(state.review, true);
    edit();
    assert.equal(state.review, false);
    form.elements.charge_id.value = '42';
    form.elements.amount.value = '25';
    form.elements.received_on.value = '2026-02-05';
    form.elements.reference.value = '';
    assert.deepEqual(show(), ['25.00 ILS', '42', '2026-02-01', '2026-03-01', '2026-02-05', '—']);
    assert.equal(form.elements.amount.value, '25');
});

test('invalid payment fields cannot open the review', () => {
    const { form, state, show } = mount();
    form.reportValidity = () => false;
    show();
    assert.equal(state.review, false);
});
