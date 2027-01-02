import test from 'node:test';
import assert from 'node:assert/strict';
import { taskMenu } from '../../resources/js/assistant/task-menu.js';

test('small grants need no extra disclosure, including a single financial read', () => {
    assert.deepEqual(taskMenu([], [], []), { shortcuts: [], sections: [] });
    assert.deepEqual(taskMenu([], [], ['vendors.statement']), {
        shortcuts: [{ action: 'vendors.statement', kind: 'statement' }], sections: [],
    });
    assert.equal(taskMenu(['vendor.edit'], ['vendor.payment'], ['customers.statement', 'vendors.statement']).sections.length, 0);
});

test('the most common authorized tasks stay visible and every discoverable action appears once', () => {
    const records = ['product.create', 'sale.return', 'quotation.draft', 'stock.transfer', 'sale.draft', 'customer.create', 'purchase.return'];
    const cash = ['account.transfer', 'customer.receipt', 'vendor.payment'];
    const reads = ['customers.statement', 'vendors.statement'];
    const { shortcuts, sections } = taskMenu(records, cash, reads);
    assert.deepEqual(shortcuts.map(item => item.action), ['customer.create', 'customer.receipt', 'sale.draft']);
    assert.equal(shortcuts[1].kind, 'work');
    const all = [...shortcuts, ...sections.flatMap(section => section.items)];
    assert.deepEqual(all.map(x => x.action).sort(), [...records, ...cash, ...reads].sort());
    assert.deepEqual(sections.find(x => x.group === 'purchases').items.map(x => x.kind), ['record', 'work', 'statement']);
    assert.ok(sections.every(x => x.items.length > 0 && x.group !== 'other'));
    const reduced = taskMenu(records.slice(0, 5), [], []);
    assert.equal(reduced.shortcuts.length, 3);
    assert.ok(reduced.shortcuts.every(x => x.kind === 'record' && !x.action.startsWith('customer.')));
});
