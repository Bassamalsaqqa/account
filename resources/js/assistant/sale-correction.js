import { decimalInput } from './sale.js';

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

export function saleCorrection(text, terms, canChangePrice) {
    const value = normalize(text);
    const payment = /^(?:قبضت|(?:i )?(?:received|collected)) ([0-9٠-٩۰-۹]+(?:[٫.][0-9٠-٩۰-۹]+)?)$/iu.exec(text.trim());
    if (payment) return { kind: 'set_cash_received', cash_received: decimalInput(payment[1], 'cash_received', terms.total) };
    const reams = terms.lines.filter(line => /^(?:رزمة|reams?)$/u.test(normalize(line.unit.label)));
    if (reams.length !== 1) return null;
    const [line] = reams;
    if (/^(?:قصدي خمسة رزم مش أربعة|i meant five reams not four)$/u.test(value) && line.quantity === '4') {
        return { kind: 'set_quantity', line_ref: line.line_ref, quantity: '5' };
    }
    const price = /^(?:خلي الرزمة بآخر سعر بعناه ل|use the last price per ream for )(.+)$/u.exec(value);
    if (price && canChangePrice && line.offer && !line.basis.source && (price[1] === normalize(terms.customer.label)
        || (value.startsWith('خلي ') && price[1].startsWith('ل') && 'ا' + price[1] === normalize(terms.customer.label)))) {
        return { kind: 'choose', choice_ref: line.offer.choice_ref };
    }
    return null;
}
