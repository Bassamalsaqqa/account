import clarification from '../../../contracts/assistant/clarifications/v1/clarifications.json' with { type: 'json' };
import { checkSharing, validSharingRequest } from './sharing-wire.js';
import aliases from '../../../contracts/assistant/aliases/v1/aliases.json' with { type: 'json' };
import staffReports from '../../../contracts/assistant/staff_reports/v1/staff_reports.json' with { type: 'json' };
import statements from '../../../contracts/assistant/statements/v1/statements.json' with { type: 'json' };
import receiving from '../../../contracts/assistant/receiving/v1/receiving.json' with { type: 'json' };
import posting from '../../../contracts/assistant/posting/v1/posting.json' with { type: 'json' };
import extension from '../../../contracts/assistant/profiles/v1/profiles.json' with { type: 'json' };
import records from '../../../contracts/assistant/records/v1/records.json' with { type: 'json' };
import amendments from '../../../contracts/assistant/amendments/v1/amendments.json' with { type: 'json' };
import drafts from '../../../contracts/assistant/drafts/v1/drafts.json' with { type: 'json' };
import returns from '../../../contracts/assistant/returns/v1/returns.json' with { type: 'json' };
import openings from '../../../contracts/assistant/openings/v1/openings.json' with { type: 'json' };
import stockOpenings from '../../../contracts/assistant/stock_openings/v1/stock_openings.json' with { type: 'json' };
import corrections from '../../../contracts/assistant/corrections/v1/corrections.json' with { type: 'json' };
import inventory from '../../../contracts/assistant/inventory/v1/inventory.json' with { type: 'json' };
import purchases from '../../../contracts/assistant/purchases/v1/purchases.json' with { type: 'json' };
import quotes from '../../../contracts/assistant/quotes/v1/quotes.json' with { type: 'json' };
import payrollReversals from '../../../contracts/assistant/payroll_reversals/v1/payroll_reversals.json' with { type: 'json' };
import payroll from '../../../contracts/assistant/payroll/v1/payroll.json' with { type: 'json' };
import staff from '../../../contracts/assistant/staff/v1/staff.json' with { type: 'json' };
import directories from '../../../contracts/assistant/directories/v1/directories.json' with { type: 'json' };
import catalog from '../../../contracts/assistant/catalog/v1/catalog.json' with { type: 'json' };
import updates from '../../../contracts/assistant/updates/v1/updates.json' with { type: 'json' };
import workflows from '../../../contracts/assistant/workflows/v1/workflows.json' with { type: 'json' };
import api from '../../../contracts/assistant/v1/openapi.json' with { type: 'json' };

const extensions = { aliases, payroll_reversals: payrollReversals, staff_reports: staffReports, statements, profiles: extension, workflows, records, updates, drafts, catalog, directories, staff, payroll, quotes, purchases, inventory, amendments, corrections, openings, posting, receiving, stock_openings: stockOpenings, returns };
const recordContracts = [records, payrollReversals, updates, drafts, catalog, directories, staff, payroll, quotes, purchases, inventory, amendments, corrections, openings, posting, stockOpenings, returns];
const isRecord = profile => profile === receiving || recordContracts.includes(profile);

export function check(condition, code = 'UNVERIFIED') {
    if (!condition) throw new Error(code);
}

const { schemas, requestBodies, responses } = api.components;
const refName = node => node.$ref.split('/').at(-1);
const encoder = new TextEncoder();

