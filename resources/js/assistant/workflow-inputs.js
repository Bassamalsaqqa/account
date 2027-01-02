import { decimalInput } from './sale.js';
import { cashInstruction } from './workflows.js';

export function cashDraft(terms) {
    return {
        amount: terms?.amount ?? '',
        account: terms?.account.label ?? '',
        other: terms?.counterparty.label ?? '',
        allocation: terms?.allocations.length ? 'invoice' : terms?.unallocated ? 'unallocated' : '',
        invoice: terms?.allocations[0]?.label ?? '',
    };
}

const validLabel = value => typeof value === 'string' && value.length <= 240 && [...value].length <= 120
    && value === value.trim() && /[\p{L}\p{N}]/u.test(value) && !/["<>\p{C}\p{Zl}\p{Zp}]/u.test(value);

export function composeCash(action, draft, locale) {
    const party = action === 'customer.receipt' || action === 'vendor.payment';
    const { account, other, allocation, invoice } = draft;
    let amount;
    try {
        if (draft.amount.length > 17 || draft.amount.trim() !== draft.amount) return { field: 'amount' };
        amount = decimalInput(draft.amount, 'amount');
        if (amount === '0.00' || (party && amount.length > 15)) return { field: 'amount' };
    } catch {
        return { field: 'amount' };
    }
    if (!validLabel(account)) return { field: 'account' };
    if (!validLabel(other) || (action === 'account.transfer' && account === other)) return { field: 'other' };
    const ar = locale === 'ar';
    let suffix = '';
    if (party) {
        if (!['invoice', 'unallocated'].includes(allocation)) return { field: 'allocation' };
        if (allocation === 'invoice') {
            if (!validLabel(invoice)) return { field: 'invoice' };
            suffix = ar ? `لفاتورة "${invoice}"` : `invoice "${invoice}"`;
        } else suffix = ar ? 'على الحساب' : 'unallocated';
    }

    let text;
    switch (action) {
    case 'customer.receipt':
        text = ar ? `قبضت ${amount} شيكل نقدا من العميل "${other}" في "${account}" اليوم ${suffix}`
            : `Receive ${amount} ILS cash from customer "${other}" into "${account}" today ${suffix}`;
        break;
    case 'vendor.payment':
        text = ar ? `دفعت ${amount} شيكل نقدا للمورد "${other}" من "${account}" اليوم ${suffix}`
            : `Pay ${amount} ILS cash to supplier "${other}" from "${account}" today ${suffix}`;
        break;
    case 'expense.cash':
        text = ar ? `مصروف نقدي ${amount} شيكل لفئة "${other}" من "${account}" اليوم`
            : `Record cash expense ${amount} ILS for "${other}" from "${account}" today`;
        break;
    case 'account.transfer':
        text = ar ? `تحويل داخلي ${amount} شيكل من "${account}" إلى "${other}" اليوم`
            : `Record internal transfer ${amount} ILS from "${account}" to "${other}" today`;
        break;
    default:
        return { field: 'other' };
    }
    return cashInstruction(text) === action ? { text } : { field: 'amount' };
}
