import { check, digest, validWorkflow } from './protocol.js';
import { decimalInput } from './sale.js';

export const workflowVersion = { workflow_version: 1 };
const directions = {
    'customer.receipt': 'in', 'vendor.payment': 'out', 'expense.cash': 'out', 'account.transfer': 'transfer',
};

// The server resolves a single eligible drawer, bank or delivery category.
// The short forms do not permit a second instruction, date or fee.
function checkShortForm(text, transfer, terms, shopDate) {
    const statement = text.replace(/^ +| +$/gu, '').toLowerCase();
    const amount = statement.match(/[0-9٠-٩۰-۹.٫]{1,17}/u)?.[0];
    check(amount && decimalInput(amount, 'amount') === terms.amount && terms.currency === 'ILS' && terms.date === shopDate);
    const phrase = statement.replace(amount, '#').replace(/# (?:شيكل|شواكل|₪|ils) /u, '# ');
    const normalized = phrase.replace(/ from (?:the )?(?:cash(?: drawer| box)?|cashbox|drawer|till)(?= |$)/u, ' from cash');
    if (transfer) {
        const ar = /^حطّ? # من (?:الصندوق|الدرج) (?:بالبنك|للبنك|إلى البنك|الى البنك)(?: اليوم)?$/u.test(phrase);
        check(ar || /^(?:put|move|transfer) # from cash (?:in|into|to) (?:the )?bank(?: account)?(?: today)?$/u.test(normalized));
        check(terms.description === (ar ? 'تحويل داخلي' : 'Internal transfer'));
    } else {
        check(/^دفعت # توصيل من (?:الصندوق|الدرج)(?: اليوم)?$/u.test(phrase)
            || /^(?:i )?paid # (?:for )?delivery from cash(?: today)?$/u.test(normalized));
        check(terms.description === terms.counterparty.label
            && ['توصيل', 'Delivery', 'delivery', 'خدمات التوصيل والشحن', 'Delivery & Shipping'].includes(terms.description));
    }
}

// Compare the explicit statement to the proposed direction, amount, ordered
// names and invoice. Keep quoted labels intact, including case and digits.
function checkStatement(text, action, terms, shopDate, time) {
    const parts = text.split('"');
    const allocation = terms.allocations[0];
    const transfer = action === 'account.transfer';
    if (parts.length === 1 && (transfer || action === 'expense.cash')) {
        return checkShortForm(text, transfer, terms, shopDate);
    }
    const names = [terms.counterparty.label, terms.account.label];
    if (transfer) names.reverse();
    if (allocation) names.push(allocation.label);
    check(parts.length === names.length * 2 + 1 && names.every((name, i) => name === parts[2 * i + 1]));
    const amount = parts[0].match(/[0-9٠-٩۰-۹]+(?:[.٫][0-9٠-٩۰-۹]+)?/u)?.[0];
    check(amount && decimalInput(amount, 'amount') === terms.amount);
    let statement = parts.filter((_, i) => i % 2 === 0).join('""').replace(amount, '#')
        .trim().replace(/\s+/gu, ' ').toLowerCase().replace(/[٠-٩۰-۹]/gu, d => String(d.charCodeAt(0) & 15));
    const explicit = statement.match(/ (on|بتاريخ) (\d{4}-\d{2}-\d{2})$/u);
    if (explicit) {
        check(['expense.cash', 'account.transfer'].includes(action) && explicit[2] === terms.date);
        statement = statement.slice(0, explicit.index) + (explicit[1] === 'on' ? ' today' : ' اليوم');
    } else if (shopDate) {
        check(terms.date === shopDate);
    } else {
        // Older hosts expose only UTC. Bound the date by the range of valid shop offsets.
        const day = hours => new Date(Date.parse(time) + hours * 3600000).toISOString().slice(0, 10);
        check(terms.date >= day(-12) && terms.date <= day(14));
    }
    if (action === 'expense.cash' || transfer) {
        statement = statement.replace(/^(?:(?:record|paid) (?=cash expense )|record (?=internal transfer )|(?:سجّ?ل|دفعت) (?=مصروف نقدي )|سجّ?ل (?=تحويل داخلي ))/u, '')
            .replace(/# (?:شيكل|شواكل|₪|ils) /u, '# ils ').replace(' الى ', ' إلى ');
    }
    const payment = allocation ? 'invoice ""' : 'unallocated';
    const arabic = allocation ? 'لفاتورة ""' : 'على الحساب';
    const patterns = {
        'customer.receipt': ['receive # ils cash from customer "" into "" today ' + payment,
            'قبضت # شيكل نقدا من العميل "" في "" اليوم ' + arabic],
        'vendor.payment': ['pay # ils cash to supplier "" from "" today ' + payment,
            'دفعت # شيكل نقدا للمورد "" من "" اليوم ' + arabic],
        'expense.cash': ['cash expense # ils for "" from "" today', 'مصروف نقدي # ils لفئة "" من "" اليوم'],
        'account.transfer': ['internal transfer # ils from "" to "" today', 'تحويل داخلي # ils من "" إلى "" اليوم'],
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

export async function checkWorkReview(card, config, action, previous, text, time, shopDate) {
    check(validWorkflow(card, 'WorkReview'));
    check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
    check(card.operation_ref !== card.review_ref && card.expires_at > time, 'STALE_REVIEW');
    if (previous) {
        check(card.operation_ref === previous.operation_ref && card.revision === previous.revision + 1
            && card.review_ref !== previous.review_ref && card.action_ref !== previous.action_ref
            && action === previous.action);
    } else check(card.revision === 1);
    await checkWorkflow(card, action);
    checkStatement(text, action, card.terms, shopDate, time);
}
