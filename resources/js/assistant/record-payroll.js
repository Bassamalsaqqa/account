import { check, digest, validPayroll, validPayrollReversal } from './protocol.js';
import { cents, decimalInput } from './sale.js';

export const payrollVersion = { protocol_version: 1, payroll_version: 1 };
export const payrollAction = action => validPayroll(action, 'Action');
export const payrollEnabled = config => config.enabled === true && config.records === true
    && config.workflows === true && config.payroll === true && config.baseCurrency === 'ILS';

export const payrollReversalVersion = { protocol_version: 1, payroll_reversal_version: 1 };
export const payrollReversalAction = action => validPayrollReversal(action, 'Action');
export const payrollProfile = data => data?.payroll_version === 1 || data?.payroll_reversal_version === 1;
export const payrollAllowed = (config, data) => payrollEnabled(config)
    && (!data.payroll_reversal_version || config.payrollReversals === true);

export function emptyPayroll(action) {
    if (action === 'salary.entry') return {
        employee_code: '', period_start: '', period_end: '', base_salary: '', bonus: '0.00', deduction: '0.00',
        advance_number: null, advance_amount: null,
    };
    return { employee_code: '', account: '', ...(action === 'salary.payment' ? { salary_number: '' } : {}), amount: '' };
}

export const payrollText = (value, limit) => typeof value === 'string' && value.length > 0
    && value.trim() === value && [...value].length <= limit && !/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\p{Cs}]/u.test(value);
const money = value => typeof value === 'string' && /^(?:0|[1-9]\d{0,11})\.\d{2}$/.test(value);
const positive = value => money(value) && value !== '0.00' && validPayroll(value, 'Amount');
const date = value => validPayroll(value, 'Date') && value >= '1000-01-01';
const earned = form => cents(form.base_salary) + cents(form.bonus) - cents(form.deduction);
const offset = form => cents(form.advance_amount ?? '0.00');

function requireField(ok, field, message = 'record_fields') {
    if (!ok) throw Object.assign(Error(message), { field });
}

// Normalize localized typing only at the input boundary. Wire values must already be exact.
export function payrollInput(fields) {
    const form = { ...fields };
    for (const key of ['amount', 'base_salary', 'bonus', 'deduction', 'advance_amount']) {
        if (!Object.hasOwn(form, key) || form[key] === null) continue;
        try {
            check(form[key].trim() === form[key]);
            form[key] = decimalInput(form[key], key);
        } catch {
            requireField(false, key, 'payroll_amount');
        }
    }
    return form;
}

export function payrollForm(action, form, today, previous) {
    requireField(validPayroll(form.employee_code, 'EmployeeCode') && payrollText(form.employee_code, 32), 'employee_code', 'staff_text');
    if (previous) {
        check(previous.date === today, 'STALE_REVIEW');
        for (const key of ['employee_code', 'account', 'salary_number', 'advance_number']) {
            requireField(form[key] === previous.form[key], key);
        }
    }
    if (action === 'salary.entry') {
        requireField(date(form.period_start) && form.period_start <= today, 'period_start', 'payroll_dates');
        requireField(date(form.period_end) && form.period_start <= form.period_end && form.period_end <= today, 'period_end', 'payroll_dates');
        requireField(positive(form.base_salary), 'base_salary', 'payroll_amount');
        for (const key of ['bonus', 'deduction']) requireField(money(form[key]), key, 'payroll_adjustment');
        const total = earned(form);
        requireField(total > 0n, 'deduction', 'payroll_earned');
        requireField(total <= 99999999999999n, 'bonus', 'payroll_earned');
        if (form.advance_number !== null || form.advance_amount !== null) {
            requireField(payrollText(form.advance_number, 120), 'advance_number', 'staff_text');
            requireField(positive(form.advance_amount) && offset(form) <= total, 'advance_amount', 'payroll_offset');
        }
    } else {
        requireField(payrollText(form.account, 120), 'account', 'staff_text');
        if (action === 'salary.payment') requireField(payrollText(form.salary_number, 120), 'salary_number', 'staff_text');
        requireField(positive(form.amount), 'amount', 'payroll_amount');
    }
    return { ...form };
}

export const payrollEntities = ({ company, actor, terms }) =>
    [company, actor, terms.employee, terms.account, terms.advance ?? terms.salary];

