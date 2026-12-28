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

test('Home and formal customer receipt questions find only the permitted receipt link', () => {
    for (const [locale, home, formal, dated] of [
        ['ar', 'كم قبضنا من الزبائن؟', 'كم قبضنا من العملاء؟', 'قديش قبضنا من الزبائن اليوم؟'],
        ['en', 'How much did customers pay?', 'How much did we collect from customers?', 'How much did customers pay yesterday?'],
    ]) {
        const labels = readFileSync(new URL(`../../resources/lang/${locale}/reports.php`, import.meta.url), 'utf8');
        const question = labels.match(/'money_receipts' => '([^']+)'/u)[1];
        const aliases = labels.match(/'receipts_search' => '([^']+)'/u)?.[1];
        const { search, component, query } = directory([sales, ['money.receipts', question, aliases]]);
        for (const text of [home, formal]) {
            assert.deepEqual(search(text), ['money.receipts'], text);
            assert.deepEqual(search(text, 'sales'), []);
            assert.deepEqual(directory([sales]).search(text), []);
        }
        assert.deepEqual(search(dated), []);
        query.value = home;
        component.filter(); // pageshow after Back restores the search field
        assert.equal(component.count, 1);
        assert.equal(query.value, home);
    }
});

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

const arabic = readFileSync(new URL('../../resources/lang/ar/reports.php', import.meta.url), 'utf8');
const registry = readFileSync(new URL('../../app/Application/Reporting/Presentation/ReportRegistry.php', import.meta.url), 'utf8');

function arabicEntry(key, aliasKey) {
    const field = (source, name) => source.split(`'${name}' => '`)[1]?.split("'")[0];
    const question = field(arabic, key.replace('.', '_'));
    const title = field(registry.split(`'${key}' => [`)[1], 'name_ar');
    assert.ok(question && title, key);
    return [key, `${question} ${title}`, field(arabic, aliasKey)];
}

const stock = arabicEntry('inventory.low-stock', 'stock_search');
const customers = arabicEntry('customers.balances', 'customer_balances_search');
const vendors = arabicEntry('vendors.balances', 'vendor_balances_search');

for (const [entry, questions] of [
    [stock, ['شو لازم نطلب', 'شو لازم نطلب للمحل', 'شو ناقص بالمحل']],
    [customers, ['شو إلنا عند الزباين']],
    [vendors, ['قديش علينا للموردين', 'شو علينا للموردين']],
]) {
    test(`Palestinian questions match only the permitted ${entry[0]} link without date qualifiers`, () => {
        const links = [stock, customers, vendors, sales, receipts];
        const { search } = directory(links);
        const restricted = directory(links.filter(link => link !== entry));
        for (const question of questions) {
            assert.deepEqual(search(question + '؟'), [entry[0]], question);
            assert.deepEqual(search(question, 'money'), []);
            assert.deepEqual(search(question + ' بكرا؟'), []);
            assert.deepEqual(restricted.search(question), []);
        }
    });
}
