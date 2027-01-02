import { check, valid } from './protocol.js';
import { millionths } from './sale.js';

export const inventoryVersion = { protocol_version: 1, inventory_version: 1 };
export const transferAction = 'stock.transfer';

const hiddenEdge = /[\u00ad\u034f\u115f\u1160\u17b4\u17b5\u180e\u200b-\u200d\u2060-\u2065\u206a-\u206f\u2800\u3164\uffa0\u{1d159}\u{1d173}-\u{1d17a}\u{e0020}]/u;

export function transferForm(fields) {
    const form = stockForm(fields, ['source', 'destination']);
    if (form.source.toLowerCase() === form.destination.toLowerCase()) throw Object.assign(Error('record_fields'), { field: 'destination' });
    return form;
}

export function stockForm(fields, warehouses) {
    const limits = { product: 100, unit_code: 32, lot_number: 100, reason: 200 };
    for (const field of warehouses) limits[field] = 100;
    const form = { ...fields };
    if (form.lot_number === '') form.lot_number = null;
    for (const [field, limit] of Object.entries(limits)) {
        const value = form[field];
        if (field === 'lot_number' && value === null) continue;
        if (typeof value !== 'string' || !value || value.trim() !== value || [...value].length > limit
            || hiddenEdge.test([...value].at(0)) || hiddenEdge.test([...value].at(-1))
            || /[\p{Cc}\p{Bidi_Control}\p{Cs}]/u.test(value)) throw Object.assign(Error('record_fields'), { field });
    }
    for (const field of warehouses) {
        if (form[field].toLowerCase() === 'wh-transit') throw Object.assign(Error('record_fields'), { field });
    }
    if (!valid(form.quantity, 'Quantity')) throw Object.assign(Error('quantity_error'), { field: 'quantity' });
    return form;
}

// Reconstruct whole-product balances in base units so a revision cannot
// change the stock snapshot, even when the two warehouses switch roles.
function balance(terms, side) {
    const moved = millionths(terms.quantity_base);
    return millionths(terms[side + '_after']) + (side === 'source' ? moved : -moved);
}

export function checkStock(terms, previous, others, balances) {
    const { form, unit, base_unit, lot, conversion_to_base, quantity_base } = terms;
    for (const value of [conversion_to_base, quantity_base, ...balances]) {
        check(typeof value === 'string' && /^(?:0|[1-9][0-9]{0,13})[.][0-9]{6}$/.test(value));
    }
    const entities = [terms.product.id, ...others.map(entity => entity.id), unit.id];
    if (unit.id !== base_unit.id) entities.push(base_unit.id);
    if (lot?.id) entities.push(lot.id);
    check(new Set(entities).size === entities.length && form.lot_number === (lot?.number ?? null));
    check(millionths(form.quantity) * millionths(conversion_to_base) === millionths(quantity_base) * 1000000n
        && millionths(quantity_base) > 0n);
    if (unit.id === base_unit.id) check(conversion_to_base === '1.000000' && unit.label === base_unit.label);
    if (!previous) return;
    const sameProduct = previous.form.product === form.product;
    if (form.unit_code === previous.form.unit_code) {
        retained(unit, previous.unit);
        if (sameProduct) check(conversion_to_base === previous.conversion_to_base);
    }
    if (!sameProduct) return;
    retained(terms.product, previous.product);
    retained(base_unit, previous.base_unit);
    if (lot && form.lot_number === previous.form.lot_number) {
        check(lot.id === previous.lot.id && (lot.id === null || lot.expiry_date === previous.lot.expiry_date));
    }
}

export const retained = (a, b) => check(a.id === b.id && a.label === b.label);

export function checkTransfer(terms, previous) {
    const { form, lot } = terms;
    transferForm(form);
    checkStock(terms, previous, [terms.source, terms.destination], [terms.source_after, terms.destination_after]);
    check((!lot || lot.expiry_date >= terms.movement_date)
        && balance(terms, 'destination') >= 0n && balance(terms, 'source') < 10n ** 20n);
    if (!previous) return;
    const sameProduct = previous.form.product === form.product;
    for (const side of ['source', 'destination']) {
        for (const prior of ['source', 'destination']) {
            if (form[side] !== previous.form[prior]) continue;
            retained(terms[side], previous[prior]);
            if (sameProduct) check(balance(terms, side) === balance(previous, prior));
        }
    }
}
