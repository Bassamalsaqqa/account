import { check, digest, parseWire, valid, validWorkflow } from './protocol.js';
import { references } from './sale.js';

const amounts = ['currency', 'minor_units', 'total', 'cash_received', 'due'];
const event = ['request_key', 'client_event_id', 'payload_digest', 'operation_ref'];
const pick = (object, keys) => Object.fromEntries(keys.map(key => [key, object[key]]));
const matches = (a, b, keys) => keys.every(key => a[key] === b[key]);

export function evidence(command, review, dispatched) {
    return {
        ...references(review), ...pick(command, event), ...(review.kind === 'work_review'
            ? { workflow_version: 1, action: review.action } : pick(review.terms, amounts)),
        review_digest: review.review_digest, expires_at: review.expires_at,
        company_id: (review.company ?? review.terms.company).id, dispatched,
    };
}

export function lookup(saved, uuid = () => crypto.randomUUID()) {
    return { protocol_version: 1, ...pick(saved, event), ...(saved.workflow_version ? { workflow_version: 1 } : {}), lookup_id: uuid() };
}

// Cancellation can lose to the original confirmation. A receipt for another
// decision on the same operation is not evidence for this attempt.
export function originalSaleReceipt(saved, card, time) {
    return valid(card, 'Receipt') && matches(saved, card, [...event, 'company_id', ...amounts, 'review_digest'])
        && card.invoice_id !== card.payment_id && saved.dispatched <= card.posted_at && card.posted_at <= time;
}

export function originalWorkReceipt(saved, card, time) {
    return validWorkflow(card, 'WorkReceipt') && matches(saved, card, [...event, 'company_id', 'action', 'review_digest'])
        && saved.dispatched <= card.posted_at && card.posted_at <= time;
}

// A receipt records the original posting. Every other observation must be
// produced during this particular lookup, even a rejection or cancellation.
export function observe(saved, card, {
    authorized = true, status = 200, requested, time, request, active, terminal, mayApprove, retained,
}) {
    if (!authorized || status === 401 || status === 403) return 'clear_scope';
    if (terminal === 'committed') return 'keep_original';
    if (terminal === 'rejected' || terminal === 'cancelled') return 'stop';
    if (status !== 200 || !card || request.lookup_id !== active || !matches(saved, request, event)
        || !matches(saved, card, [...event, 'company_id']) || !(saved.dispatched <= requested && requested <= time)) {
        return 'lookup_only';
    }
    const workflow = saved.workflow_version === 1;
    if (workflow !== (request.workflow_version === 1) || workflow !== (card.workflow_version === 1)) return 'lookup_only';
    if (workflow && card.kind === 'work_receipt') {
        return originalWorkReceipt(saved, card, time) ? 'show_original' : 'lookup_only';
    }
    if (card.kind === 'receipt') return originalSaleReceipt(saved, card, time) ? 'show_original' : 'lookup_only';
    if (!(requested <= card.checked_at && card.checked_at <= time)) return 'lookup_only';
    const validate = workflow ? validWorkflow : valid;
    if (validate(card, 'Status') && ['cancelled', 'rejected'].includes(card.state)) return 'stop';
    if (mayApprove && validate(card, 'ProvenAbsence') && request.lookup_id && card.lookup_id === request.lookup_id
        && matches(saved, card, ['review_ref', 'revision', 'expires_at', 'review_digest'])) {
        return retained && time < saved.expires_at ? 'manual_same_request' : 'fresh_review';
    }
    return 'lookup_only';
}

const decode = value => Uint8Array.from(atob(value), byte => byte.charCodeAt(0));
const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));

// One encrypted entry per attempt so two tabs cannot overwrite each other's
// recovery. The authenticated page supplies the same actor/shop key on a fresh
// login. This evidence contains no approval handle and cannot authorize a write.
export function recoveryStore(secret, storage = localStorage, namespace = 'assistant.v1') {
    const prefix = digest(secret).then(hash => namespace + '.' + hash + '.');
    const slot = async saved => await prefix + await digest(saved.client_event_id);
    const key = () => crypto.subtle.importKey('raw', decode(secret), 'AES-GCM', false, ['encrypt', 'decrypt']);

    // Storage order can change between tabs. Find just the two neighbours of
    // the current opaque key, without materializing or decrypting a list.
    function locate(start, here) {
        let previous, next, last;
        let position = here ? 1 : 0;
        let count = position;
        const size = storage.length;
        for (let i = 0; i < size; i++) {
            const name = storage.key(i);
            if (!name?.startsWith(start) || name === here) continue;
            count++;
            if (!last || name > last) last = name;
            if (here && name < here) {
                position++;
                if (!previous || name > previous) previous = name;
            } else if (!next || name < next) next = name;
        }
        return { previous, next, position, count, last };
    }

    // Keep only the opaque key for an unreadable entry. Never overwrite or
    // delete it, and let the user check a different attempt independently.
    let damaged = null;
    async function browse(current = null, direction = 0, fromEnd = false) {
        const here = current ? await slot(current) : direction ? damaged : null;
        const { previous, next, position, count, last } = locate(await prefix, here);
        const target = fromEnd ? last : !here || direction === 1 ? next : direction === -1 ? previous : null;
        if (!target) return { saved: current, damaged: !!here && !current, position, count };
        const page = { position: fromEnd ? count : position + (here ? direction : 1), count };
        try {
            const pieces = storage.getItem(target).split('.');
            check(pieces.length === 2);
            const [iv, data] = pieces;
            const plaintext = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: decode(iv) }, await key(), decode(data));
            const saved = parseWire(new TextDecoder().decode(plaintext));
            check(await slot(saved) === target);
            damaged = null;
            return { ...page, saved };
        } catch {
            damaged = target;
            return { ...page, saved: null, damaged: true };
        }
    }

    return {
        async save(saved) {
            const iv = crypto.getRandomValues(new Uint8Array(12));
            const data = new TextEncoder().encode(JSON.stringify(saved));
            const ciphertext = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await key(), data);
            const entry = encode(iv) + '.' + encode(ciphertext);
            const name = await slot(saved);
            const { position, count } = locate(await prefix, name);
            check(storage.getItem(name) == null, 'storage');
            storage.setItem(name, entry);
            check(storage.getItem(name) === entry);
            return { position, count };
        },
        browse,
        count: async () => locate(await prefix).count,
        async read() {
            const page = await browse();
            check(!page.damaged, 'storage');
            return page.saved;
        },
        async forget(saved) {
            storage.removeItem(await slot(saved));
            return locate(await prefix).count;
        },
    };
}
