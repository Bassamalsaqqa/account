import { decimalInput, matchesSaleSource } from './sale.js';

const normalize = text => text.normalize('NFKC').replace(/[\u0640\u064b-\u065f\u200b-\u200f]/gu, '')
    .replace(/[,،]/gu, ' ').trim().replace(/\s+/gu, ' ').replace(/[?؟!.]$/u, '').trim().toLowerCase();

// Recognize whole instructions only. These prompts never infer a payment or a price.
export function salePrompt(text, reviewing = false) {
    const value = normalize(text);
    if (/^(?:قبضت مي[ةه] [إا]لا خمس[ةه]|(?:i )?(?:received|collected) (?:a |one )?hundred (?:minus|less) five)$/u.test(value)) return 'cash_digits';
    if (/^(?:بعتله مش قبضت منه|(?:i )?sold (?:to )?him (?:not |didn’t |didn't )(?:collected|collect)(?: from him)?)$/u.test(value)) return 'sale_details';
    if (/^(?:بعته عالدفتر وما قبضت [إا]شي|اعملها نقدي لا خليها (?:عالحساب|على الحساب)|(?:i )?sold (?:it )?on credit (?:and )?(?:received|collected) nothing|(?:make it )?cash no (?:put it )?on (?:account|credit))$/u.test(value)) return reviewing ? 'sale_credit_review' : 'sale_credit';
    if (/^(?:سجل ل\p{L}+ (?:مي[ةه]|\p{N}+)|record (?:\p{N}+|one hundred) for \p{L}+)$/u.test(value)) return 'sale_direction';
    if (/^(?:بكم آخر مرة بعنا .+ بال\p{L}+|last price for .+ (?:by|per) (?:the )?\p{L}+|how much did we last sell .+ (?:by|per) (?:the )?\p{L}+ for)$/u.test(value)) return 'sale_unit';
    if (/^(?:موافق اعتمدها|approve it)$/u.test(value)) return 'sale_button';
    return null;
}

// Match the unit across all lines before considering quantity or offer availability.
const units = [
    ['ream', 'reams', 'رزمة', 'رزم'], ['box', 'boxes', 'علبة', 'علب'], ['notebook', 'notebooks', 'دفتر', 'دفاتر'],
    ['carton', 'cartons', 'كرتونة', 'كراتين'], ['kg', 'kilogram', 'kilograms', 'كيلو', 'كيلوغرام'],
    ['litre', 'liter', 'litres', 'liters', 'لتر', 'لترات'], ['piece', 'pieces', 'قطعة', 'قطع', 'حبة', 'حبات'],
    ['صندوق', 'صناديق'], ['كيس', 'أكياس'], ['بكيت', 'بكيتات'],
];
const counts = {
    'واحد': '1', 'واحدة': '1', 'وحدة': '1', 'تنين': '2', 'اتنين': '2', 'اثنين': '2',
    'ثنتين': '2', 'ثلاث': '3', 'ثلاثة': '3', 'تلات': '3', 'تلاتة': '3', 'أربع': '4',
    'اربع': '4', 'أربعة': '4', 'اربعة': '4', 'خمس': '5', 'خمسة': '5', 'ست': '6',
    'ستة': '6', 'سبع': '7', 'سبعة': '7', 'ثمان': '8', 'ثمانية': '8', 'تمان': '8',
    'تمانية': '8', 'تسع': '9', 'تسعة': '9', 'عشر': '10', 'عشرة': '10', 'عشرين': '20',
    'ثلاثين': '30', 'أربعين': '40', 'خمسين': '50', 'ستين': '60', 'سبعين': '70', 'ثمانين': '80',
    'تسعين': '90', 'مية': '100', 'مئة': '100', 'ميتين': '200', 'one': '1', 'two': '2',
    'three': '3', 'four': '4', 'five': '5', 'six': '6', 'seven': '7', 'eight': '8',
    'nine': '9', 'ten': '10',
};

function matchingLine(lines, unit) {
    const aliases = units.find(group => group.includes(unit));
    if (!aliases) return null;
    const matches = lines.filter(line => aliases.includes(line.unit.label.trim().toLowerCase()));
    return matches.length === 1 ? matches[0] : null;
}

function count(word) {
    const digits = word.replace(/[٠-٩۰-۹]/gu, digit => String(digit.charCodeAt(0) & 15));
    if (/^[1-9][0-9]{0,13}$/u.test(digits)) return digits;
    return Object.hasOwn(counts, word) ? counts[word] : null;
}

export function saleCorrection(text, terms, canChangePrice) {
    // Prompt normalization removes punctuation and invisible characters. Never do that for edits.
    if (/[\p{Cf}\p{Cc}]/u.test(text)) return null;
    const value = text.trim().replace(/ +/gu, ' ').toLowerCase();
    const payment = /^(?:قبضت|cash received|(?:i )?(?:received|collected)) ([0-9٠-٩۰-۹]+(?:[٫.][0-9٠-٩۰-۹]+)?)(?: (ils|شيكل))?$/u.exec(value);
    if (payment) {
        if (payment[2] && terms.currency !== 'ILS') return null;
        return { kind: 'set_cash_received', cash_received: decimalInput(payment[1], 'cash_received', terms.total) };
    }
    const edit = /^(?:قصدي|i meant) ([\p{L}\p{Nd}]+) (\p{L}+) (?:مش|not) ([\p{L}\p{Nd}]+)$/u.exec(value);
    if (edit) {
        const line = matchingLine(terms.lines, edit[2]);
        const quantity = count(edit[1]);
        if (!line || !quantity || quantity === line.quantity || count(edit[3]) !== line.quantity) return null;
        return { kind: 'set_quantity', line_ref: line.line_ref, quantity };
    }
    if (!canChangePrice) return null;
    const ar = /^خلّ?ي ال(\p{L}+) بآخر سعر بعناه (ل.+)$/u.exec(value);
    const price = ar ?? /^use the last price per ([a-z]+) for (.+)$/u.exec(value) ?? /^use the last ([a-z]+) price for (.+)$/u.exec(value);
    if (!price) return null;
    const customer = terms.customer.label.trim().toLowerCase();
    const expected = ar ? 'ل' + customer.replace(/^ال/u, 'ل') : customer;
    if (price[2] !== expected) return null;
    const line = matchingLine(terms.lines, price[1]);
    return line?.offer && !line.basis.source && matchesSaleSource(terms, line, line.offer.source)
        ? { kind: 'choose', choice_ref: line.offer.choice_ref } : null;
}
