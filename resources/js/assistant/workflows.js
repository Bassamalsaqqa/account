import { check, digest, validWorkflow } from './protocol.js';
import { decimalInput } from './sale.js';

export const workflowVersion = { workflow_version: 1 };
const directions = {
    'customer.receipt': 'in', 'vendor.payment': 'out', 'expense.cash': 'out', 'account.transfer': 'transfer',
};

// Compare the explicit statement to the proposed direction, amount, ordered
// names and invoice. Keep quoted labels intact, including case and digits.
function checkStatement(text, action, terms) {
    const parts = text.split('"');
    const allocation = terms.allocations[0];
    const transfer = action === 'account.transfer';
    const names = [terms.counterparty.label, terms.account.label];
    if (transfer) names.reverse();
    if (allocation) names.push(allocation.label);
    check(parts.length === names.length * 2 + 1 && names.every((name, i) => name === parts[2 * i + 1]));
    const amount = parts[0].match(/[0-9٠-٩۰-۹]+(?:[.٫][0-9٠-٩۰-۹]+)?/u)?.[0];
    check(amount && decimalInput(amount, 'amount') === terms.amount);
    const statement = parts.filter((_, i) => i % 2 === 0).join('""').replace(amount, '#')
        .replace(/\s+/gu, ' ').toLowerCase();
    const payment = allocation ? 'invoice ""' : 'unallocated';
    const arabic = allocation ? 'لفاتورة ""' : 'على الحساب';
    const patterns = {
        'customer.receipt': ['receive # ils cash from customer "" into "" today ' + payment,
            'قبضت # شيكل نقدا من العميل "" في "" اليوم ' + arabic],
        'vendor.payment': ['pay # ils cash to supplier "" from "" today ' + payment,
            'دفعت # شيكل نقدا للمورد "" من "" اليوم ' + arabic],
        'expense.cash': ['record cash expense # ils for "" from "" today', 'سجّل مصروف نقدي # شيكل لفئة "" من "" اليوم'],
        'account.transfer': ['record internal transfer # ils from "" to "" today', 'سجّل تحويل داخلي # شيكل من "" إلى "" اليوم'],
    };
    check(patterns[action].includes(statement));
}

export async function checkWorkflow(card, action) {
    const { terms } = card;
    check(card.action === action && directions[action] === terms.direction && terms.amount !== '0.00');
    const allocation = terms.allocations[0];
    if (action === 'customer.receipt' || action === 'vendor.payment') {
        if (allocation) {
            check(terms.unallocated === '0.00' && allocation.amount === terms.amount
                && BigInt(allocation.amount.replace('.', '')) <= BigInt(allocation.outstanding.replace('.', '')));
        } else check(terms.unallocated === terms.amount);
    } else {
        check(!allocation && terms.unallocated === null);
        if (action === 'account.transfer') check(terms.account.id !== terms.counterparty.id);
    }
    check(await digest({ action, terms }) === card.review_digest);
}

export async function checkWorkReview(card, config, action, previous, text, time) {
    check(validWorkflow(card, 'WorkReview'));
    check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
    check(card.operation_ref !== card.review_ref && card.expires_at > time, 'STALE_REVIEW');
    if (previous) {
        check(card.operation_ref === previous.operation_ref && card.revision === previous.revision + 1
            && card.review_ref !== previous.review_ref && card.action_ref !== previous.action_ref
            && action === previous.action);
    } else check(card.revision === 1);
    await checkWorkflow(card, action);
    checkStatement(text, action, card.terms);
}
