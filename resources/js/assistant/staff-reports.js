import { check, validStaffReport, validStatement } from './protocol.js';

export const payroll = 'payroll.statement';
export const staffVersions = { protocol_version: 1, staff_report_version: 1 };

function clean(value) {
    return value.trim() === value && !/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u.test(value);
}

export const staffText = (value, type) => validStaffReport(value, type) && clean(value);

// Match the server's binary UTF-8 order, including supplementary characters.
function before(left, right) {
    const a = [...left], b = [...right];
    for (let i = 0; i < Math.min(a.length, b.length); i++) {
        if (a[i] !== b[i]) return a[i].codePointAt(0) < b[i].codePointAt(0);
    }
    return a.length < b.length;
}

export function checkMatches(card, request, config) {
    check(validStaffReport(card, 'Matches') && card.query === request.query && card.request_key === request.request_key);
    check(!card.more || card.matches.length === 5);
    const ids = new Set([config.actor, config.company]);
    let previous = '';
    for (const { id, code, label } of card.matches) {
        check(!ids.has(id) && before(previous, code));
        check(staffText(code, 'EmployeeCode') && clean(label));
        check(code.startsWith(request.query) || label.startsWith(request.query));
        ids.add(id);
        previous = code;
    }
}

export function checkPayroll(card, expectedLabel) {
    check(card.page === 1 || card.rows.length > 0);
    check(!expectedLabel || card.party.label === expectedLabel);
    check(clean(card.party.label));
    check(validStatement(card.summary.salary_outstanding, 'Amount') && validStatement(card.summary.advance_outstanding, 'Amount'));
    let previous = card.from;
    for (const { date, type, amount, number } of card.rows) {
        check(previous <= date && date <= card.to);
        check(clean(number));
        check(validStatement(amount, 'Balance'));
        check(amount === '0.00' ? ['salary_entry', 'salary_entry_reversal'].includes(type)
            : amount.startsWith('-') === type.endsWith('_reversal'));
        previous = date;
    }
}
