<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use App\Support\Mobile\Contract\CanonicalJsonSerializer;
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
                        $body = ($ar ? 'تم اعتماد البيع ' : 'Sale confirmed ').$this->label($card['invoice_number'])."\n"
                            .($ar ? 'سند القبض ' : 'Receipt ').$this->label($card['payment_receipt_number'])."\n".$this->totals($card, $ar);
                    }
                    break;
                case 'status':
                    if ($card['state'] === 'cancelled') {
                        $body = $ar ? 'تم إلغاء الطلب.' : 'Request cancelled.';
                    } elseif (isset($payload['lookup']) && in_array($card['state'], ['unknown', 'in_progress'], true)) {
                        $body = $ar ? 'النتيجة غير مؤكدة. لا تعد العملية.' : 'Outcome pending. Do not repeat the sale.';
                        $actions[] = [$ar ? 'تحقق من النتيجة' : 'Check result', 'status', $payload['lookup']];
                    }
                    break;
                case 'exception':
                    $body = $ar ? 'تعذّر إكمال الطلب. راجعه في التطبيق.' : 'Unable to complete the request. Check the app.';
                    break;
            }
        }
        if ($body === null || mb_strlen($body) + mb_strlen($support) > 1024 || count($actions) > 3) {
            $message['body'] = $ar ? 'افتح التطبيق بأمان للمراجعة.' : 'Sign in to review in the app.';
            $message['url'] = $base.'/assistant';
            if ($job->operation) {
                $message['url'] .= '/whatsapp/review/'.$job->delivery;
                $retained['handoff'] = $card['review_ref'] ?? true;
            }

            return [$message, $retained];
        }
        $message['body'] = $body;
        foreach ($actions as [$label, $action, $data]) {
            $id = bin2hex(random_bytes(32));
            $message['buttons'][] = compact('id', 'label');
            $entry = compact('action', 'data');
            if ($action === 'confirm') {
                $entry['expected'] = ['review_digest' => $card['review_digest']] + array_intersect_key(
                    $card['terms'], array_flip(['currency', 'minor_units', 'total', 'cash_received', 'due'])
                );
            } elseif ($action === 'status') {
                $entry['expected'] = $payload['expected'];
            }
            $retained['actions'][MessagingChannel::digest('button', $id)] = $entry;
        }

        return [$message, $retained];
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
