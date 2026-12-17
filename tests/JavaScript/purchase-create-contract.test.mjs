import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = path => JSON.parse(readFileSync(new URL('../../' + path, import.meta.url), 'utf8'));

test('purchase creation accepts existing decimal strings and Android six-place payments', () => {
    const { capabilities } = read('docs/integration/mobile-merchant/backend-capabilities.json');
    const purchase = capabilities.find(entry => entry.id === 'purchases.store');
    const schema = read(purchase.request_schema_ref);
    const payment = schema.properties.paid_now;
    assert.deepEqual(payment.type, ['string', 'null']);
    assert.ok(!schema.required.includes('paid_now'));
    const pattern = new RegExp(payment.pattern);
    for (const amount of ['25', '25.00', '25.1234', '0.000000', '25.000000', '25.123456']) {
        assert.match(amount, pattern);
    }
    for (const amount of ['25.0000000', '25.1234567', '-25', '25.', '25e0']) {
        assert.doesNotMatch(amount, pattern);
    }
});
