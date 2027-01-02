import { check, digest, valid } from './protocol.js';

export const saleAction = 'sale.cash.partial';

export function decimalInput(input, field, total) {
    const value = input.trim().replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15)).replace('٫', '.');
    if (field === 'quantity') {
        check(valid(value, 'Quantity'), 'quantity_error');
        return value;
    }
    check(/^\d{1,14}(?:\.\d{1,2})?$/.test(value), 'amount_error');
    const [whole, fraction = ''] = value.split('.');
    const money = whole + '.' + fraction.padEnd(2, '0');
    check(valid(money, 'Money'), 'amount_error');
    if (field === 'cash_received') check(money !== '0.00' && (!total || cents(money) < cents(total)), 'cash_error');
    return money;
}

export const quantityLabel = value => value.includes('.') ? value.replace(/0+$/, '').replace(/\.$/, '') : value;

// Cross-check the v1 profile in integer minor units. The UI only shows server
// amounts. No client calculation or price is ever sent in a confirmation.
export const cents = amount => BigInt(amount.replace('.', ''));
export const millionths = value => {
    const [whole, fraction = ''] = value.split('.');
    return BigInt(whole + fraction.padEnd(6, '0'));
};
const roundHalfUp = (n, d) => (n + d / 2n) / d;

export function lineAmounts(quantity, price, percentage, inclusive) {
    const subtotal = roundHalfUp(millionths(quantity) * cents(price), 1000000n);
    const rate = millionths(percentage);
    const tax = inclusive
        ? subtotal - roundHalfUp(subtotal * 100000000n, 100000000n + rate)
        : roundHalfUp(subtotal * rate, 100000000n);
    return { subtotal, tax, total: inclusive ? subtotal : subtotal + tax };
}

export function matchesSaleSource(terms, line, source) {
    return source.customer_id === terms.customer.id && source.product_id === line.product.id
        && source.unit_id === line.unit.id && source.unit_label === line.unit.label
        && millionths(source.conversion) === millionths(line.conversion)
        && source.currency === terms.currency && source.source_date <= terms.business_date;
}

function checkTerms(terms) {
    const ids = new Set();
    const offers = new Set();
    let total = 0n;
    let tax = 0n;
    for (const line of terms.lines) {
        check(!ids.has(line.line_ref));
        ids.add(line.line_ref);
        if (line.offer) {
            check(!offers.has(line.offer.choice_ref));
            offers.add(line.offer.choice_ref);
        }
        for (const source of [line.offer?.source, line.basis.source].filter(Boolean)) {
            check(matchesSaleSource(terms, line, source));
        }
        if (line.basis.source) check(line.basis.source.unit_price === line.unit_price);
        const quantity = millionths(line.quantity);
        const base = quantity * millionths(line.conversion);
        check(base % 1000000n === 0n && base / 1000000n < 10n ** 20n);
        const { tax: lineTax, total: gross } = lineAmounts(line.quantity, line.unit_price, line.tax_rate, line.tax_inclusive);
        check(lineTax === cents(line.tax) && gross === cents(line.line_total));
        tax += lineTax;
        total += gross;
    }
    const paid = cents(terms.cash_received);
    check(tax === cents(terms.tax) && total === cents(terms.total)
        && paid > 0n && paid < total && total - paid === cents(terms.due));
}

async function checkRevision(parent, card, change) {
    const advanced = change.kind === 'resume' ? card.revision > parent.revision : card.revision === parent.revision + 1;
    check(card.operation_ref === parent.operation_ref && advanced
        && card.review_ref !== parent.review_ref && (!card.action_ref || card.action_ref !== parent.action_ref));
    if (parent.kind === 'choice' && change.kind === 'refresh') check(card.kind === 'choice');
    if (!parent.terms || !card.terms) return;
    const before = parent.terms;
    const after = card.terms;
    check(before.lines.length === after.lines.length && before.customer.id === after.customer.id
        && before.currency === after.currency);
    check(after.cash_received === (change.kind === 'set_cash_received' ? change.cash_received : before.cash_received));
    for (const field of ['total', 'due', 'cash_received', 'tax']) {
        if (before[field] !== after[field]) check(card.changes.includes(field));
    }
    if (change.kind === 'choose') {
        const offered = before.lines.find(line => line.offer?.choice_ref === change.choice_ref);
        const selected = after.lines.find(line => line.line_ref === offered?.line_ref);
        check(offered && selected?.basis.kind === 'selected_prior'
            && await digest(selected.basis.source) === await digest(offered.offer.source));
    }
    for (const line of after.lines) {
        const previous = before.lines.find(old => old.line_ref === line.line_ref);
        check(previous && previous.product.id === line.product.id && previous.unit.id === line.unit.id);
        const editingPrice = change.kind === 'set_unit_price' && change.line_ref === line.line_ref;
        const editingQuantity = change.kind === 'set_quantity' && change.line_ref === line.line_ref;
        const choosing = change.kind === 'choose' && change.choice_ref === previous.offer?.choice_ref;
        check(millionths(line.quantity) === millionths(editingQuantity ? change.quantity : previous.quantity));
        if (editingPrice) check(line.basis.kind === 'manual' && line.unit_price === change.unit_price);
        if (!editingPrice && !choosing && change.kind !== 'refresh') check(line.unit_price === previous.unit_price);
        if (line.unit_price !== previous.unit_price) check(card.changes.includes('unit_price'));
        if (line.quantity !== previous.quantity) check(card.changes.includes('quantity'));
        if (line.basis.kind !== previous.basis.kind) {
            check(card.changes.includes('source') && (choosing || editingPrice
                || (change.kind === 'refresh' && previous.basis.kind === 'selected_prior' && line.basis.kind === 'catalogue')));
        }
        if (line.basis.source && line.basis.kind === previous.basis.kind) {
            check(await digest(line.basis.source) === await digest(previous.basis.source));
        }
    }
    if (change.line_ref) check(after.lines.some(line => line.line_ref === change.line_ref));
}

export async function checkCard(card, scope, actions, parent = null, change = null) {
    const identity = card.terms ?? card;
    check(identity.company.id === scope.company && identity.actor.id === scope.actor, 'DENIED_WITHOUT_DATA');
    if (card.kind === 'answer') {
        check(actions.includes(card.metric) && (card.direction === 'settled') === (card.balance === '0.00'));
        return;
    }
    check(actions.includes(saleAction));
    if (parent) await checkRevision(parent, card, change);
    if (card.kind === 'choice') {
        check(new Set(card.options.map(item => item.choice_ref)).size === card.options.length);
        return;
    }
    if (!parent || parent.kind === 'choice') {
        check(!card.terms.lines.some(line => line.basis.kind === 'selected_prior'));
    }
    checkTerms(card.terms);
    check(await digest(card.terms) === card.review_digest);
}

export function references({ operation_ref, review_ref, revision }) {
    return { operation_ref, review_ref, revision };
}

export async function confirmation(review, uuid = () => crypto.randomUUID()) {
    const workflow = review.kind === 'work_review';
    check((workflow || review.kind === 'review')
        && await digest(workflow ? { action: review.action, terms: review.terms } : review.terms) === review.review_digest);
    const command = {
        protocol_version: 1, ...(workflow ? { workflow_version: 1 } : {}), request_key: uuid(), client_event_id: uuid(), ...references(review),
        review_digest: review.review_digest, action_ref: review.action_ref,
    };
    check(command.request_key !== command.client_event_id);
    return { ...command, payload_digest: await digest(command) };
}