// Only the closed schema vocabulary of the pinned v1 protocol is supported.
export function valid(value, rule, definitions = extension.$defs) {
    if (typeof rule === 'string') rule = schemas[rule];
    if (rule.$ref === '../../purchases/v1/purchases.json#/$defs/PurchaseTerms') return valid(value, purchases.$defs.PurchaseTerms, purchases.$defs);
    if (rule.$ref === '../../records/v1/records.json#/$defs/SaleTerms') return valid(value, records.$defs.SaleTerms, records.$defs);
    if (rule.$ref) return valid(value, rule.$ref.startsWith('#/$defs/') ? definitions[refName(rule)] : refName(rule), definitions);
    if (rule.not) {
        if (valid(value, rule.not, definitions)) return false;
        if (!rule.type) return true;
    }
    if (rule.if) {
        const branch = valid(value, rule.if, definitions) ? rule.then : rule.else;
        if (branch && !valid(value, branch, definitions)) return false;
        if (!rule.type) return true;
    }
    // Statement conditions refine a page number or row list already typed by the parent.
    if (!rule.type && rule.minimum !== undefined) return Number.isSafeInteger(value) && value >= rule.minimum;
    if (!rule.type && (rule.minItems !== undefined || rule.maxItems !== undefined)) {
        return Array.isArray(value) && value.length >= (rule.minItems ?? 0)
            && (rule.maxItems === undefined || value.length <= rule.maxItems)
            && (!rule.items || value.every(item => valid(item, rule.items, definitions)));
    }
    if (!rule.type && rule.items) return Array.isArray(value) && value.every(item => valid(item, rule.items, definitions));
    if (rule.allOf) {
        if (!rule.allOf.every(branch => valid(value, branch, definitions))) return false;
        if (!rule.type) return true;
    }
    // Partial property constraints in the directory profile's if/then branches.
    if (!rule.type && rule.properties) return value !== null && typeof value === 'object' && !Array.isArray(value)
        && (rule.required ?? []).every(key => Object.hasOwn(value, key))
        && Object.entries(rule.properties).every(([key, field]) => Object.hasOwn(value, key) && valid(value[key], field, definitions));
    if (rule.oneOf) return rule.oneOf.filter(branch => valid(value, branch, definitions)).length === 1;
    if ('const' in rule) return value === rule.const;
    if (rule.enum && Array.isArray(value)) return rule.enum.some(choice => Array.isArray(choice)
        && choice.length === value.length && choice.every((item, index) => value[index] === item));
    if (rule.enum) return rule.enum.includes(value);

    switch (rule.type) {
    case 'object':
        return value !== null && typeof value === 'object' && !Array.isArray(value)
            && (!rule.anyOf || rule.anyOf.some(branch => Object.entries(branch.properties)
                .every(([key, field]) => valid(value[key], field, definitions))))
            && (!rule.minProperties || Object.keys(value).length >= rule.minProperties)
            && rule.required.every(key => Object.hasOwn(value, key))
            && Object.keys(value).every(key => Object.hasOwn(rule.properties, key) && valid(value[key], rule.properties[key], definitions));
    case 'array':
        return Array.isArray(value) && value.length >= (rule.minItems ?? 0) && value.length <= rule.maxItems
            && (!rule.uniqueItems || new Set(value).size === value.length)
            // Statement row schemas are supplied per metric by allOf above.
            && (rule.items ? value.every(item => valid(item, rule.items, definitions))
                : definitions === statements.$defs && rule === statements.$defs.Statement.properties.rows);
    case 'integer':
        return Number.isSafeInteger(value) && value >= rule.minimum && (rule.maximum === undefined || value <= rule.maximum);
    case 'null':
        return value === null;
    case 'boolean':
        return typeof value === 'boolean';
    case 'string':
        if (typeof value !== 'string' || /[\ud800-\udfff]/u.test(value)
            || (rule.minLength && [...value].length < rule.minLength)
            || (rule.maxLength && [...value].length > rule.maxLength)
            || (rule.pattern && !new RegExp(rule.pattern, 'u').test(value))) return false;
        if (rule.format === 'date' || rule.format === 'date-time') {
            const iso = rule.format === 'date' ? value + 'T00:00:00Z' : value;
            return !iso.startsWith('0000') && Number.isFinite(Date.parse(iso))
                && new Date(iso).toISOString() === iso.slice(0, -1) + '.000Z';
        }
        return true;
    default:
        return false;
    }
}

function distinctIds(value) {
    const ids = ['operation_ref', 'request_key', 'client_event_id', 'lookup_id', 'review_ref']
        .filter(key => Object.hasOwn(value, key)).map(key => value[key]);
    if (value.inventory_version === 1 && value.kind === 'record_result' && value.record?.id === value.record?.incoming_id) return false;
    if (value.receiving_version === 1 || value.posting_version === 1 || value.draft_version === 1 || value.amendment_version === 1) {
        const source = value.form?.source ?? value.terms?.source?.operation_ref;
        if (source) ids.push(source);
    }
    return new Set(ids).size === ids.length;
}

