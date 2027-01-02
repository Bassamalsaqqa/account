import { check, valid, validReturnText } from './protocol.js';
import { cents, decimalInput, millionths } from './sale.js';

export const returnVersion = { protocol_version: 1, return_version: 1 };
export const purchaseReturn = 'purchase.return';
export const returnAction = action => action === 'sale.return' || action === purchaseReturn;
export const returnNumber = action => action === purchaseReturn ? 'purchase_number' : 'invoice_number';
export const returnsEnabled = config => config.enabled === true && config.workflows === true
    && config.records === true && config.returns === true;

export const returnAllowed = (config, action) => returnsEnabled(config)
    && (action === 'sale.return' || (action === purchaseReturn && config.purchaseReturns === true));

export function returnInput(fields) {
    try {
        check(fields.quantity.trim() === fields.quantity);
        return { ...fields, quantity: decimalInput(fields.quantity, 'quantity') };
    } catch {
        throw Object.assign(Error('quantity_error'), { field: 'quantity' });
    }
}

export function returnForm(action, fields, previous) {
    for (const field of [returnNumber(action), 'sku', 'reason']) {
        if (!validReturnText(fields[field], field === 'reason' ? 200 : 100)
            || (previous && field !== 'reason' && fields[field] !== previous.form[field])) {
            throw Object.assign(Error(field === 'reason' ? 'return_reason' : 'return_reference'), { field });
        }
    }
    if (!valid(fields.quantity, 'Quantity')) throw Object.assign(Error('quantity_error'), { field: 'quantity' });
    return { ...fields };
}

export function returnEntities(action, company, actor, terms) {
    const supplier = action === purchaseReturn;
    return [company, actor, supplier ? terms.purchase : terms.invoice, supplier ? terms.vendor : terms.customer, terms.product, terms.warehouse, { id: terms.line_id }];
}

export function checkReturn({ company, actor, action, terms }, previous) {
    const supplier = action === purchaseReturn;
    const document = supplier ? 'purchase' : 'invoice';
    const original = supplier ? 'purchased' : 'sold';
    const source = terms[document];
    const { form, unit_label, line_id, returned, remaining,
        quantity_base, subtotal, discount, tax, total, outstanding_before, outstanding_after } = terms;
    returnForm(action, form, previous);
    check(returnAction(action) && terms.currency === 'ILS' && terms.disposition === (supplier ? 'supplier_return' : 'restock')
        && source.number === form[returnNumber(action)] && source.date <= terms.return_date
        && validReturnText(unit_label, 200) && new Set(returnEntities(action, company, actor, terms).map(item => item.id)).size === 7);
    for (const key of [supplier ? 'vendor' : 'customer', 'product', 'warehouse']) {
        check(validReturnText(terms[key].label, 200) && (!previous || (terms[key].id === previous[key].id
            && terms[key].label === previous[key].label)));
    }
    if (previous) {
        check(source.id === previous[document].id && source.date === previous[document].date
            && terms.return_date === previous.return_date && line_id === previous.line_id
            && unit_label === previous.unit_label && terms[original] === previous[original]
            && returned === previous.returned && outstanding_before === previous.outstanding_before);
        if (form.quantity === previous.form.quantity) {
            for (const key of ['remaining', 'quantity_base', 'subtotal', 'discount', 'tax', 'total', 'outstanding_after']) {
                check(terms[key] === previous[key]);
            }
        }
    }
    check(millionths(terms[original]) > 0n && millionths(quantity_base) > 0n
        && millionths(terms[original]) - millionths(returned) - millionths(form.quantity) === millionths(remaining));
    check(cents(total) > 0n && cents(discount) <= cents(subtotal)
        && cents(subtotal) - cents(discount) + cents(tax) === cents(total)
        && cents(outstanding_before) - cents(total) === cents(outstanding_after));
}