export function checkPayroll(card, today, previous) {
    const { action, terms } = card;
    const { employee, account, advance, salary, form } = terms;
    check(date(terms.date) && terms.date === today, 'STALE_REVIEW');
    payrollForm(action, form, today, previous);
    const ids = payrollEntities(card).filter(Boolean).map(item => item.id);
    check(new Set(ids).size === ids.length && terms.currency === 'ILS'
        && employee.code === form.employee_code && payrollText(employee.label, 255));
    if (previous) check(previous.employee.id === employee.id && previous.employee.label === employee.label
        && previous.account?.id === account?.id);
    if (action === 'salary.entry') {
        check(account === null && salary === null && (advance === null) === (form.advance_number === null)
            && positive(terms.earned) && money(terms.net) && cents(terms.earned) === earned(form)
            && cents(terms.net) === earned(form) - offset(form));
    } else {
        check(account?.label === form.account && advance === null && terms.earned === null && terms.net === null
            && (salary !== null) === (action === 'salary.payment'));
    }
    const source = advance ?? salary;
    if (source) {
        const prior = previous?.advance ?? previous?.salary;
        check(source.number === (advance ? form.advance_number : form.salary_number)
            && positive(source.outstanding) && money(source.remaining)
            && cents(source.outstanding) - cents(advance ? form.advance_amount : form.amount) === cents(source.remaining)
            && (!previous || (prior?.id === source.id && prior.outstanding === source.outstanding)));
    }
}

export const payrollTarget = () => digest({ id: null, number: null });

export function reversalForm(form, today, previous) {
    requireField(payrollText(form.number, 120), 'number', 'payroll_reversal_number');
    requireField(payrollText(form.reason, 200), 'reason', 'payroll_reversal_reason');
    if (previous) {
        check(previous.date === today, 'STALE_REVIEW');
        requireField(form.number === previous.form.number, 'number');
    }
    return { ...form };
}

export const reversalEntities = ({ company, actor, terms }) =>
    [company, actor, terms.source, terms.employee, terms.account, terms.allocation];

export async function checkPayrollReversal(card, today, previous) {
    const { action, terms } = card;
    const { form, source, employee, account, amount, period, allocation } = terms;
    check(date(terms.date) && terms.date === today, 'STALE_REVIEW');
    reversalForm(form, today, previous?.terms);
    const ids = reversalEntities(card).filter(Boolean).map(item => item.id);
    check(new Set(ids).size === ids.length && terms.currency === 'ILS'
        && source.number === form.number && date(source.date) && source.date <= today
        && payrollText(employee.code, 32) && payrollText(employee.label, 255));
    if (allocation) check(payrollText(allocation.number, 120) && positive(allocation.amount));
    if (action === 'salary.entry.reverse') {
        check(account === null && date(period?.start) && date(period.end)
            && period.start <= period.end && period.end <= source.date
            && positive(period.earned) && money(amount)
            && cents(amount) + cents(allocation?.amount ?? '0.00') === cents(period.earned));
    } else {
        check(period === null && payrollText(account?.label, 120) && positive(amount)
            && (action === 'salary.payment.reverse' ? allocation?.amount === amount : allocation === null));
    }
    if (previous) {
        // Only the reason may change, even when a new review has a valid digest.
        check(previous.company.label === card.company.label && previous.actor.label === card.actor.label
            && await digest({ ...previous.terms, form }) === await digest(terms));
    }
}

// Recognition is deliberately broader than the grammar. Unsupported payroll
// requests must stay local even when payroll discovery is unavailable.
export function payrollInstruction(raw) {
    const probe = raw.normalize('NFKC').replace(/[\p{Cf}\p{M}ـ]/gu, '');
    if (!/(?:^|[^a-z])(?:advanc(?:es?|ed|ing)|salar(?:y|ies|ied)|wages?|pay[\s\p{Pd}]*(?:rolls?|checks?|slips?|stubs?))(?![a-z])|سلف|راتب|رواتب|[أا]جور|[أا]جر(?:[ةه]|(?:ي|ك|نا|كم|كن|هما|هم|هن)?(?=$|[^ء-ي]))/iu.test(probe)) return null;
    if (raw.length > 128) return {};
    const text = raw.replace(/^ +| +$/g, '');
    const ar = /^سلفة +ل([ء-غف-ي]{2,32}) +([٠-٩۰-۹0-9.٫]+)$/u.exec(text);
    const en = /^advance +([0-9٠-٩۰-۹.٫]+) +to +([a-z]{2,32})$/i.exec(text);
    if (!ar && !en) return {};
    const name = ar ? ar[1] : en[2];
    if (/^(?:today|tomorrow|yesterday|cash|ils|usd|eur|jod|all|staff|employees?|اليوم|غدا|امس|أمس|الجميع|لموظفين|لدولار)$/i.test(name)) return {};
    try {
        const amount = decimalInput(ar ? ar[2] : en[1], 'amount');
        return positive(amount) ? { name, amount } : {};
    } catch {
        return {};
    }
}