export const validStatement = (value, name) => valid(value, statements.$defs[name], statements.$defs);
export const validStaffReport = (value, name) => valid(value, staffReports.$defs[name], staffReports.$defs);

export const validReturnText = (value, limit) => valid(value, limit === 100 ? returns.$defs.Reference100 : returns.$defs.Text200)
    && value.normalize('NFC') === value && !/[\p{C}\p{Default_Ignorable_Code_Point}\u2800]/u.test(value);
export const validOpeningCode = value => valid(value, openings.$defs.PartyCode);
export const openingActions = openings.$defs.Action.enum;
export const correctionActions = corrections.$defs.Action.enum;
export const validInvoiceNumber = value => valid(value, purchases.$defs.VendorInvoiceNumber);
export const validQuoteField = (value, rule) => valid(value, quotes.$defs[rule], quotes.$defs);
export const validStaffField = (value, key) => valid(value, staff.$defs.EmployeeCreateForm.properties[key], staff.$defs);
export const validPayrollReversal = (value, key) => valid(value, payrollReversals.$defs[key], payrollReversals.$defs);
export const validPayroll = (value, key) => valid(value, payroll.$defs[key], payroll.$defs);
export const staffAction = action => valid(action, staff.$defs.Action, staff.$defs);
export const validDirectoryField = (value, rule) => valid(value, directories.$defs[rule], directories.$defs);

export function validRecord(value, rule) {
    const definitions = (value?.payroll_reversal_version === 1 ? payrollReversals : value?.payroll_version === 1 ? payroll : value?.return_version === 1 ? returns
        : value?.stock_opening_version === 1 ? stockOpenings
        : value?.receiving_version === 1 ? receiving : value?.posting_version === 1 ? posting : value?.opening_version === 1 ? openings : value?.correction_version === 1 ? corrections : value?.amendment_version === 1 ? amendments
        : value?.inventory_version === 1 ? inventory : value?.purchase_version === 1 ? purchases : value?.quote_version === 1 ? quotes
        : value?.staff_version === 1 ? staff : value?.directory_version === 1 ? directories : value?.draft_version === 1 ? drafts : value?.catalog_version === 1 ? catalog
        : value?.update_version === 1 ? updates : records).$defs;
    return !!definitions[rule] && valid(value, definitions[rule], definitions) && distinctIds(value);
}

export const validWorkflow = (value, rule) => valid(value, workflows.$defs[rule], workflows.$defs)
    && distinctIds(value);

// JSON.parse alone loses duplicate keys and numeric spelling. Check the lexical
// constraints before handing the grammar and escaping to the native parser.
export function parseWire(text) {
    const containers = [];
    for (const [token, colon] of text.matchAll(/"(?:[^"\\]|\\.)*"([ \n\r\t]*:)?|[{}[\]]|-?[0-9][0-9eE+.-]*/g)) {
        if (token[0] === '"') {
            const value = JSON.parse(colon ? token.slice(0, -colon.length) : token);
            check(value.length <= 65536 && !/[\ud800-\udfff]/u.test(value));
            if (colon) {
                const keys = containers.at(-1);
                check(keys && !keys.has(value));
                keys.add(value);
            }
        } else if (token === '{' || token === '[') {
            check(containers.length < 32);
            containers.push(new Set());
        } else if (token === '}' || token === ']') {
            containers.pop();
        } else {
            check(Number.isSafeInteger(Number(token)) && String(Number(token)) === token);
        }
    }
    const parsed = JSON.parse(text);
    check(parsed !== null && typeof parsed === 'object');
    return parsed;
}

async function readBody(response) {
    const reader = response.body.getReader();
    const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
    let size = 0;
    let text = '';
    try {
        for (;;) {
            const { done, value } = await reader.read();
            if (done) return parseWire(text + decoder.decode());
            size += value.byteLength;
            check(size <= 1048576);
            text += decoder.decode(value, { stream: true });
        }
    } finally {
        await reader.cancel();
    }
}

const schema = definition => definition.content['application/json'].schema;

const menuVersions = value => value?.protocol_version === 1 && value.record_version === 1 && value.menu_version === 1;

