import {
    checkPayroll, checkPayrollReversal, emptyPayroll, payrollAction, payrollAllowed, payrollEntities, payrollForm, payrollProfile,
    payrollReversalAction, payrollReversalVersion, payrollTarget, payrollText, payrollVersion, reversalEntities, reversalForm,
} from './record-payroll.js';
import { checkReturn, returnAction, returnAllowed, returnEntities, returnForm, returnNumber, returnVersion } from './record-returns.js';
import { checkOpening, openingAction, openingForm, openingsEnabled, openingVersion } from './record-openings.js';
import { checkCorrection, correctionAction, correctionForm, correctionVersion, singleWarehouseAction, stockOpeningAction, stockOpeningsEnabled, stockOpeningVersion } from './record-corrections.js';
import { checkTransfer, inventoryVersion, transferAction, transferForm } from './record-inventory.js';
import { check, digest, valid, validDirectoryField, validInvoiceNumber, validQuoteField, validRecord, validReturnText, staffAction, validStaffField } from './protocol.js';
import { cents, decimalInput, lineAmounts, millionths, references } from './sale.js';

export const version = { protocol_version: 1, record_version: 1 };
export const updateVersion = { protocol_version: 1, update_version: 1 };
export const partyEdit = action => ['customer.edit', 'vendor.edit'].includes(action);
const update = action => action === 'quotation.convert' || partyEdit(action);
export const draftVersion = { protocol_version: 1, draft_version: 1 };
export const postingVersion = { protocol_version: 1, posting_version: 1 };
export const postingAction = 'sale.post_credit';
export const postingEnabled = config => config.enabled === true && config.workflows === true
    && config.records === true && config.drafts === true && config.posting === true;
export const receivingVersion = { protocol_version: 1, receiving_version: 1 };
export const receivingAction = 'purchase.receive_unpaid';
export const receivingEnabled = config => config.enabled === true && config.workflows === true
    && config.records === true && config.purchases === true && config.amendments === true && config.receiving === true;
export const invoicePosting = card => card?.posting_version === 1 || card?.receiving_version === 1;
export const purchaseVersion = { protocol_version: 1, purchase_version: 1 };
export const amendmentVersion = { protocol_version: 1, amendment_version: 1 };
export const purchaseAction = action => action === 'purchase.draft' || action === 'purchase.edit';
export const quoteVersion = { protocol_version: 1, quote_version: 1 };
export const quoteAction = action => validQuoteField(action, 'Action');
export function quoteCurrent({ action, terms }, date) {
    const { issue_date, expiry_date } = terms.source;
    return issue_date <= date && (!expiry_date || expiry_date >= date
        || ['quotation.reopen', 'quotation.reject'].includes(action));
}
export const staffVersion = { protocol_version: 1, staff_version: 1 };
export const staffEnabled = config => config.enabled === true && config.records === true && config.staff === true;
export const directoryVersion = { protocol_version: 1, directory_version: 1 };
export const directoryAction = action => validDirectoryField(action, 'Action');
export const catalogVersion = { protocol_version: 1, catalog_version: 1 };
export const draftEdit = action => ['sale.edit', 'quotation.edit', 'purchase.edit'].includes(action);
export function profile(parent) {
    if (parent.receiving_version === 1 || parent.action === receivingAction) return receivingVersion;
    if (parent.posting_version === 1 || parent.action === postingAction) return postingVersion;
    if (parent.return_version === 1 || returnAction(parent.action)) return returnVersion;
    if (parent.opening_version === 1 || openingAction(parent.action)) return openingVersion;
    if (parent.amendment_version === 1 || parent.action === 'purchase.edit') return amendmentVersion;
    if (parent.stock_opening_version === 1 || parent.action === stockOpeningAction) return stockOpeningVersion;
    if (parent.correction_version === 1 || correctionAction(parent.action)) return correctionVersion;
    if (parent.inventory_version === 1 || parent.action === transferAction) return inventoryVersion;
    if (parent.purchase_version === 1 || parent.action === 'purchase.draft') return purchaseVersion;
    if (parent.quote_version === 1 || quoteAction(parent.action)) return quoteVersion;
    if (parent.payroll_reversal_version === 1 || payrollReversalAction(parent.action)) return payrollReversalVersion;
    if (parent.payroll_version === 1 || payrollAction(parent.action)) return payrollVersion;
    if (parent.staff_version === 1 || staffAction(parent.action)) return staffVersion;
    if (parent.directory_version === 1 || directoryAction(parent.action)) return directoryVersion;
    if (parent.draft_version === 1 || draftEdit(parent.action)) return draftVersion;
    if (parent.catalog_version === 1 || parent.action === 'product.edit') return catalogVersion;
    return parent.update_version === 1 || update(parent.action) ? updateVersion : version;
}
export function endpoint(parent, verb) {
    const type = profile(parent);
    if (invoicePosting(type)) {
        check(['capabilities', 'prepare', 'confirm', 'status', 'cancel'].includes(verb));
        return (type === receivingVersion ? 'receiving/' : 'posting/') + verb;
    }
    if (type === openingVersion) return 'openings/' + verb;
    if (type === amendmentVersion) return 'amendments/' + verb;
    if (type === returnVersion || type === stockOpeningVersion) {
        check(['capabilities', 'prepare', 'revise', 'confirm', 'status', 'cancel'].includes(verb));
        return (type === returnVersion ? 'returns/' : 'stock_openings/') + verb;
    }
    if (type === correctionVersion) return 'corrections/' + verb;
    if (type === inventoryVersion) return 'inventory/' + verb;
    if (type === purchaseVersion) return 'purchases/' + verb;
    if (type === quoteVersion) return 'quotes/' + verb;
    if (payrollProfile(type)) {
        check(['capabilities', 'prepare', 'revise', 'confirm', 'status', 'cancel'].includes(verb));
        return (type === payrollVersion ? 'payroll/' : 'payroll_reversals/') + verb;
    }
    if (type === staffVersion) return 'staff/' + verb;
    if (type === directoryVersion) return 'directories/' + verb;
    return (type === draftVersion ? 'drafts/' : type === catalogVersion ? 'catalog/'
        : type === updateVersion ? 'updates/' : 'records/') + verb;
}
export const mutation = parent => ({ ...profile(parent), request_key: crypto.randomUUID() });
export const blankLine = action => ({
    product: '', quantity: '', unit_code: '', [purchaseAction(action) ? 'unit_cost' : 'unit_price']: '', tax_code: '',
});

