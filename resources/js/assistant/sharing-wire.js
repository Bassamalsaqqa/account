import { check, validStatement as valid } from './protocol.js';

export const sharingVersion = { protocol_version: 1, sharing_version: 1 };
export const sharingScope = { channel: 'synthetic_whatsapp', scope: 'all_currencies' };
const exact = (value, keys) => value && typeof value === 'object' && !Array.isArray(value)
    && Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key));
const echoes = (value, fields) => Object.entries(fields).every(([key, expected]) => value[key] === expected);
const matches = (value, pattern) => typeof value === 'string' && pattern.test(value);

export function validSharingRequest(verb, body) {
    if (!body || !echoes(body, sharingVersion)) return false;
    const keys = Object.keys(sharingVersion);
    if (verb === 'capabilities') return exact(body, keys);
    if (!valid(body.request_key, 'RequestId') || !echoes(body, sharingScope)) return false;
    keys.push('request_key', 'channel', 'scope');
    if (verb === 'review') return exact(body, [...keys, 'party_id', 'party_code', 'from', 'to'])
        && valid(body.party_id, 'PublicId') && valid(body.party_code, 'PartyCode')
        && valid(body.from, 'BusinessDate') && valid(body.to, 'BusinessDate') && body.from <= body.to
        && Date.parse(body.to) - Date.parse(body.from) < 366 * 86400000;
    if (verb === 'approve' && body.approved === true) keys.push('approved');
    else if (verb !== 'status') return false;
    return exact(body, [...keys, 'review_ref', 'review_digest', 'share_id'])
        && valid(body.review_ref, 'RequestId') && body.review_ref !== body.request_key
        && valid(body.share_id, 'PublicId') && matches(body.review_digest, /^sha256:[a-f0-9]{64}$/);
}

function cents(value, signed = false) {
    check(matches(value, /^-?(0|[1-9][0-9]{0,17})\.[0-9]{2}$/) && value !== '-0.00'
        && (signed || !value.startsWith('-')));
    return BigInt(value.replace('.', ''));
}

function checkCurrencies({ currencies, from, to }) {
    check(Array.isArray(currencies) && currencies.length >= 1 && currencies.length <= 8);
    let previous = '', count = 0;
    for (const item of currencies) {
        check(exact(item, ['currency', 'opening', 'debits', 'credits', 'closing', 'rows'])
            && valid(item.currency, 'Currency') && item.currency > previous && Array.isArray(item.rows));
        previous = item.currency;
        count += item.rows.length;
        check(count <= 100);
        let balance = cents(item.opening, true), debits = 0n, credits = 0n, date = from;
        for (const row of item.rows) {
            check(exact(row, ['number', 'date', 'debit', 'credit', 'balance'])
                && valid(row.date, 'BusinessDate') && row.date >= date && row.date <= to
                && valid(row.number, 'Label') && [...row.number].length <= 120);
            date = row.date;
            const debit = cents(row.debit), credit = cents(row.credit);
            debits += debit;
            credits += credit;
            balance += debit - credit;
            check(balance === cents(row.balance, true));
        }
        check(debits === cents(item.debits) && credits === cents(item.credits) && balance === cents(item.closing, true));
    }
}

export function checkSharing(verb, request, { card, time }) {
    const { approved, ...fields } = request;
    const keys = [...Object.keys(fields), 'company', 'actor', 'kind'];
    check(validSharingRequest(verb, request) && valid(time, 'Instant') && card && echoes(card, fields)
        && valid(card.company, 'Named') && valid(card.actor, 'Named') && card.company.id !== card.actor.id);
    if (verb === 'capabilities') return check(exact(card, [...keys, 'available'])
        && card.kind === 'sharing_capabilities' && typeof card.available === 'boolean');
    if (verb !== 'review') return check(exact(card, [...keys, 'state', 'simulated_at'])
        && card.kind === 'sharing_receipt' && (card.state === 'simulated'
            ? valid(card.simulated_at, 'Instant') && card.simulated_at <= time
            : !approved && card.state === 'not_simulated' && card.simulated_at === null));
    check(exact(card, [...keys, 'party', 'share_id', 'recipient', 'issued_at', 'expires_at',
        'review_expires_at', 'locale', 'review_digest', 'currencies']) && card.kind === 'sharing_review'
        && valid(card.party, 'Named') && card.party.id === request.party_id && valid(card.share_id, 'PublicId')
        && new Set([card.actor.id, card.company.id, card.party.id, card.share_id]).size === 4
        && matches(card.recipient, /^•••• [0-9]{4}$/) && ['ar', 'en'].includes(card.locale)
        && matches(card.review_digest, /^sha256:[a-f0-9]{64}$/)
        && [card.issued_at, card.expires_at, card.review_expires_at].every(value => valid(value, 'Instant'))
        && card.issued_at <= time && time < card.review_expires_at && card.review_expires_at <= card.expires_at
        && Date.parse(card.review_expires_at) - Date.parse(time) <= 300000);
    checkCurrencies(card);
}
