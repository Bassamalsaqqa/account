<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Application\AI\Workflows\CashWorkflows;
use App\Support\Mobile\Contract\CanonicalJsonSerializer;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Closed protocol-1 renderer. The recipient sees random button IDs, never proposal handles or command parameters. */
final class MessageCards
{
    /** @param array<string,mixed> $payload
     * @return array{array<string,mixed>,array<string,mixed>} */
    public function render(object $job, object $recipient, array $payload): array
    {
        $ar = app()->getLocale() === 'ar';
        $support = ($ar ? 'للمساعدة تواصل مع ' : 'Contact support at ').config('assistant_messaging.support');
        $base = rtrim(config('app.url'), '/');
        $message = ['support' => $support, 'buttons' => []];
        $retained = [];
        if ($job->kind === 'proof') {
            $message['body'] = ($ar ? 'رمز الربط. لا تشاركه مع أحد ' : 'Your linking code. Keep it private ').$payload['code'];

            return [$message, []];
        }
        $outside = $recipient->last_inbound_at <= now()->subDay()->toDateTimeString();
        $cash = isset($payload['card']['workflow_version']);
        if ($cash && (! $recipient->private_device || $outside)) {
            throw new InvalidArgumentException;
        }
        if ($job->kind === 'alert' || $outside) {
            $template = ($job->kind === 'alert' ? 'inventory_digest_' : 'open_assistant_').app()->getLocale();
            if (! in_array($template, config('assistant_messaging.approved_templates'), true)) {
                throw new InvalidArgumentException;
            }
            $message['template'] = $template;
            $message['body'] = $ar ? 'افتح التاجر الصغير لمراجعة المستجدات. أرسل إيقاف لإيقاف الرسائل.' : 'Open Small Trader to review updates. Reply STOP to stop messages.';
            $message['url'] = $base.($job->kind === 'alert' ? '/reports' : '/assistant');
            if ($job->operation) {
                $message['url'] .= '/whatsapp/review/'.$job->delivery;
                $retained['handoff'] = true;
            }

            return [$message, $retained];
        }

        $card = $payload['card'];
        $actions = [];
        $body = null;
        if ($recipient->private_device) {
            switch ($card['kind']) {
                case 'work_review':
                case 'work_receipt':
                    [$body, $actions] = $this->cash($card, $ar, $payload['retry'] ?? null, $payload['document_status'] ?? null);
                    if ($card['kind'] === 'work_review') {
                        $retained['correction'] = ['family' => $card['action'], 'data' => CashWorkflows::VERSION + $this->parent($card)];
                    }
                    break;
                case 'review':
                    [$body, $actions] = $this->sale($card, $ar);
                    break;
                case 'choice':
                    if ($card['state'] === 'needs_choice' && count($card['options']) <= 2) {
                        $body = $this->label($card['company']['label'])."\n".($ar ? 'اختر من القائمة' : 'Choose a match');
                        foreach ($card['options'] as $i => $option) {
                            $n = $i + 1;
                            $body .= "\n".$n.' · '.$this->label($option['label']);
                            $actions[] = [($ar ? 'اختيار ' : 'Choose ').$n, 'revise', $this->choose($card, $option['choice_ref'])];
                        }
                        $actions[] = [$ar ? 'إلغاء' : 'Cancel', 'cancel', $this->parent($card)];
                    }
                    break;
                case 'answer':
                    if ($card['metric'] === 'record.balance' && $card['basis'] === 'posted_ledger') {
                        $direction = match ($card['direction']) {
                            'owed_to_shop' => $ar ? 'عليه' : 'Owes the shop',
                            'owed_by_shop' => $ar ? 'له' : 'The shop owes',
                            'settled' => $ar ? 'مسدّد' : 'Settled',
                            default => throw new InvalidArgumentException,
                        };
                        $body = $this->label($card['company']['label']).' · '.$this->label($card['record']['label'])."\n"
                            .$direction.' '.$this->money($card['balance']).' '.$card['currency']."\n"
                            .($ar ? 'حسب الحركات المعتمدة في ' : 'Posted ledger as of ').$card['as_of'];
                    }
                    break;
                case 'receipt':
                    if ($card['state'] === 'committed' && $card['minor_units'] === 2 && $card['invoice_id'] !== $card['payment_id']) {
                        $body = ($ar ? 'تم اعتماد البيع ' : 'Sale confirmed ').$this->documentNumber($card['invoice_number'], $ar)."\n"
                            .($ar ? 'سند القبض ' : 'Receipt ').$this->documentNumber($card['payment_receipt_number'], $ar)."\n".$this->totals($card, $ar);
                        if (($payload['document_status'] ?? null) === 'reversed') {
                            $body = ($ar ? 'عُكس القبض لاحقًا. هذه مبالغ البيع الأصلية.'
                                : 'The collection was later reversed. These are the original sale amounts.')."\n".$body;
                        }
                    }
                    break;
                case 'status':
                    if ($card['state'] === 'cancelled') {
                        $body = $ar ? 'تم إلغاء الطلب.' : 'Request cancelled.';
                    } elseif ($cash && $card['state'] === 'known_absent') {
                        $body = $ar
                            ? 'تحقّقنا من الطلب ولم تُسجَّل العملية. انتهت صلاحية المراجعة. اطلب مراجعة جديدة قبل التأكيد.'
                            : 'We checked this request and found no posting. The review expired. Request a fresh review before confirming.';
                    } elseif ($card['state'] === 'known_absent') {
                        $body = $ar
                            ? 'تحقّقنا من الطلب ولم يُسجّل البيع. اطلب مراجعة جديدة قبل التأكيد.'
                            : 'We checked this sale and found no posting. Request a fresh review before confirming.';
                    } elseif (isset($payload['lookup']) && in_array($card['state'], ['unknown', 'in_progress'], true)) {
                        $body = $ar ? 'النتيجة غير مؤكدة. لا تعد العملية.' : ($cash ? 'Outcome pending. Do not repeat the payment or transfer.' : 'Outcome pending. Do not repeat the sale.');
                        $actions[] = [$ar ? 'تحقق من النتيجة' : 'Check result', 'status', $payload['lookup']];
                    }
                    break;
                case 'exception':
                    $body = $ar ? 'تعذّر إكمال الطلب. راجعه في التطبيق.' : 'Unable to complete the request. Check the app.';
                    break;
            }
        }
        if ($body === null || mb_strlen($body) + mb_strlen($support) > 1024 || count($actions) > 3) {
            if ($cash) {
                throw new InvalidArgumentException;
            }
            $message['body'] = $ar ? 'افتح التطبيق بأمان للمراجعة.' : 'Sign in to review in the app.';
            $message['url'] = $base.'/assistant';
            if ($job->operation) {
                $message['url'] .= '/whatsapp/review/'.$job->delivery;
                $retained['handoff'] = $card['review_ref'] ?? true;
            }

            return [$message, $retained];
        }
        $message['body'] = $body;
        if ($card['kind'] === 'review') {
            $retained['correction'] = [
                'family' => 'sale.cash.partial', 'data' => $this->parent($card),
                'customer' => $card['terms']['customer']['label'],
                'lines' => array_map(static fn ($line) => [
                    'line_ref' => $line['line_ref'], 'unit' => $line['unit']['label'], 'quantity' => $line['quantity'],
                    'choice_ref' => $line['offer']['choice_ref'] ?? null,
                ], $card['terms']['lines']),
            ];
        }
        foreach ($actions as [$label, $action, $data]) {
            $id = bin2hex(random_bytes(32));
            $message['buttons'][] = compact('id', 'label');
            $entry = compact('action', 'data');
            if (! $cash && $action === 'confirm') {
                $entry['expected'] = ['review_digest' => $card['review_digest']] + array_intersect_key(
                    $card['terms'], array_flip(['currency', 'minor_units', 'total', 'cash_received', 'due'])
                );
            } elseif (! $cash && $action === 'status') {
                $entry['expected'] = $payload['expected'];
            }
            $retained['actions'][MessagingChannel::digest('button', $id)] = $entry;
        }

        return [$message, $retained];
    }