export function emptyForm(action, locale) {
    if (returnAction(action)) return { [returnNumber(action)]: '', sku: '', quantity: '', reason: '' };
    if (openingAction(action)) return { party_code: '', opening_date: '', due_date: null, amount: '', original_reference: null };
    if (singleWarehouseAction(action)) return { product: '', warehouse: '', unit_code: '', quantity: '', lot_number: '',
        expiry_date: null, unit_cost_base: null, reason: '' };
    if (action === transferAction) return { product: '', source: '', destination: '', unit_code: '', quantity: '', lot_number: '', reason: '' };
    if (quoteAction(action)) return { quotation_number: '' };
    if (payrollReversalAction(action)) return { number: '', reason: '' };
    if (payrollAction(action)) return emptyPayroll(action);
    if (staffAction(action)) {
        const details = { name: '', phone: '', job_title: '', hire_date: '' };
        return action === 'employee.edit' ? { code: '', changes: details } : { code: '', ...details };
    }
    if (directoryAction(action)) {
        const names = { name_ar: '', name_en: '' };
        if (action.endsWith('.edit')) return { code: '', changes: names };
        return { code: '', ...names, ...(action === 'unit.create' ? { allows_fraction: false, decimal_places: 0 } : {}) };
    }
    if (action === 'quotation.convert') return { quotation_number: '', warehouse: '' };
    if (action === 'product.edit') return { sku: '', changes: { name_ar: '', name_en: '', sale_price: '' } };
    if (partyEdit(action)) return { party: '', changes: { name_ar: '', name_en: '', phone: '', preferred_locale: '' } };
    if (purchaseAction(action)) {
        return { vendor: '', vendor_invoice_number: '', warehouse: '', document_locale: locale, due_date: '', lines: [blankLine(action)] };
    }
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
        if (key === 'changes') {
            const changes = Object.entries(normalize(input, date)).filter(([, value]) => value !== null);
            requireField(changes.length, 'name_ar', 'record_change');
            return [key, Object.fromEntries(changes)];
        }
        if (key === 'lines') return [key, input.map((line, i) => normalize(line, date, i))];
        const value = typeof input === 'string' ? input.trim() || null : input;
        const field = row === undefined ? key : row + '-' + key;
        if (key === 'vendor_invoice_number') requireField(validInvoiceNumber(input), field, 'purchase_reference');
        if (key === 'quantity' || key === 'unit_cost' || (value && ['sale_price', 'unit_price'].includes(key))) {
            try {
                return [key, decimalInput(value ?? '', key)];
            } catch (error) {
                throw Object.assign(error, { field });
            }
        }
        if (['customer', 'vendor', 'product', 'sku', 'party', 'quotation_number'].includes(key)) requireField(value, field);
        if (typeof value === 'string') requireField(valid(value, 'Label'), field);
        if (value && ['due_date', 'expiry_date'].includes(key)) {
            requireField(valid(value, 'BusinessDate') && value >= date, field, 'record_date');
        }
        return [key, value];
    }));
}

