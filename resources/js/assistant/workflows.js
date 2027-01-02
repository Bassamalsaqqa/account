import { check, digest, valid, validWorkflow } from './protocol.js';
import { decimalInput } from './sale.js';

export const workflowVersion = { workflow_version: 1 };
const directions = {
    'customer.receipt': 'in', 'vendor.payment': 'out', 'expense.cash': 'out', 'account.transfer': 'transfer',
};

// Only recognize a complete, single statement. The original text goes to
// the same server parser and requires the same deliberate review as a button.
function statement(text) {
    if (!text || text.length > 4096 || /[\p{C}\p{Zl}\p{Zp}<>]/u.test(text)) return;
    const parts = text.split('"');
    const amount = parts[0].match(/[0-9٠-٩۰-۹]+(?:[.٫][0-9٠-٩۰-۹]+)?/u)?.[0];
    if (!amount || amount.length > 17) return;
    const names = parts.filter((_, i) => i % 2 === 1);
    if (parts.length === 1) {
        const phrase = text.trim().toLowerCase().replace(amount, '#').replace(/# (?:شيكل|شواكل|₪|ils) /u, '# ');
        const normalized = phrase.replace(/ from (?:the )?(?:cash(?: drawer| box)?|cashbox|drawer|till)(?= |$)/u, ' from cash');
        const ar = /^حطّ? # من (?:الصندوق|الدرج) (?:بالبنك|للبنك|إلى البنك|الى البنك)(?: اليوم)?$/u.test(phrase);
        if (ar || /^(?:put|move|transfer) # from cash (?:in|into|to) (?:the )?bank(?: account)?(?: today)?$/u.test(normalized)) {
            return { action: 'account.transfer', amount, names, ar };
        }
        if (/^دفعت # توصيل من (?:الصندوق|الدرج)(?: اليوم)?$/u.test(phrase)
            || /^(?:i )?paid # (?:for )?delivery from cash(?: today)?$/u.test(normalized)) {
            return { action: 'expense.cash', amount, names };
        }
        return;
    }
    if (![5, 7].includes(parts.length) || names.some(name => !name || name.trim() !== name || [...name].length > 120)) return;
    // Normalize grammar only. Names, invoice references and their order stay exact.
    let phrase = parts.filter((_, i) => i % 2 === 0).join('""').replace(amount, '#')
        .trim().toLowerCase().replace(/[٠-٩۰-۹]/gu, digit => String(digit.charCodeAt(0) & 15));
    const explicit = phrase.match(/ (on|بتاريخ) (\d{4}-\d{2}-\d{2})$/u);
    if (explicit && !valid(explicit[2], { type: 'string', format: 'date' })) return;
    if (explicit) phrase = phrase.slice(0, explicit.index) + (explicit[1] === 'on' ? ' today' : ' اليوم');
    const payment = names.length === 3 ? 'invoice ""' : 'unallocated';
    const arabic = names.length === 3 ? 'لفاتورة ""' : 'على الحساب';
    if (!explicit && /^[0-9٠-٩]{1,12}(?:[.٫][0-9٠-٩]{1,2})?$/u.test(amount)) {
        if (phrase === 'receive # ils cash from customer "" into "" today ' + payment
            || phrase === 'قبضت # شيكل نقدا من العميل "" في "" اليوم ' + arabic) {
            return { action: 'customer.receipt', amount, names };
        }
        if (phrase === 'pay # ils cash to supplier "" from "" today ' + payment
            || phrase === 'دفعت # شيكل نقدا للمورد "" من "" اليوم ' + arabic) {
            return { action: 'vendor.payment', amount, names };
        }
    }
    phrase = phrase.replace(/^(?:(?:record|paid) (?=cash expense )|record (?=internal transfer )|(?:سجّ?ل|دفعت) (?=مصروف نقدي )|سجّ?ل (?=تحويل داخلي ))/u, '')
        .replace(/# (?:شيكل|شواكل|₪|ils) /u, '# ils ').replace(' الى ', ' إلى ');
    if (phrase === 'cash expense # ils for "" from "" today' || phrase === 'مصروف نقدي # ils لفئة "" من "" اليوم') {
        return { action: 'expense.cash', amount, names, date: explicit?.[2] };
    }
    if (phrase === 'internal transfer # ils from "" to "" today' || phrase === 'تحويل داخلي # ils من "" إلى "" اليوم') {
        return { action: 'account.transfer', amount, names, date: explicit?.[2] };
    }
}

export function cashInstruction(text) {
    const command = statement(text);
    if (!command) return '';
    try {
        return decimalInput(command.amount, 'amount') === '0.00' ? '' : command.action;
    } catch {
        return '';
    }
}

function checkStatement(text, action, terms, shopDate, time) {
    const command = statement(text);
    check(command?.action === action && decimalInput(command.amount, 'amount') === terms.amount && terms.currency === 'ILS');
    if (!command.names.length) {
        check(terms.date === shopDate);
        if (action === 'account.transfer') check(terms.description === (command.ar ? 'تحويل داخلي' : 'Internal transfer'));
        else check(terms.description === terms.counterparty.label
            && ['توصيل', 'Delivery', 'delivery', 'خدمات التوصيل والشحن', 'Delivery & Shipping'].includes(terms.description));
        return;
    }
    const names = [terms.counterparty.label, terms.account.label];
    if (action === 'account.transfer') names.reverse();
    if (terms.allocations.length) names.push(terms.allocations[0].label);
    check(command.names.length === names.length && names.every((name, i) => command.names[i] === name));
    if (command.date || shopDate) check(terms.date === (command.date ?? shopDate));
    else {
        // Older hosts expose only UTC. Bound the date by the range of valid shop offsets.
        const day = hours => new Date(Date.parse(time) + hours * 3600000).toISOString().slice(0, 10);
        check(terms.date >= day(-12) && terms.date <= day(14));
    }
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