    /** @param array<string,mixed> $card
     * @param array<string,mixed>|null $retry
     * @return array{string,list<array<mixed>>} */
    private function cash(array $card, bool $ar, ?array $retry, ?string $documentStatus): array
    {
        $t = $card['terms'];
        $posted = $card['kind'] === 'work_receipt';
        [$direction, $title, $confirm, $other] = match ($card['action']) {
            'customer.receipt' => ['in', $ar ? 'قبض نقدي من عميل' : 'Cash receipt from customer',
                $ar ? 'اعتماد القبض' : 'Confirm receipt', $ar ? 'من العميل ' : 'From customer '],
            'vendor.payment' => ['out', $ar ? 'دفع نقدي لمورد' : 'Cash payment to supplier',
                $ar ? 'اعتماد الدفع' : 'Confirm payment', $ar ? 'للمورد ' : 'To supplier '],
            'expense.cash' => ['out', $ar ? 'مصروف تشغيلي نقدي' : 'Cash operating expense',
                $ar ? 'اعتماد المصروف' : 'Confirm expense', $ar ? 'الفئة ' : 'Category '],
            'account.transfer' => ['transfer', $ar ? 'تحويل داخلي' : 'Internal transfer',
                $ar ? 'اعتماد التحويل' : 'Confirm transfer', $ar ? 'إلى حساب ' : 'To account '],
            default => throw new InvalidArgumentException,
        };
        if (($card['workflow_version'] ?? null) !== 1 || $card['protocol_version'] !== 1
            || ($posted && ! in_array($documentStatus, ['posted', 'reversed'], true))
            || $card['state'] !== ($posted ? 'committed' : 'awaiting_confirmation')
            || $t['direction'] !== $direction || $t['currency'] !== 'ILS' || $t['amount'] === '0.00'
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $t['date'])
            || array_diff(array_keys($t), ['direction', 'amount', 'currency', 'date', 'account', 'counterparty', 'description', 'allocations', 'unallocated'])
            || ! hash_equals(CanonicalJsonSerializer::computeDigest(Arr::only($card, ['action', 'terms'])), $card['review_digest'])) {
            throw new InvalidArgumentException;
        }
        $body = ($posted ? ($ar ? 'التسجيل الأصلي · ' : 'Original posting · ') : ($ar ? 'مراجعة · ' : 'Review · ')).$title;
        if ($posted) {
            $body .= ' · '.$this->documentNumber($card['document']['number'], $ar, $ar ? 'رقم المستند ' : 'Document ');
            if ($documentStatus === 'reversed') {
                $body = ($ar ? 'عُكست هذه العملية لاحقًا.' : 'This transaction was later reversed.')."\n".$body;
            }
        }
        $body .= "\n".$this->cashLabel($card['company']['label']).' · '.($ar ? 'الموظف ' : 'Staff ').$this->cashLabel($card['actor']['label'])
            ."\n\u{2066}".$t['date']."\u{2069} · ".$this->money($t['amount']).' ILS'
            ."\n".($direction === 'in' ? ($ar ? 'إلى حساب ' : 'Into account ') : ($ar ? 'من حساب ' : 'From account ')).$this->cashLabel($t['account']['label'])
            ."\n".$other.$this->cashLabel($t['counterparty']['label']);
        if ($t['description'] !== $title && $t['description'] !== $t['counterparty']['label']) {
            $body .= "\n".($ar ? 'الوصف ' : 'Description ').$this->cashLabel($t['description']);
        }
        if (in_array($card['action'], ['customer.receipt', 'vendor.payment'], true)) {
            if (! array_is_list($t['allocations']) || count($t['allocations']) > 1
                || $t['unallocated'] !== ($t['allocations'] === [] ? $t['amount'] : '0.00')) {
                throw new InvalidArgumentException;
            }
            foreach ($t['allocations'] as $invoice) {
                if ($invoice['amount'] !== $t['amount'] || array_diff(array_keys($invoice), ['id', 'label', 'amount', 'outstanding'])) {
                    throw new InvalidArgumentException;
                }
                $body .= "\n".($ar ? 'الفاتورة ' : 'Invoice ').$this->cashLabel($invoice['label'])
                    .' · '.($ar ? 'المستحق قبل الدفعة ' : 'Due before payment ').$this->money($invoice['outstanding']).' ILS'
                    ."\n".($ar ? 'المخصّص للفاتورة ' : 'Allocated ').$this->money($invoice['amount']).' ILS';
            }
            $body .= "\n".($ar ? 'على الحساب ' : 'Unallocated ').$this->money($t['unallocated']).' ILS';
        } elseif ($t['allocations'] !== [] || $t['unallocated'] !== null) {
            throw new InvalidArgumentException;
        }
        if ($posted) {
            return [$body, []];
        }
        if (! preg_match('/^[a-zA-Z0-9_-]{43}$/D', $card['action_ref'])) {
            throw new InvalidArgumentException;
        }
        $parent = CashWorkflows::VERSION + $this->parent($card);
        $approval = $parent + ['client_event_id' => (string) Str::uuid(), 'review_digest' => $card['review_digest'], 'action_ref' => $card['action_ref']];
        if ($retry) {
            $approval['request_key'] = $retry['request_key'];
            $approval['client_event_id'] = $retry['client_event_id'];
            $body .= "\n".($ar ? 'لم تُسجّل العملية. راجعها قبل إعادة المحاولة.' : 'No posting found. Review before retrying.');
        }
        $approval['payload_digest'] = CanonicalJsonSerializer::computeDigest($approval);
        if ($retry && ! hash_equals($retry['payload_digest'], $approval['payload_digest'])) {
            throw new InvalidArgumentException;
        }
        $body .= "\n".($ar ? 'للتعديل، ردّ على هذه الرسالة بالطلب الكامل.' : 'To edit, reply to this message with the full corrected request.');

