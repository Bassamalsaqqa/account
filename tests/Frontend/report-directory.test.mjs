import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

// Run the actual Alpine methods against only the links rendered for this user.
const view = readFileSync(new URL('../../resources/views/livewire/pages/reporting/hub.blade.php', import.meta.url), 'utf8');
const data = view.match(/x-data="([^"]+)"/u)[1];

function directory(entries) {
    const list = entries.map(([report, textContent, aliases = '']) => ({
        dataset: { report, group: report.split('.')[0], aliases }, textContent,
    }));
    const component = runInNewContext('(' + data.replace(/\{\{[^}]+\}\}/u, String(list.length)) + ')');
    const query = { value: '', focus() { this.focused = true; } };
    const group = { value: '', options: { namedItem: id => ({ text: id.replace('report-group-', '') + ' (12)' }) } };
    component.$refs = { query, group, list: { children: list } };

    function search(text, category = '') {
        query.value = text;
        group.value = category;
        component.filter();
        const keys = list.filter(row => !row.hidden).map(row => row.dataset.report);
        assert.equal(component.count, keys.length);
        return keys;
    }

    return { component, query, group, search };
}

const sales = ['sales.summary', 'كم بعنا؟ ملخص المبيعات'];
const prices = ['sales.price-history', 'بأي أسعار بعنا؟ سجل أسعار البيع'];
const receipts = ['money.receipts', 'كم قبضنا من العملاء؟ مقبوضات العملاء'];

test('Palestinian question words match a whole leading word and preserve the rest of the question', () => {
    const { search } = directory([sales, prices, receipts]);
    for (const text of ['قديش بعنا', '  أدّيش بِعْنَا؟ ', 'إديش بعنا', 'قـديش، بعنا', 'كم بعنا?']) {
        assert.deepEqual(search(text), ['sales.summary'], text);
    }
    assert.deepEqual(search('قدّيش قبضنا؟'), ['money.receipts']);
    for (const text of ['سقديش بعنا', 'قديشبعنا', 'قديش بعنا اليوم', 'كم بعنا ٢٠٢٦']) {
        assert.deepEqual(search(text), [], text);
    }
});

test('group and permission limits survive a dialect search, and reset restores focus', () => {
    const { search, component, group, query } = directory([sales, prices, receipts]);
    assert.deepEqual(search('قديش بعنا', 'money'), []);
    assert.deepEqual(search('قديش قبضنا 12؟'), []);
    assert.deepEqual(search('money'), ['money.receipts']);
    assert.deepEqual(directory([prices, receipts]).search('قديش بعنا'), []);
    assert.equal(component.filtered, true);
    component.clear();
    assert.equal(component.filtered, false);
    assert.equal(component.count, 3);
    assert.equal(group.value, '');
    assert.equal(query.value, '');
    assert.equal(query.focused, true);
});

test('English titles, keys and questions remain searchable without navigating', () => {
    const { search } = directory([['sales.summary', 'How much did we sell? Sales summary']]);
    for (const text of ['HOW much did we sell?', 'Sales, summary', 'sales.summary']) {
        assert.deepEqual(search(text, 'sales'), ['sales.summary']);
    }
    assert.deepEqual(search('how much did we sell today?'), []);
});

test('a stock question reaches only a permitted report and date words are never discarded', () => {
    const stock = ['inventory.low-stock', 'ما الذي نحتاج لطلبه للمحل؟', 'شو لازم نطلب للمحل'];
    const { search } = directory([stock, sales, receipts]);
    assert.deepEqual(search('شو لازم نطلب للمحل؟'), ['inventory.low-stock']);
    assert.deepEqual(search('شو لازم نطلب', 'money'), []);
    assert.deepEqual(search('شو لازم نطلب بكرا؟'), []);
    assert.deepEqual(directory([receipts]).search('شو لازم نطلب'), []);
});
