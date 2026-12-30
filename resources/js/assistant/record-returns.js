import { check, valid, validReturnText } from './protocol.js';
import { cents, decimalInput, millionths } from './sale.js';

export const returnVersion = { protocol_version: 1, return_version: 1 };
export const returnAction = 'sale.return';
export const returnsEnabled = config => config.enabled === true && config.workflows === true
    && config.records === true && config.returns === true;

export function returnInput(fields) {
    try {
        check(fields.quantity.trim() === fields.quantity);
        return { ...fields, quantity: decimalInput(fields.quantity, 'quantity') };
    } catch {
        throw Object.assign(Error('quantity_error'), { field: 'quantity' });
    }
}

export function returnForm(fields, previous) {
    for (const field of ['invoice_number', 'sku', 'reason']) {
        if (!validReturnText(fields[field], field === 'reason' ? 200 : 100)
            || (previous && field !== 'reason' && fields[field] !== previous.form[field])) {
            throw Object.assign(Error(field === 'reason' ? 'return_reason' : 'return_reference'), { field });
        }
    }
    if (!valid(fields.quantity, 'Quantity')) throw Object.assign(Error('quantity_error'), { field: 'quantity' });
    return { ...fields };
}

export function returnEntities(company, actor, terms) {
    return [company, actor, terms.invoice, terms.customer, terms.product, terms.warehouse, { id: terms.line_id }];
}

export function checkReturn({ company, actor, action, terms }, previous) {
    const { form, invoice, unit_label, line_id, sold, returned, remaining,
        quantity_base, subtotal, discount, tax, total, outstanding_before, outstanding_after } = terms;
    returnForm(form, previous);
    check(action === returnAction && terms.currency === 'ILS' && terms.disposition === 'restock'
        && invoice.number === form.invoice_number && invoice.date <= terms.return_date
        && validReturnText(unit_label, 200) && new Set(returnEntities(company, actor, terms).map(item => item.id)).size === 7);
    for (const key of ['customer', 'product', 'warehouse']) {
        check(validReturnText(terms[key].label, 200) && (!previous || (terms[key].id === previous[key].id
            && terms[key].label === previous[key].label)));
    }
    if (previous) {
        check(invoice.id === previous.invoice.id && invoice.date === previous.invoice.date
            && terms.return_date === previous.return_date && line_id === previous.line_id
            && unit_label === previous.unit_label && sold === previous.sold
            && returned === previous.returned && outstanding_before === previous.outstanding_before);
        if (form.quantity === previous.form.quantity) {
            for (const key of ['remaining', 'quantity_base', 'subtotal', 'discount', 'tax', 'total', 'outstanding_after']) {
                check(terms[key] === previous[key]);
            }
        }
    }
    check(millionths(sold) > 0n && millionths(quantity_base) > 0n
        && millionths(sold) - millionths(returned) - millionths(form.quantity) === millionths(remaining));
    check(cents(total) > 0n && cents(discount) <= cents(subtotal)
        && cents(subtotal) - cents(discount) + cents(tax) === cents(total)
        && cents(outstanding_before) - cents(total) === cents(outstanding_after));
}