        return [$body, [[$confirm, 'confirm', $approval], [$ar ? 'إلغاء' : 'Cancel', 'cancel', CashWorkflows::VERSION + $this->parent($card)]]];
    }

    private function documentNumber(string $number, bool $ar, string $prefix = ''): string
    {
        try {
            return $prefix.$this->cashLabel($number);
        } catch (InvalidArgumentException) {
            // Retain verified outcomes even when the configured number contains messaging markup.
            return $ar ? 'راجع رقم المستند في التطبيق.' : 'Check the document number in the app.';
        }
    }

    private function cashLabel(string $label): string
    {
        if (preg_match('/[\p{Zl}\p{Zp}*~`_@]|\p{L}[.]\p{L}/u', $label)) {
            throw new InvalidArgumentException;
        }

        return $this->label($label);
    }

    /** @param array<string,mixed> $card
     * @return array{?string,list<array<mixed>>} */
    private function sale(array $card, bool $ar): array
    {
        $t = $card['terms'];
        if (array_diff(array_keys($t), ['company', 'actor', 'intent', 'business_date', 'customer', 'warehouse', 'cash_account',
            'lines', 'discount', 'tax', 'currency', 'minor_units', 'total', 'cash_received', 'due'])
            || $card['state'] !== 'awaiting_confirmation' || $t['intent'] !== 'sale.cash.partial'
            || $t['currency'] !== 'ILS' || $t['minor_units'] !== 2 || ! $t['lines'] || $t['discount'] !== '0.00' || $t['tax'] !== '0.00'
            || ! hash_equals(CanonicalJsonSerializer::computeDigest($t), $card['review_digest'])
            || ! preg_match('/^[a-zA-Z0-9_-]{43}$/D', $card['action_ref'])) {
            return [null, []];
        }
        $body = ($ar ? 'مراجعة البيع · ' : 'Review sale · ').$this->label($t['company']['label']).' · '.$t['business_date']."\n"
            .($ar ? 'العميل ' : 'Customer ').$this->label($t['customer']['label']).' · '.($ar ? 'الموظف ' : 'Staff ').$this->label($t['actor']['label'])."\n"
            .($ar ? 'المخزن ' : 'Warehouse ').$this->label($t['warehouse']['label']).' · '.($ar ? 'الصندوق ' : 'Cash account ').$this->label($t['cash_account']['label']);
        $actions = [];
        foreach ($t['lines'] as $line) {
            if (array_diff(array_keys($line), ['line_ref', 'product', 'unit', 'conversion', 'quantity', 'unit_price', 'basis',
                'discount', 'tax_rate', 'tax_inclusive', 'tax', 'line_total', 'offer'])
                || $line['discount'] !== '0.00' || $line['tax'] !== '0.00' || $line['tax_inclusive'] !== false || $line['tax_rate'] !== '0'
                || ! in_array($line['basis']['kind'], ['catalogue', 'selected_prior', 'manual'], true)) {
                return [null, []];
            }
            $body .= "\n".$this->label($line['product']['label']).' · '.$this->number($line['quantity']).' '.$this->label($line['unit']['label'])
                .' (×'.$this->number($line['conversion']).') × '.$this->money($line['unit_price']).' = '.$this->money($line['line_total']);
            if (isset($line['offer']) || $line['basis']['kind'] === 'selected_prior') {
                $source = $line['offer']['source'] ?? $line['basis']['source'];
                $body .= "\n".($ar ? 'السعر السابق ' : 'Previous price ').$this->money($source['unit_price']).' '.$source['currency']
                    .' · '.$this->number($source['prior_quantity']).' '.$this->label($source['unit_label']).' · '.$source['source_date'].' · '.$this->label($source['source_number']);
                if (isset($line['offer'])) {
                    $actions[] = [$ar ? 'اختر السعر السابق' : 'Use previous price', 'revise', $this->choose($card, $line['offer']['choice_ref'])];
                }
            }
        }
        $body .= "\n".($ar ? 'بدون خصم أو ضريبة' : 'No discount or tax')."\n".$this->totals($t, $ar);
        $confirm = $this->parent($card) + ['client_event_id' => (string) Str::uuid(),
            'review_digest' => $card['review_digest'], 'action_ref' => $card['action_ref']];
        $confirm['payload_digest'] = CanonicalJsonSerializer::computeDigest($confirm);
        $actions[] = [$ar ? 'اعتماد البيع' : 'Confirm sale', 'confirm', $confirm];
        $actions[] = [$ar ? 'إلغاء' : 'Cancel', 'cancel', $this->parent($card)];

        return [$body, $actions];
    }

    /** @param array<string,mixed> $card */
    private function totals(array $card, bool $ar): string
    {
        return ($ar ? 'الإجمالي ' : 'Total ').$this->money($card['total']).' '.$card['currency']
            .' · '.($ar ? 'المقبوض ' : 'Received ').$this->money($card['cash_received'])
            .' · '.($ar ? 'المتبقي ' : 'Due ').$this->money($card['due']);
    }

    /** @param array<string,mixed> $card
     * @return array<string,mixed> */
    private function parent(array $card): array
    {
        return ['protocol_version' => 1, 'request_key' => (string) Str::uuid(), 'operation_ref' => $card['operation_ref'],
            'review_ref' => $card['review_ref'], 'revision' => $card['revision']];
    }

    /** @param array<string,mixed> $card
     * @return array<string,mixed> */
    private function choose(array $card, string $choice): array
    {
        return $this->parent($card) + ['change' => ['kind' => 'choose', 'choice_ref' => $choice]];
    }

    private function label(string $label): string
    {
        if (! preg_match('/^(?=.*\S)[^\p{C}<>]{1,200}$/uD', $label) || preg_match('/https?:|www\./iu', $label)) {
            throw new InvalidArgumentException;
        }

        return "\u{2068}".$label."\u{2069}";
    }

    private function number(string $value, bool $money = false): string
    {
        if (! preg_match($money ? '/^[0-9]{1,14}\.[0-9]{2}$/D' : '/^[0-9]+(?:\.[0-9]+)?$/D', $value)) {
            throw new InvalidArgumentException;
        }

        return "\u{2066}".$value."\u{2069}";
    }

    private function money(string $value): string
    {
        return $this->number($value, true);
    }
}
