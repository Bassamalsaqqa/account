// Discovery already checked the grants and workflow flags. Group only those
// exact choices, keeping a short first screen even when every role is enabled.
const order = ['customer.create', 'customer.receipt', 'sale.draft'];
const families = {
    customer: 'sales', customers: 'sales', sale: 'sales',
    vendor: 'purchases', vendors: 'purchases', purchase: 'purchases',
    quotation: 'quotes', stock: 'stock',
    product: 'catalogue', unit: 'catalogue', warehouse: 'catalogue',
    employee: 'staff', salary: 'staff', payroll: 'staff',
    expense: 'money', account: 'money',
};

export function taskMenu(records, cash, statements) {
    const choices = [
        ...records.map(action => ({ action, kind: 'record' })),
        ...cash.map(action => ({ action, kind: 'work' })),
        ...statements.map(action => ({ action, kind: 'statement' })),
    ];
    if (choices.length <= 4) return { shortcuts: choices, sections: [] };

    const shortcuts = order.map(action => choices.find(item => item.action === action)).filter(Boolean);
    for (const item of choices) {
        if (shortcuts.length === 3) break;
        if (!shortcuts.includes(item)) shortcuts.push(item);
    }
    const groups = new Map();
    for (const item of choices) {
        if (shortcuts.includes(item)) continue;
        const group = families[item.action.split('.')[0]] ?? 'other';
        if (!groups.has(group)) groups.set(group, []);
        groups.get(group).push(item);
    }
    return { shortcuts, sections: Array.from(groups, ([group, items]) => ({ group, items })) };
}