function staffForm(action, fields, previous) {
    requireField(validStaffField(fields.code, 'code')
        && (!previous || (previous.action === action && previous.terms.code === fields.code)), 'code', 'directory_code');
    const form = { ...fields };
    const keys = ['name', 'phone', 'job_title', 'hire_date'];
    const edit = action === 'employee.edit';
    if (edit) {
        check(fields.changes && Object.keys(fields.changes).every(key => keys.includes(key)), 'record_fields');
        // Empty inputs preserve current values. Only the clear control supplies null.
        form.changes = Object.fromEntries(Object.entries(fields.changes).filter(([, value]) => value !== ''));
        requireField(Object.keys(form.changes).length, 'name', 'staff_change');
    }
    const details = edit ? form.changes : form;
    for (const key of keys) {
        if (edit && !Object.hasOwn(details, key)) continue;
        if (!edit && key !== 'name' && details[key] === '') details[key] = null;
        requireField(validStaffField(details[key], key), key, key === 'hire_date' ? 'staff_date' : 'staff_text');
        if (previous?.terms.before) requireField(details[key] !== previous.terms.before[key], key, 'staff_change');
    }
    return form;
}

function directoryForm(action, fields, previous) {
    const unit = action.startsWith('unit.');
    requireField(validDirectoryField(fields.code, unit ? 'DirectoryCode' : 'WarehouseCode')
        && (!previous || (previous.action === action && previous.terms.code === fields.code)), 'code', 'directory_code');
    const form = { ...fields };
    if (action.endsWith('.edit')) {
        form.changes = Object.fromEntries(Object.entries(fields.changes).filter(([, value]) => value !== ''));
        requireField(Object.keys(form.changes).length, 'name_ar', 'directory_change');
    } else if (form.name_en === '') form.name_en = null;
    const names = form.changes ?? form;
    for (const key of ['name_ar', 'name_en']) {
        if (form.changes && !Object.hasOwn(names, key)) continue;
        if (!form.changes && key === 'name_en' && names[key] === null) continue;
        requireField(validDirectoryField(names[key], unit ? 'UnitName' : 'WarehouseName'), key);
        if (previous?.terms.before) requireField(names[key] !== previous.terms.before[key], key, 'directory_change');
    }
    return form;
}

export function recordRequest(action, fields, previous, date, source) {
    const quote = quoteAction(action);
    if (quote) {
        requireField(validQuoteField(fields, 'QuotationForm') && (!previous || (previous.action === action
            && previous.terms.form.quotation_number === fields.quotation_number)), 'quotation_number', 'quote_number');
    }
    if (action === 'product.edit') requireField(fields.sku === fields.sku?.trim(), 'sku');
    if (previous && (returnAction(action) || previous.return_version || openingAction(action) || previous.opening_version || singleWarehouseAction(action) || previous.correction_version || previous.stock_opening_version)) check(previous.action === action, 'record_fields');
    if (previous && (payrollAction(action) || previous.payroll_version)) check(previous.action === action && previous.payroll_version === 1);
    const reversal = payrollReversalAction(action);
    if (previous && (reversal || previous.payroll_reversal_version)) check(previous.action === action && previous.payroll_reversal_version === 1);
    const form = reversal ? reversalForm(fields, date, previous?.terms)
        : payrollAction(action) ? payrollForm(action, fields, date, previous?.terms)
        : returnAction(action) ? returnForm(action, fields, previous?.terms)
        : openingAction(action) ? openingForm(fields, date, previous?.terms)
        : singleWarehouseAction(action) ? correctionForm(action, fields, date)
        : action === transferAction ? transferForm(fields)
        : staffAction(action) ? staffForm(action, fields, previous)
        : quote ? { ...fields } : directoryAction(action) ? directoryForm(action, fields, previous) : normalize(fields, date);
    if (action === 'vendor.create' && form.code) form.code = form.code.replace(/[a-z]/g, c => c.toUpperCase());
    if (!reversal && !payrollAction(action) && !returnAction(action) && !openingAction(action) && !singleWarehouseAction(action) && action !== transferAction && !quote && !staffAction(action) && !directoryAction(action) && !form.lines && !update(action) && action !== 'product.edit') requireField(form.name_ar || form.name_en, 'name_ar', 'record_name');
    if (action === 'product.create') requireField(form.unit_code, 'unit_code');
    const body = { ...mutation({ action }), action,
        form: draftEdit(action) ? { source, proposed: form } : form, ...(previous ? references(previous) : {}) };
    check(validRecord(body, previous ? 'ReviseRequest' : 'PrepareRequest'), 'record_fields');
    return body;
}