export function checkRecordMenu(card, profiles) {
    check(menuVersions(card) && card.kind === 'record_menu' && Object.keys(card).length === 5
        && Array.isArray(card.cards) && card.cards.length === profiles.length);
    for (const [index, name] of profiles.entries()) {
        const definitions = extensions[name].$defs;
        check(valid(card.cards[index], definitions.Capabilities, definitions));
    }
}

async function postMenu(path, request, csrf, send) {
    const profiles = request?.profiles;
    check(csrf && menuVersions(request) && Object.keys(request).length === 4
        && Array.isArray(profiles) && profiles[0] === 'records' && profiles.length <= recordContracts.length
        && profiles.every(name => typeof name === 'string' && recordContracts.includes(extensions[name]))
        && new Set(profiles).size === profiles.length, 'INVALID_REQUEST');
    const expected = [...profiles];
    const result = await exchange(send, path, csrf, JSON.stringify(request), { 'Content-Type': 'application/json' });
    if (result.status !== 200) {
        const rule = schemas['Error' + result.status];
        check(rule && valid(result.card, rule));
        throw Object.assign(Error(result.card.code), { status: result.status });
    }
    check(valid(result.shopDate, 'BusinessDate'));
    checkRecordMenu(result.card, expected);
    return result;
}

export async function post(action, request, csrf, send = fetch, followUp = false, balance = null) {
    const selecting = balance !== null && balance !== true;
    check(balance === null || (action === 'profiles/ask' && !followUp && !Object.hasOwn(request, 'context_ref')
        && !Object.hasOwn(request, 'operation_ref') && (!selecting || valid(balance, clarification.$defs.token))), 'INVALID_REQUEST');
    check(!followUp || (followUp === true && action === 'profiles/ask' && !Object.hasOwn(request, 'context_ref')), 'INVALID_REQUEST');
    const masked = Object.hasOwn(request, 'reselect_lines');
    const discovery = action === 'records/capabilities' || action === 'drafts/capabilities';
    let base = request;
    if (masked) {
        const edit = request.action === 'sale.edit' && ['drafts/prepare', 'drafts/revise'].includes(action);
        const lines = edit ? request.form?.proposed?.lines : request.form?.lines;
        const mask = request.reselect_lines;
        check((edit || (request.action === 'sale.draft' && action === 'records/revise'))
            && Array.isArray(lines) && Array.isArray(mask) && mask.length > 0 && mask.length <= 12
            && Array.from(mask).every((i, n) => Number.isInteger(i) && i >= 0 && i < 12 && i < lines.length
                && (!n || i > mask[n - 1])), 'INVALID_REQUEST');
        base = { ...request };
        delete base.reselect_lines;
    }
    const path = '/api/assistant/v1/' + action;
    if (action === 'records/menu') return postMenu(path, request, csrf, send);
    if (action === 'sale-handoff') {
        check(csrf && valid(request, clarification.handoff) && distinctIds(request), 'INVALID_REQUEST');
        const result = await exchange(send, path, csrf, JSON.stringify(request),
            { 'Content-Type': 'application/json', [clarification.handoffHeader]: '1' });
        if (result.status !== 200) {
            const error = schemas['Error' + result.status];
            check(error && valid(result.card, error));
            throw Error(result.card.code);
        }
        check(valid(result.card, 'Receipt') || (validRecord(result.card, 'Review')
            && result.card.action === 'sale.draft' && valid(result.shopDate, 'BusinessDate')));
        return result;
    }
    const operation = api.paths[path]?.post;
    const [family, ...parts] = action.split('/');
    const contract = Object.hasOwn(extensions, family) ? extensions[family] : null;
    const verb = parts.join('/');
    if (family === 'sharing') {
        check(csrf && validSharingRequest(verb, request), 'INVALID_REQUEST');
        const result = await exchange(send, path, csrf, JSON.stringify(request), { 'Content-Type': 'application/json' });
        if (result.status !== 200) {
            const rule = schemas['Error' + result.status];
            check(rule && valid(result.card, rule));
            throw Object.assign(Error(result.card.code), { status: result.status });
        }
        checkSharing(verb, request, result);
        return result;
    }
    const operations = contract?.['x-operations'];
    const optional = operations && Object.hasOwn(operations, verb) ? operations[verb] : null;
    const body = JSON.stringify(request);
    check(csrf && (optional || operation) && ((contract !== workflows && !isRecord(contract)) || distinctIds(request)) && encoder.encode(body).length <= 65536
        && valid(base, optional?.request ?? schema(requestBodies[refName(operation.requestBody)]), contract?.$defs), 'INVALID_REQUEST');

    const headers = { 'Content-Type': 'application/json' };
    const lifecycle = !['confirm', 'status', 'cancel'].includes(verb) ? null
        : family === 'purchases' ? '2' : ['records', 'drafts', 'posting', 'receiving'].includes(family) ? '1' : null;
    if (masked || discovery) headers['X-Assistant-Sale-Reselect'] = '1';
    if (lifecycle) headers['X-Assistant-Receipt-Lifecycle'] = lifecycle;
    if (action === 'capabilities') headers[clarification.handoffHeader] = '1';
    if (action === 'profiles/capabilities' || balance) headers[clarification.balanceHeader] = '1';
    if (action === 'profiles/capabilities' || balance) headers['X-Assistant-Customer-History'] = '1';
    if (selecting) headers[clarification.selectionHeader] = balance;
    if (action === 'profiles/capabilities') headers['X-Assistant-Aliases'] = '1';
    if (followUp || action === 'profiles/capabilities') headers['X-Assistant-Follow-Up'] = '1';
    if (action === 'profiles/capabilities' || action === 'profiles/ask') headers['X-Assistant-Catalogue-Price'] = '1';
    const result = await exchange(send, path, csrf, body, headers);
    if (result.status === 200 && balance === true && result.card?.kind === 'balance_choices') {
        check(valid(result.card, clarification.choices, clarification.$defs));
        return result;
    }
    if (result.status === 200 && selecting) check(valid(result.card, 'Answer') && result.card.metric === 'record.balance');
    const expected = operation?.responses[result.status];
    const rule = optional
        ? (result.status === 200 ? optional.response : schemas['Error' + result.status])
        : expected && schema(responses[refName(expected)]);
    check(rule && valid(result.card, rule, contract?.$defs) && ((contract !== workflows && !isRecord(contract)) || distinctIds(result.card)));
    if (result.status !== 200) throw Object.assign(Error(result.card.code), { status: result.status });
    const { card, started, time, shopDate, documentStatus } = result;
    if (action === 'capabilities' && result.saleHandoff) return { card, started, time, saleHandoff: true };
    if (action === 'profiles/capabilities') return { card, started, time, customerHistory: result.customerHistory, balanceChoices: result.balanceChoices, followUps: result.followUps, aliases: result.aliases };
    if (result.customerHistory || result.payment !== null || result.customerCode !== null) {
        check(balance && result.customerHistory && result.role === 'customer' && card.kind === 'answer'
            && card.metric === 'record.balance' && validStatement(shopDate, 'BusinessDate')
            && (result.payment === 'none' || (validStatement(result.payment, 'BusinessDate') && result.payment <= shopDate)));
        const code = result.customerCode === null ? null : decodeURIComponent(result.customerCode);
        check(code === null || validStatement(code, 'PartyCode'));
        return { card, started, time, history: { date: result.payment, code } };
    }
    if (contract === aliases) {
        check(card.request_key === request.request_key && card.actor.id !== card.company.id);
        if (verb === 'lookup') {
            check(card.nickname === request.nickname);
            if (card.match) {
                check(card.revision && ![card.actor.id, card.company.id].includes(card.match.party.id)
                    && card.match.confirmed_at <= time && card.match.expires_at > time);
            }
        }
    }
    if (followUp) check(card.kind === 'insight' && card.metric === 'sales.summary');
    if (contract === statements || contract === staffReports) {
        check(valid(shopDate, 'BusinessDate'));
        return { card, started, time, shopDate };
    }
    if (isRecord(contract)) {
        check(valid(shopDate, 'BusinessDate'));
        if (family === 'purchases' && result.lifecycle !== null) check(result.recordStatus === 'removed');
        if (result.recordStatus === 'removed' || (result.recordStatus === 'void' && family !== 'returns')) {
            check(lifecycle && result.lifecycle === lifecycle && card.kind === 'record_result'
                && (result.recordStatus === 'removed' ? ['sale.draft', 'sale.edit', 'purchase.draft'].includes(card.action)
                    : ['posting', 'receiving'].includes(family)));
        }
        if (masked) check(result.reselection, 'UNAVAILABLE');
        return { card, started, time, shopDate, recordStatus: result.recordStatus,
            ...(masked || discovery ? { reselection: result.reselection } : {}) };
    }
    if (contract === workflows) return { card, started, time, shopDate, documentStatus };
    return card.kind === 'receipt' && documentStatus ? { card, started, time, documentStatus } : { card, started, time };
}

