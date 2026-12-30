import { decimalInput } from './sale.js';
import { check, openingActions, valid } from './protocol.js';

export const openingVersion = { protocol_version: 1, opening_version: 1 };
export const openingAction = action => openingActions.includes(action);
export const openingsEnabled = config => config.enabled === true && config.records === true && config.openings === true;

export function checkOpeningActions(actions) {
    const granted = openingActions.filter(action => actions.includes(action));
    check(granted.length === actions.length && granted.every((action, index) => actions[index] === action));
}

function printable(value, limit) {
    return typeof value === 'string' && value.length > 0 && value.trim() === value && [...value].length <= limit
        && value.normalize('NFC') === value && !/[<>\u2800\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}]/u.test(value);
}

// A cleared optional control yields an empty string. Keep wire validation strict.
export function openingInput(fields) {
    let amount;
    try {
        amount = decimalInput(fields.amount, 'amount');
    } catch {
        throw Object.assign(Error('opening_amount'), { field: 'amount' });
    }
    return { ...fields, amount,
        due_date: fields.due_date === '' ? null : fields.due_date,
        original_reference: fields.original_reference === '' ? null : fields.original_reference,
    };
}

export function openingForm(fields, date, previous) {
    const { party_code, opening_date, due_date, amount, original_reference } = fields;
    function requireField(ok, field, message = 'record_fields') {
        if (!ok) throw Object.assign(Error(message), { field });
    }
    requireField(printable(party_code, 64)
        && /^[\x20-\x7E\p{Script_Extensions=Arabic}]+$/u.test(party_code)
        && (!previous || previous.party.code === party_code), 'party_code');
    requireField(valid(opening_date, 'BusinessDate') && opening_date >= '1000-01-01' && opening_date <= date, 'opening_date', 'opening_date');
    requireField(due_date === null || (valid(due_date, 'BusinessDate') && due_date >= '1000-01-01'), 'due_date', 'opening_due');
    requireField(typeof amount === 'string' && /^(?:0|[1-9][0-9]{0,11})\.[0-9]{2}$/.test(amount)
        && amount !== '0.00', 'amount', 'opening_amount');
    requireField(original_reference === null || printable(original_reference, 100), 'original_reference');
    return { ...fields };
}

export function checkOpening({ terms, action, company, actor }, date, previous) {
    const { party, side, direction, currency, form } = terms;
    openingForm(form, date, previous);
    check(openingAction(action) && side === (action === 'customer.opening' ? 'customer' : 'vendor')
        && direction === (side === 'customer' ? 'receivable' : 'payable') && currency === 'ILS'
        && party.code === form.party_code && printable(party.label, 200)
        && ![company.id, actor.id].includes(party.id)
        && (!previous || (previous.party.id === party.id && previous.party.label === party.label)));
}
