import { check, correctionActions, valid } from './protocol.js';
import { checkStock, retained, stockForm } from './record-inventory.js';
import { cents, decimalInput, millionths } from './sale.js';

export const stockOpeningVersion = { protocol_version: 1, stock_opening_version: 1 };
export const stockOpeningAction = 'stock.opening';
export const stockOpeningsEnabled = config => config.enabled === true && config.workflows === true
    && config.records === true && config.inventory === true && config.stockOpenings === true;
export const correctionVersion = { protocol_version: 1, correction_version: 1 };
export const correctionAction = action => correctionActions.includes(action);
export const singleWarehouseAction = action => action === stockOpeningAction || correctionAction(action);
const priced = action => action === 'stock.increase_priced' || action === stockOpeningAction;
export const increase = action => action === 'stock.increase' || priced(action);

// The movement engine rounds positive value half-up to six places before journaling.
export function stockOpeningPosts(terms) {
    return millionths(terms.quantity_base) * cents(terms.form.unit_cost_base) >= 50n;
}

export function checkCorrectionActions(grants) {
    const expected = correctionActions.filter(action => grants.includes(action));
    check(expected.length === grants.length && expected.every((action, i) => grants[i] === action));
}

// Only normalize typed numerals. Wire values and selectors must already be exact.
export function correctionInput(action, fields) {
    const form = { ...fields };
    const numeric = priced(action) ? ['quantity', 'unit_cost_base'] : ['quantity'];
    for (const field of numeric) {
        try {
            form[field] = decimalInput(form[field] ?? '', field);
        } catch (error) {
            throw Object.assign(error, { field });
        }
    }
    return form;
}

export function correctionForm(action, fields, date) {
    const form = stockForm(fields, ['warehouse']);
    if (form.expiry_date === '') form.expiry_date = null;
    if (action === stockOpeningAction && form.lot_number && !form.expiry_date) {
        throw Object.assign(Error('record_date'), { field: 'expiry_date' });
    }
    if (form.expiry_date !== null) {
        if (!increase(action) || !valid(form.expiry_date, 'BusinessDate') || form.expiry_date < date) {
            throw Object.assign(Error('record_date'), { field: 'expiry_date' });
        }
    }
    if ((form.expiry_date || action === 'stock.dispose') && !form.lot_number) {
        throw Object.assign(Error('record_fields'), { field: 'lot_number' });
    }
    if (priced(action) ? !valid(form.unit_cost_base, 'Money') : form.unit_cost_base !== null) {
        throw Object.assign(Error('amount_error'), { field: 'unit_cost_base' });
    }
    return form;
}

export function checkCorrection({ action, terms, actor, company }, previous) {
    const { form, lot, movement_date, warehouse, warehouse_after, lot_after } = terms;
    correctionForm(action, form, movement_date);
    check(terms.currency === 'ILS');
    checkStock(terms, previous, [warehouse, actor, company], lot ? [warehouse_after, lot_after] : [warehouse_after]);
    if (action === stockOpeningAction) {
        check(warehouse_after === terms.quantity_base);
        if (lot) check(lot.id === null && lot.expiry_date === form.expiry_date && lot_after === terms.quantity_base);
        else check(lot_after === null && form.expiry_date === null);
        if (previous && form.warehouse === previous.form.warehouse) retained(warehouse, previous.warehouse);
        return;
    }
    const adding = increase(action);
    const before = (snapshot, field) => millionths(snapshot[field]) + (adding ? -1n : 1n) * millionths(snapshot.quantity_base);
    const available = before(terms, 'warehouse_after');
    check(available >= 0n && available < 10n ** 20n);
    if (lot) {
        const prior = before(terms, 'lot_after');
        check(prior >= 0n && prior <= available);
        check((lot.expiry_date < movement_date) === (action === 'stock.dispose'));
        if (lot.id === null) check(adding && prior === 0n && form.expiry_date === lot.expiry_date);
        else check(form.expiry_date === null);
    } else check(lot_after === null && form.expiry_date === null && action !== 'stock.dispose');
    if (!previous || form.warehouse !== previous.form.warehouse) return;
    retained(warehouse, previous.warehouse);
    if (form.product !== previous.form.product) return;
    check(available === before(previous, 'warehouse_after'));
    if (lot && form.lot_number === previous.form.lot_number) check(before(terms, 'lot_after') === before(previous, 'lot_after'));
}
