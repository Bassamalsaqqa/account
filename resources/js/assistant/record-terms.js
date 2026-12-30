import { check, digest, valid, validRecord } from './protocol.js';
import { cents, decimalInput, lineAmounts, millionths, references } from './sale.js';

export const version = { protocol_version: 1, record_version: 1 };
export const mutation = () => ({ ...version, request_key: crypto.randomUUID() });
export const blankLine = () => ({ product: '', quantity: '', unit_code: '', unit_price: '', tax_code: '' });

export function emptyForm(action, locale) {
    if (action.endsWith('.draft')) {
        const dates = action === 'sale.draft' ? { warehouse: '', due_date: '' } : { expiry_date: '' };
        return { customer: '', document_locale: locale, lines: [blankLine()], ...dates };
    }
    const names = { name_en: '', name_ar: '' };
    return action === 'product.create'
        ? { ...names, sku: '', barcode: '', unit_code: '', sale_price: '', track_expiry: false }
        : { ...names, code: '', phone: '', preferred_locale: locale, currency: 'ILS' };
}

function requireField(valid, field, message = 'record_fields') {
    if (!valid) throw Object.assign(new Error(message), { field });
}

function normalize(form, date, row) {
    return Object.fromEntries(Object.entries(form).map(([key, input]) => {
        if (key === 'lines') return [key, input.map((line, i) => normalize(line, date, i))];
        const value = typeof input === 'string' ? input.trim() || null : input;
        const field = row === undefined ? key : row + '-' + key;
        if (key === 'quantity' || (value && ['sale_price', 'unit_price'].includes(key))) {
            try {
                return [key, decimalInput(value ?? '', key)];
            } catch (error) {
                throw Object.assign(error, { field });
            }
        }
        if (['customer', 'product', 'sku'].includes(key)) requireField(value, field);
        if (typeof value === 'string') requireField(valid(value, 'Label'), field);
        if (value && ['due_date', 'expiry_date'].includes(key)) {
            requireField(valid(value, 'BusinessDate') && value >= date, field, 'record_date');
        }
        return [key, value];
    }));
}

export function recordRequest(action, fields, previous, date) {
    const form = normalize(fields, date);
    if (action === 'vendor.create' && form.code) form.code = form.code.replace(/[a-z]/g, c => c.toUpperCase());
    if (!form.lines) requireField(form.name_ar || form.name_en, 'name_ar', 'record_name');
    if (action === 'product.create') requireField(form.unit_code, 'unit_code');
    const body = { ...mutation(), action, form, ...(previous ? references(previous) : {}) };
    check(validRecord(body, previous ? 'ReviseRequest' : 'PrepareRequest'), 'record_fields');
    return body;
}

function checkAmounts(terms, date) {
    const { form } = terms;
    check(terms.issue_date === date && form.lines.length === terms.lines.length);
    check((!form.due_date || form.due_date >= date) && (!form.expiry_date || form.expiry_date >= date));
    let subtotal = 0n, tax = 0n, total = 0n;
    for (const [i, line] of terms.lines.entries()) {
        const input = form.lines[i];
        check(millionths(input.quantity) === millionths(line.quantity)
            && (input.unit_price === null ? line.basis === 'catalogue'
                : line.basis === 'manual' && line.unit_price === input.unit_price)
            && input.tax_code === (line.tax?.code ?? null));
        const amounts = lineAmounts(line.quantity, line.unit_price, line.tax?.rate ?? '0', line.tax?.calculation === 'inclusive');
        check(amounts.total === cents(line.total) && amounts.tax === cents(line.tax_amount));
        subtotal += amounts.subtotal;
        tax += amounts.tax;
        total += amounts.total;
    }
    check(subtotal === cents(terms.subtotal) && tax === cents(terms.tax_amount) && total === cents(terms.total));
}

export function checkClock({ started, time, shopDate }, earliest) {
    check(valid(started, 'Instant') && valid(time, 'Instant') && started <= time
        && (!earliest || earliest <= started) && valid(shopDate, 'BusinessDate'));
}

export function checkScope(card, config) {
    check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
}

// A revised amount or date must not silently select another account or item.
// Compare by the entered selector so removing or reordering lines is safe.
function checkSelections(before, after) {
    if (before.unit && before.unit_code === after.unit_code) check(before.unit.id === after.unit.id);
    if (!before.lines) return;
    for (const key of ['customer', 'warehouse']) {
        if (before[key] && before.form[key] === after.form[key]) check(before[key].id === after[key]?.id);
    }
    for (const [i, line] of after.form.lines.entries()) {
        for (const [j, prior] of before.form.lines.entries()) {
            if (prior.product === line.product) check(before.lines[j].product.id === after.lines[i].product.id);
            if (prior.unit_code === line.unit_code && (line.unit_code || prior.product === line.product)) {
                check(before.lines[j].unit.id === after.lines[i].unit.id);
            }
        }
    }
}

export async function checkRecordReview(result, config, request, previous, replay = false) {
    const { card, shopDate, time } = result;
    checkClock(result);
    check(validRecord(card, 'Review'));
    checkScope(card, config);
    // An exact replay can recover an expired successor for editing or cancellation only.
    check(card.expires_at > time || (previous && replay), 'STALE_REVIEW');
    const { terms, action } = card;
    check(action === request.action && ![card.operation_ref, card.review_ref].includes(request.request_key));
    if (previous) {
        check(previous.action === action && card.operation_ref === previous.operation_ref
            && card.revision === previous.revision + 1 && card.review_ref !== previous.review_ref
            && card.action_ref !== previous.action_ref);
        checkSelections(previous.terms, terms);
    } else check(card.revision === 1);
    const echoed = terms.form ?? terms;
    check(Object.entries(request.form).every(([key, value]) => key === 'lines'
        ? value.length === echoed.lines.length && value.every((line, i) =>
            Object.entries(line).every(([field, item]) => item === echoed.lines[i][field]))
        : value === echoed[key]));
    if (terms.lines) {
        // Reconcile the exact old review, without making it eligible for a new save.
        const priorDay = previous && replay && terms.issue_date < shopDate;
        checkAmounts(terms, priorDay ? terms.issue_date : shopDate);
    }
    check(await digest({ action, terms }) === card.review_digest);
}

export const event = ({ request_key, client_event_id, payload_digest, operation_ref }) =>
    ({ request_key, client_event_id, payload_digest, operation_ref });
export const matches = (card, fields) => Object.entries(fields).every(([key, value]) => card[key] === value);
export const actionDigest = ({ action, review_digest }) => digest({ action, review_digest });

export async function verifyResult(result, parent) {
    const { card, time, recordStatus } = result;
    check(validRecord(card, 'Result') && matches(card, references(parent))
        && card.review_digest === parent.review_digest && card.saved_at <= time
        && (card.action !== 'quotation.draft' || card.record.number !== null));
    if (parent.dispatched) {
        check(matches(card, event(parent)) && parent.company_id === card.company_id
            && parent.dispatched <= card.saved_at && await actionDigest(card) === parent.action_digest);
    } else {
        check(parent.action === card.action && parent.company.id === card.company_id);
        const command = { ...version, ...references(parent), request_key: card.request_key,
            client_event_id: card.client_event_id, action_ref: parent.action_ref, review_digest: parent.review_digest };
        check(await digest(command) === card.payload_digest);
    }
    const statuses = card.action.endsWith('.draft')
        ? ['draft', 'changed', 'converted', 'posted', 'cancelled', 'expired', 'accepted', 'rejected', 'sent']
        : ['active', 'changed', 'inactive'];
    return statuses.includes(recordStatus) ? recordStatus : 'unverified';
}