async function exchange(send, path, csrf, body, headers) {
    const response = await send(path, {
        method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store',
        headers: { ...headers, Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body, signal: AbortSignal.timeout(30000),
    });
    // Clear visibility even if the session boundary returned an HTML denial.
    // Only a fully validated capabilities denial may leave independent grants intact.
    check(![401, 419].includes(response.status) && (response.status !== 403 || path.endsWith('/capabilities')
        || path === '/api/assistant/v1/records/menu'),
        'DENIED_WITHOUT_DATA');
    const time = response.headers.get('X-Assistant-Time');
    const started = response.headers.get('X-Assistant-Started-At');
    check(valid(time, 'Instant') && valid(started, 'Instant') && started <= time
        && /^application\/json(?:\s*;\s*charset=utf-8)?$/i.test(response.headers.get('Content-Type'))
        && /(?:^|,)\s*no-store\s*(?:,|$)/i.test(response.headers.get('Cache-Control')));
    const shopDate = response.headers.get('X-Assistant-Shop-Date');
    const documentStatus = response.headers.get('X-Assistant-Document-Status');
    check(!shopDate || /^\d{4}-\d{2}-\d{2}$/.test(shopDate));
    check(!documentStatus || ['posted', 'reversed'].includes(documentStatus));
    const aliasMode = response.headers.get('X-Assistant-Aliases');
    return { aliases: ['1', 'erase'].includes(aliasMode) ? aliasMode : null, status: response.status, card: await readBody(response), started, time, shopDate, documentStatus,
        saleHandoff: response.headers.get(clarification.handoffHeader) === '1',
        customerHistory: response.headers.get('X-Assistant-Customer-History') === '1',
        payment: response.headers.get('X-Assistant-Last-Payment'),
        customerCode: response.headers.get('X-Assistant-Customer-Code'),
        role: response.headers.get('X-Assistant-Balance-Role'),
        balanceChoices: response.headers.get(clarification.balanceHeader) === '1',
        followUps: response.headers.get('X-Assistant-Follow-Up') === '1',
        reselection: response.headers.get('X-Assistant-Sale-Reselect') === '1',
        lifecycle: response.headers.get('X-Assistant-Receipt-Lifecycle'),
        recordStatus: response.headers.get('X-Assistant-Record-Status') };
}

export async function digest(value) {
    const canonical = JSON.stringify(value, (_, item) => item && typeof item === 'object' && !Array.isArray(item)
        ? Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]])) : item);
    const bytes = await crypto.subtle.digest('SHA-256', encoder.encode(canonical));
    return 'sha256:' + Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');
}

export async function transfer(file, permit, csrf, send = fetch) {
    check(csrf && valid(permit, 'MediaPermit') && permit.content_type === file.type
        && file.size > 0 && file.size <= Math.min(2097152, permit.byte_limit), 'media_invalid');
    // A Blob lets the browser set an exact Content-Length, without filenames,
    // form fields, data URLs or a multipart envelope.
    const { card, status, started, time } = await exchange(send, '/api/assistant/v1/media/transfer', csrf, file, {
        'Content-Type': file.type, 'X-Assistant-Operation': permit.operation_ref, 'X-Assistant-Upload': permit.upload_ref,
    });
    if (status !== 200 && schemas['Error' + status] && valid(card, 'Error' + status)) throw Error(card.code);
    check(status === 200 && started < permit.expires_at && card.protocol_version === 1
        && card.operation_ref === permit.operation_ref && valid(card.media_ref, 'OpaqueToken')
        && valid(card.expires_at, 'Instant') && card.expires_at > time && Object.keys(card).length === 4);
    return { kind: 'media', operation_ref: card.operation_ref, media_ref: card.media_ref };
}