function checkAmounts(terms, date) {
    const { form } = terms;
    const purchase = Object.hasOwn(terms, 'purchase_date');
    check((purchase ? terms.purchase_date : terms.issue_date) === date);
    if (terms.source) {
        const due = new Date(date + 'T00:00:00Z');
        due.setUTCDate(due.getUTCDate() + 30);
        check(terms.source.issue_date <= date && (!terms.source.expiry_date || terms.source.expiry_date >= date)
            && terms.due_date === due.toISOString().slice(0, 10));
    } else check(form.lines.length === terms.lines.length);
    check((!form.due_date || form.due_date >= date) && (!form.expiry_date || form.expiry_date >= date));
    let subtotal = 0n, tax = 0n, total = 0n;
    for (const [i, line] of terms.lines.entries()) {
        const input = form.lines?.[i];
        if (input) {
            check(millionths(input.quantity) === millionths(line.quantity) && input.tax_code === (line.tax?.code ?? null));
            if (purchase) check(input.unit_cost === line.unit_cost);
            else check(input.unit_price === null ? line.basis === 'catalogue'
                : line.basis === 'manual' && line.unit_price === input.unit_price);
        } else check(terms.source && line.basis === 'quotation' && millionths(line.quantity) > 0n);
        const price = purchase ? line.unit_cost : line.unit_price;
        const amounts = lineAmounts(line.quantity, price, line.tax?.rate ?? '0', line.tax?.calculation === 'inclusive');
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
    if (payrollProfile(card)) check(card.company.id !== card.actor.id);
    if (card.return_version) check(card.company.id !== card.actor.id
        && validReturnText(card.company.label, 200) && validReturnText(card.actor.label, 200));
    check(card.company.id === config.company && card.actor.id === config.actor, 'DENIED_WITHOUT_DATA');
}

// A revised amount or date must not silently select another account or item.
// Compare by the entered selector so removing or reordering lines is safe.
async function checkSelections(before, after, amendment = false, sale = false) {
    // A cash handoff can carry distinct choices with identical display names.
    // Both identities must still occupy their original positions.
    const retained = i => before.lines[i]?.product.id === after.lines[i]?.product.id;
    if (amendment && after.form.warehouse === null) check(before.warehouse.id === after.warehouse.id);
    if (before.product) {
        for (const key of ['product', 'before', 'currency', 'sku', 'unit_code']) check(await digest(before[key]) === await digest(after[key]));
        return;
    }
    if (before.party) {
        for (const key of ['party', 'before', 'currency', 'code']) check(await digest(before[key]) === await digest(after[key]));
        return;
    }
    if (before.source) {
        check(before.form.quotation_number === after.form.quotation_number);
        for (const key of ['source', 'customer', 'document_locale', 'currency', 'lines', 'subtotal', 'tax_amount', 'total']) {
            check(await digest(before[key]) === await digest(after[key]));
        }
        if (before.form.warehouse === after.form.warehouse) check(before.warehouse.id === after.warehouse.id);
        return;
    }
    if (before.unit && before.unit_code === after.unit_code) check(before.unit.id === after.unit.id);
    if (!before.lines) return;
    for (const key of ['customer', 'vendor', 'warehouse']) {
        if (before[key] && before.form[key] === after.form[key]) check(before[key].id === after[key]?.id);
        if (amendment && before[key] && before[key].id === after[key]?.id) check(matches(before[key], after[key]));
    }
    for (const [i, line] of after.form.lines.entries()) {
        for (const [j, prior] of before.form.lines.entries()) {
            if (prior.tax_code && prior.tax_code === line.tax_code) {
                check(matches(before.lines[j].tax, after.lines[i].tax));
            }
            const sameProduct = prior.product === line.product && !(sale && retained(i) && retained(j)
                && before.lines[j].product.id !== after.lines[i].product.id);
            if (sameProduct) check(before.lines[j].product.id === after.lines[i].product.id);
            if (amendment) {
                for (const key of ['product', 'unit']) {
                    const old = before.lines[j][key], next = after.lines[i][key];
                    if (old.id === next.id) check(old.label === next.label);
                }
            }
            if (prior.unit_code === line.unit_code && (line.unit_code || sameProduct
                || (amendment && before.lines[j].product.id === after.lines[i].product.id))) {
                check(before.lines[j].unit.id === after.lines[i].unit.id);
            }
        }
    }
}

// Compare resolved values, ignoring selector aliases and decimal padding.
function purchaseIntent({ form, warehouse, lines }) {
    return {
        reference: form.vendor_invoice_number, due: form.due_date, warehouse: warehouse.id,
        lines: lines.map(line => [line.product.id, line.unit.id, millionths(line.quantity).toString(),
            line.unit_cost, line.tax?.code ?? null]),
    };
}

export function checkDraftSource(result, config, request, receipt) {
    checkClock(result, receipt.saved_at);
    const { card, shopDate } = result;
    check(validRecord(card, 'OpenResponse') && card.company_id === config.company && card.action === request.action
        && matches(card, profile(request)) && request.source === receipt.operation_ref
        && card.source.operation_ref === request.source && card.source.id === receipt.record.id
        && card.source.number === receipt.record.number);
    checkAmounts(card.terms, shopDate);
}

export async function checkRecordReview(result, config, request, previous, replay = false, opened) {
    const { card, shopDate, time } = result;
    checkClock(result);
    check(validRecord(card, 'Review') && matches(card, profile(request)));
    checkScope(card, config);
    // An exact replay may recover an expired review for withdrawal or revision only.
    check(card.expires_at > time || (replay && (previous || invoicePosting(card))), 'STALE_REVIEW');
    const { terms, action } = card;
    check(action === request.action && ![card.operation_ref, card.review_ref].includes(request.request_key));
    if (invoicePosting(card)) {
        const receiving = card.receiving_version === 1;
        const { source, invoice, warnings, paid, amount_due, settlement } = terms;
        const receipt = opened?.receipt;
        check(!previous && card.revision === 1 && (receiving
            ? receivingEnabled(config) && action === receivingAction && request.receiving_version === 1
            : postingEnabled(config) && action === postingAction)
            && validRecord(request, 'PrepareRequest') && receipt && validRecord(receipt, 'Result')
            && (receiving ? purchaseAction(receipt.action) : ['sale.draft', 'sale.edit'].includes(receipt.action)) && receipt.company_id === config.company
            && receipt.record.number === null && matches(source, receipt.record)
            && source.operation_ref === request.form.source && source.operation_ref === receipt.operation_ref
            && (!config.recordLocales || config.recordLocales.includes(invoice.form.document_locale))
            && (receiving || config.canChangePrice === true || invoice.lines.every(line => line.basis === 'catalogue')));
        const invoiceDate = receiving ? invoice.purchase_date : invoice.issue_date;
        checkAmounts(invoice, replay && invoiceDate < shopDate ? invoiceDate : shopDate);
        if (receiving) {
            checkClock(result, receipt.saved_at);
            check(request.form.received_in_full === true && terms.received_in_full === true
                && settlement === 'unpaid' && paid === '0.00' && invoice.currency === 'ILS' && amount_due === invoice.total);
            const original = await digest({ action: 'purchase.draft', terms: invoice });
            check(original === opened.invoiceDigest && (receipt.action !== 'purchase.draft' || original === receipt.review_digest)
                && await digest({ action, terms }) === card.review_digest);
            return;
        }
        check(settlement === 'deferred' && paid === '0.00' && invoice.currency === 'ILS'
            && amount_due === invoice.total && cents(amount_due) > 0n);
        const expected = ['credit_limit_exceeded', 'credit_limit_check_unavailable'].filter(code => warnings.includes(code));
        check(expected.length <= 1);
        if (invoice.form.due_date === null) expected.push('no_due_date');
        check(warnings.length === expected.length && expected.every((code, i) => warnings[i] === code));
        check(await digest({ action: 'sale.draft', terms: invoice }) === opened.invoiceDigest
            && await digest({ action, terms }) === card.review_digest);
        return;
    }
    if (payrollProfile(card)) {
        check(payrollAllowed(config, card) && matches(request, profile(card)) && validRecord(request, previous ? 'ReviseRequest' : 'PrepareRequest'));
        if (previous) check(matches(previous, profile(card)) && matches(request, references(previous)));
        const today = previous && replay && terms.date < shopDate ? terms.date : shopDate;
        if (card.payroll_reversal_version) {
            check(result.recordStatus == null);
            await checkPayrollReversal(card, today, previous);
        } else checkPayroll(card, today, previous?.terms);
    }
    if (card.return_version) {
        check(returnAllowed(config, action) && validRecord(request, previous ? 'ReviseRequest' : 'PrepareRequest'));
        if (previous) check(matches(request, references(previous)) && previous.return_version === 1);
        check(terms.return_date === shopDate || (previous && replay && terms.return_date < shopDate), 'STALE_REVIEW');
        checkReturn(card, previous?.terms);
    }
    if (card.opening_version) {
        check(openingsEnabled(config) && validRecord(request, previous ? 'ReviseRequest' : 'PrepareRequest'));
        if (previous) check(matches(request, references(previous)) && previous.opening_version === 1);
        checkOpening(card, shopDate, previous?.terms);
    }
    if (card.inventory_version || card.correction_version || card.stock_opening_version) {
        check(config.records === true && config.inventory === true);
        check(terms.movement_date === shopDate || (previous && replay && terms.movement_date < shopDate), 'STALE_REVIEW');
        if (previous) check(matches(request, references(previous)));
        if (card.stock_opening_version || card.correction_version) {
            if (card.stock_opening_version) {
                check(stockOpeningsEnabled(config) && validRecord(request, previous ? 'ReviseRequest' : 'PrepareRequest'));
                if (previous) check(previous.stock_opening_version === 1);
            } else check(config.corrections === true);
            checkCorrection(card, previous?.terms);
        } else checkTransfer(terms, previous?.terms);
    }
    if (card.purchase_version) {
        check(!config.recordLocales || config.recordLocales.includes(terms.form.document_locale));
        if (previous) check(matches(request, references(previous)));
    }
    if (previous) {
        check(previous.action === action && card.operation_ref === previous.operation_ref
            && card.revision === previous.revision + 1 && card.review_ref !== previous.review_ref
            && card.action_ref !== previous.action_ref);
        if (card.quote_version) {
            check(matches(request, references(previous)) && previous.review_digest === card.review_digest
                && matches(card.company, previous.company) && matches(card.actor, previous.actor));
        } else if (draftEdit(action)) await checkSelections(previous.terms.after, terms.after, !!card.amendment_version, action === 'sale.edit');
        else if (!payrollProfile(card) && !card.return_version && !card.opening_version && !card.inventory_version && !card.correction_version && !card.stock_opening_version) await checkSelections(previous.terms, terms, false, action === 'sale.draft');
    } else check(card.revision === 1);
    if (draftEdit(action)) {
        const { before, after, source } = terms;
        check(opened && source.operation_ref !== request.request_key
            && (!config.recordLocales || config.recordLocales.includes(after.form.document_locale))
            && await digest(source) === await digest(opened.source)
            && await digest(before) === await digest(opened.terms)
            && await digest(before) !== await digest(after));
        if (card.amendment_version) {
            check(opened.action === action && opened.company_id === config.company
                && (!previous || matches(request, references(previous)))
                && before.vendor.id === after.vendor.id && before.form.vendor === after.form.vendor
                && before.form.document_locale === after.form.document_locale
                && await digest(purchaseIntent(before)) !== await digest(purchaseIntent(after)));
        } else check(before.customer.id === after.customer.id
            && (action !== 'sale.edit' || before.form.document_locale === after.form.document_locale));
        const originalDate = before.purchase_date ?? before.issue_date;
        const date = previous && replay && originalDate < shopDate ? originalDate : shopDate;
        checkAmounts(before, date);
        checkAmounts(after, date);
        await checkSelections(before, after, !!card.amendment_version, action === 'sale.edit');
    }
    const echoed = draftEdit(action) ? { source: terms.source.operation_ref, proposed: terms.after.form } : terms.form ?? terms;
    const submitted = payrollProfile(card) || card.staff_version || card.directory_version || card.quote_version ? echoed : Object.fromEntries(Object.keys(request.form).map(key => [key, echoed[key]]));
    check(await digest(submitted) === await digest(request.form));
    if (card.quote_version) {
        const { issue_date, expiry_date } = terms.source;
        check(!expiry_date || expiry_date >= issue_date);
        check(quoteCurrent(card, shopDate) || (previous && replay), 'STALE_REVIEW');
    }
    if (card.directory_version || card.staff_version) {
        if (card.staff_version) {
            check(staffEnabled(config) && validRecord(request, previous ? 'ReviseRequest' : 'PrepareRequest'));
            if (previous) check(previous.staff_version === 1 && matches(request, references(previous)));
        }
        const { form, code, before, after } = terms;
        check(form.code === code);
        if (previous) check(previous.terms.code === code && await digest(previous.terms.before) === await digest(before));
        const expected = { ...(before ?? form) };
        if (before) {
            delete expected.id;
            for (const [key, value] of Object.entries(form.changes)) {
                check(expected[key] !== value);
                expected[key] = value;
            }
        } else delete expected.code;
        check(await digest(expected) === await digest(after));
    }
    if (card.catalog_version) {
        check(terms.sku === terms.form.sku && terms.sku.trim() === terms.sku);
        for (const name of ['name_ar', 'name_en']) {
            const value = terms.form.changes[name];
            if (value !== undefined) check(value.trim() === value && value.length > 0);
        }
    }
    if ((terms.party && !card.opening_version) || card.catalog_version) {
        const after = { ...terms.before, ...terms.form.changes };
        check((terms.party ?? terms.product).label === (terms.before.name_ar ?? terms.before.name_en)
            && await digest(after) === await digest(terms.after) && await digest(after) !== await digest(terms.before));
    }
    if (terms.lines) {
        // Reconcile the exact old review, without making it eligible for a new save.
        const date = terms.purchase_date ?? terms.issue_date;
        checkAmounts(terms, previous && replay && date < shopDate ? date : shopDate);
    }
    check(await digest({ action, terms }) === card.review_digest);
}

export const event = ({ request_key, client_event_id, payload_digest, operation_ref }) =>
    ({ request_key, client_event_id, payload_digest, operation_ref });
export const matches = (card, fields) => Object.entries(fields).every(([key, value]) => card[key] === value);
export const actionDigest = ({ action, review_digest }) => digest({ action, review_digest });

// A saved operation may change a party in place or create a distinct draft.
// Store only the target digest so a later lookup can check that distinction.
export async function targetProof({ action, terms, payroll_version, payroll_reversal_version, posting_version, receiving_version, return_version, opening_version, directory_version, staff_version, quote_version, inventory_version, correction_version, stock_opening_version, amendment_version,
    company, actor, review_digest }, includePurchaseInvoice = false) {
    if (payroll_version || payroll_reversal_version) return {
        target_digest: payroll_reversal_version ? await digest({ id: null, number: terms.source.number }) : await payrollTarget(),
        entity_digests: await Promise.all((payroll_reversal_version ? reversalEntities : payrollEntities)({ company, actor, terms })
            .map(entity => digest({ review_digest, id: entity?.id ?? null }))),
    };
    if (posting_version || receiving_version) return {
        target_digest: await digest({ review_digest, id: terms.source.id }),
        scope_digest: await digest({ review_digest, actor: actor.id, company: company.id }),
        source_ref: terms.source.operation_ref,
    };
    if (return_version || opening_version || inventory_version || correction_version || stock_opening_version) {
        // Keep only per-review comparisons inside the encrypted pending proof.
        const places = correction_version || stock_opening_version ? [terms.warehouse] : [terms.source, terms.destination];
        const entities = return_version ? returnEntities(action, company, actor, terms)
            : opening_version ? [company, actor, terms.party] : [company, actor, terms.product, ...places, terms.unit, terms.base_unit, terms.lot];
        return { entity_digests: await Promise.all(entities.map(entity => digest({ review_digest, id: entity?.id ?? null }))) };
    }
    if (quote_version) return { target_digest: await digest({ id: terms.source.id, number: terms.form.quotation_number }) };
    if (directory_version || staff_version) return { target_digest: await digest({ id: terms.before?.id ?? null, number: terms.code }) };
    if (terms.product) return { target_digest: await digest({ id: terms.product.id, number: terms.sku }) };
    if (terms.after?.lines) return {
        target_digest: await digest({ id: terms.source.id, number: terms.source.number }),
        // An edit digest covers both snapshots. Keep a comparison for the saved side alone.
        ...(action === 'sale.edit' ? { invoice_digest: await digest({ action: 'sale.draft', terms: terms.after }) } : {}),
        ...(amendment_version ? { source_ref: terms.source.operation_ref } : {}),
        ...(amendment_version && includePurchaseInvoice
            ? { invoice_digest: await digest({ action: 'purchase.draft', terms: terms.after }) } : {}),
    };
    if (terms.party) return { target_digest: await digest({ id: terms.party.id, number: terms.code }) };
    if (terms.source) return { target_digest: await digest({ id: terms.source.id }) };
    return {};
}

export async function verifyResult(result, parent) {
    const { card, time, recordStatus } = result;
    check(validRecord(card, 'Result') && matches(card, profile(parent)) && matches(card, references(parent))
        && card.review_digest === parent.review_digest && card.saved_at <= time
        && (card.action !== 'quotation.draft' || card.record.number !== null));
    if (card.directory_version || card.staff_version) {
        const target = parent.target_digest ?? (await targetProof(parent)).target_digest;
        check(target === await digest({ id: card.action.endsWith('.edit') ? card.record.id : null, number: card.record.number }));
    } else if (card.quote_version || card.update_version || card.draft_version || card.amendment_version || card.catalog_version) {
        const target = parent.target_digest ?? (await targetProof(parent)).target_digest;
        check(target && (card.action !== 'quotation.convert' ? target === await digest(card.record)
            : card.record.number === null && target !== await digest({ id: card.record.id })));
    }
    if (parent.dispatched) {
        check(matches(card, event(parent)) && parent.company_id === card.company_id
            && parent.dispatched <= card.saved_at && await actionDigest(card) === parent.action_digest);
    } else {
        check(parent.action === card.action && parent.company.id === card.company_id);
        const command = { ...profile(parent), ...references(parent), request_key: card.request_key,
            client_event_id: card.client_event_id, action_ref: parent.action_ref, review_digest: parent.review_digest };
        check(await digest(command) === card.payload_digest);
    }
    if (payrollProfile(card)) {
        const proof = parent.terms ? await targetProof(parent) : parent;
        const reversal = card.payroll_reversal_version === 1;
        check(reversal ? recordStatus === 'posted' : ['posted', 'reversed'].includes(recordStatus));
        check(payrollText(card.record.number, 120)
            && proof.target_digest === (reversal ? await digest({ id: null, number: card.record.number }) : await payrollTarget())
            && proof.entity_digests.length === (reversal ? 6 : 5)
            && !proof.entity_digests.includes(await digest({ review_digest: card.review_digest, id: card.record.id })));
        return recordStatus;
    }
    if (invoicePosting(card)) {
        const proof = parent.terms ? await targetProof(parent) : parent;
        check(['posted', 'void'].includes(recordStatus) && card.action === (card.receiving_version ? receivingAction : postingAction) && card.revision === 1
            && card.record.number?.trim() && ![card.request_key, card.client_event_id, card.operation_ref, card.review_ref].includes(proof.source_ref)
            && proof.target_digest === await digest({ review_digest: card.review_digest, id: card.record.id }));
        return recordStatus;
    }
    if (card.return_version || card.opening_version || card.inventory_version || card.correction_version || card.stock_opening_version) {
        if (card.return_version) check(validReturnText(card.record.number, 100) && ['posted', 'void'].includes(recordStatus));
        else check(recordStatus === 'posted' || (card.opening_version && recordStatus === 'reversed'));
        // Pausing strips the review terms but preserves the same comparison hashes.
        const { entity_digests } = parent.terms ? await targetProof(parent) : parent;
        check(Array.isArray(entity_digests) && entity_digests.length === (card.opening_version ? 3 : card.inventory_version ? 8 : 7));
        for (const id of card.inventory_version ? [card.record.id, card.record.incoming_id] : [card.record.id]) {
            check(!entity_digests.includes(await digest({ review_digest: parent.review_digest, id })));
        }
        return recordStatus;
    }
    if (card.quote_version) return validQuoteField(recordStatus, 'CurrentStatus') ? recordStatus : 'unverified';
    if (card.purchase_version && card.action === 'purchase.draft' && recordStatus === 'removed') return recordStatus;
    if (card.purchase_version || card.amendment_version || card.action === 'quotation.convert') {
        if (card.amendment_version) {
            const source = parent.source_ref ?? parent.terms.source.operation_ref;
            check(![card.operation_ref, card.review_ref, card.request_key, card.client_event_id].includes(source));
        }
        return ['draft', 'posted', 'cancelled', 'changed'].includes(recordStatus) ? recordStatus : 'unverified';
    }
    if (recordStatus === 'removed' && ['sale.draft', 'sale.edit'].includes(card.action)) return recordStatus;
    const statuses = draftEdit(card.action) || card.action.endsWith('.draft')
        ? ['draft', 'changed', 'converted', 'posted', 'cancelled', 'expired', 'accepted', 'rejected', 'sent']
        : ['active', 'changed', 'inactive'];
    return statuses.includes(recordStatus) ? recordStatus : 'unverified';
}
