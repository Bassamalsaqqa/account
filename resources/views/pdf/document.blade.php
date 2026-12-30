<!DOCTYPE html>
<html lang="{{ $data->locale }}" dir="{{ $data->locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if($reviewOnly ?? false)
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'">
    @endif
    <title>{{ \Illuminate\Support\Facades\Lang::has('documents.' . $data->type) ? __('documents.' . $data->type) : (\Illuminate\Support\Facades\Lang::has('sales.' . $data->type) ? __('sales.' . $data->type) : $data->type) }} {{ $data->document['number'] ?? '' }}</title>
    @php
        $accentColor = $data->presentation['accent_color'] ?? '#255fd6';
        $template = $data->presentation['template'] ?? 'classic';
    @endphp
    <style>
        @include('pdf.document-styles')
        @if ($template === 'modern')
        /* Modern Template Enhancements */
        .header-banner {
            background-color: {{ $accentColor }};
            color: #ffffff;
            padding: 12px 14px;
            border-radius: 6px;
            margin-bottom: 12px;
        }
        table.data-table th {
            background-color: {{ $accentColor }};
            color: #ffffff;
            border-bottom: none;
        }
        table.totals-table tr.grand-total-row td {
            background-color: #f8fafc;
            color: {{ $accentColor }};
            border-top: 2px solid {{ $accentColor }};
            border-bottom: 2px solid {{ $accentColor }};
        }
        .identity-box {
            border-{{ $data->locale === 'ar' ? 'right' : 'left' }}: 4px solid {{ $accentColor }};
        }
        @elseif ($template === 'compact')
        /* Compact Template Enhancements */
        body {
            font-size: 8pt;
            line-height: 1.25;
            padding: 8px;
        }
        h1 { font-size: 13pt; margin: 0 0 2px 0; }
        h2 { font-size: 11pt; margin: 0 0 3px 0; }
        h3 { font-size: 10pt; margin: 8px 0 4px 0; }
        .header-table { margin-bottom: 6px; }
        .identity-box { padding: 5px 8px; margin-bottom: 6px; font-size: 8pt; }
        table.data-table { margin: 6px 0; }
        table.data-table th { padding: 4px 4px; font-size: 7.5pt; }
        table.data-table td { padding: 3px 4px; font-size: 8pt; }
        table.totals-table { margin: 6px 0; }
        table.totals-table td { padding: 3px 5px; font-size: 8pt; }
        table.totals-table tr.grand-total-row td { font-size: 9.5pt; padding: 4px 5px; }
        .terms-container { margin-top: 8px; padding-top: 6px; }
        .terms-block, .notes-block { margin-bottom: 4px; font-size: 7.5pt; }
        @endif

        .footer-qr-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 14px;
            page-break-inside: avoid;
        }
        .footer-qr-table td {
            border: none;
            padding: 4px;
            vertical-align: middle;
        }
    </style>
    @includeWhen($printControls ?? false, 'pdf.preview-table-styles')
</head>
<body class="template-{{ $template }}">
    @includeWhen(($printControls ?? false) && !($reviewOnly ?? false), 'pdf.preview-controls')
    @php
        $transDoc = function(string $key) {
            if (\Illuminate\Support\Facades\Lang::has('documents.' . $key)) {
                return __('documents.' . $key);
            }
            if (\Illuminate\Support\Facades\Lang::has('sales.' . $key)) {
                return __('sales.' . $key);
            }
            return $key;
        };
        $status = $data->document['status'] ?? null;
        $showQr = isset($data->presentation['show_qr']) ? (bool) $data->presentation['show_qr'] : !empty($qrDataUri);
    @endphp

    @if ($template === 'modern')
        <div class="header-banner">
            <table style="width: 100%; border-collapse: collapse;">
                <tr>
                    <td style="border: none; padding: 0; color: #ffffff; vertical-align: middle;">
                        <div style="font-size: 14pt; font-weight: bold; margin-bottom: 2px;">{{ $transDoc($data->type) }}</div>
                        <div style="font-size: 9.5pt; opacity: 0.9;" class="code" dir="ltr">{{ $data->document['number'] ?? '' }}</div>
                    </td>
                    <td style="border: none; padding: 0; text-align: {{ $data->locale === 'ar' ? 'left' : 'right' }}; color: #ffffff; vertical-align: middle;">
                        @if (!empty($data->document['issue_date']))
                            <div style="font-size: 8.5pt;">{{ $transDoc('issue_date') }}: <span class="date" dir="ltr" style="color: #ffffff;">{{ $data->document['issue_date'] }}</span></div>
                        @endif
                        @if (!empty($data->document['currency_code']))
                            <div style="font-size: 8.5pt; opacity: 0.9;">{{ $transDoc('currency') }}: <span dir="ltr" style="color: #ffffff;">{{ $data->document['currency_code'] }}</span></div>
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    @endif

    {{-- Header: Company & Document Info --}}
    <table class="header-table">
        <tr>
            <td style="width: 55%;">
                @if(!empty($data->presentation['logo']))
                    <div><img src="{{ $data->presentation['logo'] }}" alt="Logo" class="company-logo"></div>
                @endif
                <h1>{{ $data->company['name'] }}</h1>
                @if(!empty($data->company['business_name']))
                    <p>{{ $data->company['business_name'] }}</p>
                @endif
                @if(!empty($data->company['address']))
                    <p>{{ $data->company['address'] }}</p>
                @endif
                <p>
                    @if(!empty($data->company['phone']))<span dir="ltr">{{ $data->company['phone'] }}</span>@endif
                    @if(!empty($data->company['email'])) <span dir="ltr">{{ $data->company['email'] }}</span>@endif
                </p>
                @if(!empty($data->company['tax_number']))
                    <p>{{ $transDoc('tax_number') }}: <span class="code" dir="ltr">{{ $data->company['tax_number'] }}</span></p>
                @endif
                @if(!empty($data->company['registration_number']))
                    <p>{{ $transDoc('registration_number') }}: <span class="code" dir="ltr">{{ $data->company['registration_number'] }}</span></p>
                @endif
            </td>
            <td style="width: 45%; text-align: {{ $data->locale === 'ar' ? 'left' : 'right' }};">
                @if ($template !== 'modern')
                    <h2>{{ $transDoc($data->type) }} <span class="code" dir="ltr">{{ $data->document['number'] ?? '' }}</span></h2>
                @endif
                @if(!empty($data->document['currency_code']))
                    <p>{{ $transDoc('currency') }}: <span dir="ltr">{{ $data->document['currency_code'] }}</span></p>
                @endif
                @if($data->statement !== null && empty($data->document['from_date']))
                    <p>{{ __('financial_documents.from_start') }}</p>
                @endif
                @foreach(['from_date', 'to_date'] as $dateField)
                    @if(!empty($data->document[$dateField]))<p>{{ $transDoc($dateField) }}: <span dir="ltr">{{ $data->document[$dateField] }}</span></p>@endif
                @endforeach
                @if($status)
                    @php
                        $statusClass = match($status) {
                            'draft' => 'status-draft',
                            'posted' => 'status-posted',
                            'void', 'voided' => 'status-void',
                            'reversed' => 'status-reversed',
                            default => 'status-default',
                        };
                        $statusText = match($status) {
                            'draft' => $transDoc('status_draft'),
                            'posted' => $transDoc('status_posted'),
                            'void', 'voided' => $transDoc('status_void'),
                            'reversed' => $transDoc('status_reversed'),
                            'sent', 'accepted', 'rejected', 'expired', 'converted' => $transDoc('status_'.$status),
                            default => $status,
                        };
                    @endphp
                    <div><span class="status-badge {{ $statusClass }}">{{ $statusText }}</span></div>
                @endif
                @if(!empty($data->document['issue_date']))
                    <p>{{ $transDoc('issue_date') }}: <span class="date" dir="ltr">{{ $data->document['issue_date'] }}</span></p>
                @endif
                @if(!empty($data->document['due_date']))
                    <p>{{ $transDoc('due_date') }}: <span class="date" dir="ltr">{{ $data->document['due_date'] }}</span></p>
                @endif
                @if(!empty($data->document['valid_until']))
                    <p>{{ $transDoc('valid_until') }}: <span class="date" dir="ltr">{{ $data->document['valid_until'] }}</span></p>
                @endif
                @if(!empty($data->document['original_reference']))
                    <p>{{ $transDoc('original_reference') }}: <span class="code" dir="ltr">{{ $data->document['original_reference'] }}</span></p>
                @elseif(filled($data->document['reference'] ?? null))
                    <p>{{ $transDoc('reference') }}: <span class="code" dir="ltr">{{ $data->document['reference'] }}</span></p>
                @endif
                @if(!empty($data->document['payment_method']))
                    <p>{{ $transDoc('payment_method') }}: {{ $transDoc('method_' . $data->document['payment_method']) }}</p>
                @endif
                @if($status === 'posted' && !empty($data->document['payment_status']))
                    <p>{{ (isset($data->document['issued_at']) || ($reviewOnly ?? false)) ? __('financial_documents.issued_payment_status') : $transDoc('current_payment_status') }}: {{ $transDoc($data->document['payment_status']) }}</p>
                @endif
                @if(!empty($data->document['money_account']))
                    <p>{{ $transDoc('money_account') }}: {{ $data->document['money_account'] }}</p>
                @endif
                @if(!empty($data->document['base_currency_code']) && $data->document['base_currency_code'] !== ($data->document['currency_code'] ?? null))
                    <p>{{ $transDoc('base_currency') }}: <span dir="ltr">{{ $data->document['base_currency_code'] }}</span>
                    @if(!empty($data->document['exchange_rate']))
                        | {{ $transDoc('exchange_rate') }}: <span dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($data->document['exchange_rate']) }}</span>
                    @endif
                    </p>
                @endif
            </td>
        </tr>
    </table>

    {{-- Party / Customer Details --}}
    <div class="identity-box">
        <strong>{{ $data->customer['name'] }}</strong>
        @if(!empty($data->customer['business_name']))
            <p>{{ $data->customer['business_name'] }}</p>
        @endif
        @if(!empty($data->customer['address']))
            <p>{{ $data->customer['address'] }}</p>
        @endif
        <p>
            @if(!empty($data->customer['phone']))<span dir="ltr">{{ $data->customer['phone'] }}</span>@endif
            @if(!empty($data->customer['email'])) <span dir="ltr">{{ $data->customer['email'] }}</span>@endif
        </p>
        @if(!empty($data->customer['tax_number']))
            <p>{{ $transDoc('tax_number') }}: <span class="code" dir="ltr">{{ $data->customer['tax_number'] }}</span></p>
        @endif
        @if(!empty($data->customer['registration_number']))
            <p>{{ $transDoc('registration_number') }}: <span class="code" dir="ltr">{{ $data->customer['registration_number'] }}</span></p>
        @endif
    </div>

    {{-- Content Section: Statement vs Receipt vs Standard Documents --}}
    @if($data->statement !== null)
        @include('pdf.statement', ['statement' => $data->statement, 'statementType' => $data->type, 'vendorStatement' => false])
    @elseif($data->type === 'customer_payment')
        {{-- Customer Receipt Mode --}}
        @php
            $publicLines = [];
            $laterLines = $data->applications;
            foreach ($data->lines as $line) {
                if (!empty($line['is_later_application']) || !empty($line['is_private'])) {
                    $laterLines[] = $line;
                } else {
                    $publicLines[] = $line;
                }
            }
            $hasDualCurrency = false;
            foreach ($publicLines as $line) {
                if (isset($line['payment_currency_amount']) || isset($line['settlement_base_value'])
                    || ($line['currency_code'] ?? $data->document['currency_code']) !== ($line['payment_currency_code'] ?? $data->document['currency_code'])) {
                    $hasDualCurrency = true;
                    break;
                }
            }
        @endphp

        @if($printControls ?? false)
            <div class="preview-table" role="region" tabindex="0" aria-label="{{ $transDoc($data->type) }}">
        @endif
        <table class="data-table receipt-lines">
            <thead>
                <tr>
                    <th scope="col" style="width: {{ $hasDualCurrency ? '34%' : '60%' }};">{{ $transDoc('invoice') }}</th>
                    @if($hasDualCurrency)
                        <th scope="col" style="width: 22%;" class="number">{{ $transDoc('invoice_principal') }}</th>
                    @endif
                    <th scope="col" style="width: {{ $hasDualCurrency ? '22%' : '40%' }};" class="number">{{ $transDoc('payment_applied') }}</th>
                    @if($hasDualCurrency)
                        <th scope="col" style="width: 22%;" class="number">{{ $transDoc('settlement_base_value') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($publicLines as $line)
                    @php
                        $principalCurr = $line['currency_code'] ?? $data->document['currency_code'];
                        $principalAmt = $line['total'] ?? $line['unit_price'] ?? null;
                        $paymentCurr = $line['payment_currency_code'] ?? $data->document['currency_code'];
                        $paymentAmt = $line['payment_currency_amount'] ?? ($principalCurr === $paymentCurr ? $principalAmt : null);
                        $baseCurr = $line['base_currency_code'] ?? $data->document['base_currency_code'] ?? null;
                    @endphp
                    <tr>
                        <td><strong dir="ltr">{{ $line['item_description'] }}</strong></td>
                        @if($hasDualCurrency)
                            <td class="number" dir="ltr" data-label="{{ $transDoc('invoice_principal') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($principalAmt) }} {{ $principalCurr }}</td>
                        @endif
                        <td class="number" dir="ltr" data-label="{{ $transDoc('payment_applied') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($paymentAmt) }} {{ $paymentCurr }}</td>
                        @if($hasDualCurrency)
                            <td class="number" dir="ltr" data-label="{{ $transDoc('settlement_base_value') }}">
                                @if(isset($line['settlement_base_value']) && $baseCurr)
                                    {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['settlement_base_value']) }} {{ $baseCurr }}
                                @else
                                    —
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="2">{{ __('financial_documents.no_allocations') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @if($printControls ?? false)
            </div>
        @endif

        {{-- Totals for Receipt --}}
        <table class="totals-table">
            <tbody>
                <tr class="grand-total-row">
                    <td><strong>{{ $transDoc('payment_amount') }}</strong></td>
                    <td class="number" dir="ltr">
                        <strong>
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data->document['grand_total'] ?? null) }} {{ $data->document['currency_code'] }}
                        </strong>
                    </td>
                </tr>
                @if(!empty($data->document['amount_base']) && !empty($data->document['base_currency_code']) && $data->document['base_currency_code'] !== ($data->document['currency_code'] ?? null))
                    <tr class="base-amount-row">
                        <td>{{ $transDoc('amount_in_base_currency') }} ({{ $data->document['base_currency_code'] }})</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($data->document['amount_base'], $data->document['base_currency_code']) }} {{ $data->document['base_currency_code'] }}
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>

        {{-- Distinct Later Applications Section (Separated & Labelled) --}}
        @if(!empty($laterLines))
            <div class="later-applications-section">
                <h4>{{ $transDoc('later_applications_private') }}</h4>
                @if($printControls ?? false)
                    <div class="preview-table" role="region" tabindex="0" aria-label="{{ $transDoc('later_applications_private') }}">
                @endif
                <table class="data-table receipt-lines" style="margin: 4px 0;">
                    <thead>
                        <tr>
                            <th>{{ $transDoc('invoice') }}</th>
                            <th class="number">{{ $transDoc('invoice_principal') }}</th>
                            <th class="number">{{ $transDoc('payment_applied') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($laterLines as $lLine)
                            @php
                                $lPrincipalCurr = $lLine['currency_code'] ?? $data->document['currency_code'];
                                $lPrincipalAmt = $lLine['total'] ?? $lLine['unit_price'] ?? null;
                                $lPaymentCurr = $lLine['payment_currency_code'] ?? $data->document['currency_code'];
                                $lPaymentAmt = $lLine['payment_currency_amount'] ?? ($lPrincipalCurr === $lPaymentCurr ? $lPrincipalAmt : null);
                            @endphp
                            <tr>
                                <td><span class="code" dir="ltr">{{ $lLine['item_description'] }}</span>
                                    @if(isset($lLine['application_date']))<br><span dir="ltr">{{ $lLine['application_date'] }}</span>@endif
                                    @if(isset($lLine['status']))<br>{{ $transDoc('status_'.$lLine['status']) }}@endif
                                </td>
                                <td class="number" dir="ltr" data-label="{{ $transDoc('invoice_principal') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($lPrincipalAmt) }} {{ $lPrincipalCurr }}</td>
                                <td class="number" dir="ltr" data-label="{{ $transDoc('payment_applied') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($lPaymentAmt) }} {{ $lPaymentCurr }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if($printControls ?? false)
                    </div>
                @endif
            </div>
        @endif
    @else
        {{-- Standard Documents: Quotation, Sales Invoice, Sales Return, Purchase, etc. --}}
        @if($printControls ?? false)
            <div class="preview-table" role="region" tabindex="0" aria-label="{{ $transDoc($data->type) }}">
        @endif
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 48%;">{{ $transDoc('product') }}</th>
                    <th style="width: 16%;" class="number">{{ $transDoc('quantity') }}</th>
                    <th style="width: 18%;" class="number">{{ $transDoc('unit_price') }}</th>
                    <th style="width: 18%;" class="number">{{ $transDoc(\App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($data->document['discount_total'] ?? null) ? 'after_discount' : 'total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($data->lines as $line)
                    <tr>
                        <td>
                            @if(isset($line['image']))
                                <img src="{{ $line['image'] }}" alt="" width="50" height="50" style="vertical-align: middle; margin-inline-end: 6px;">
                            @endif
                            <strong dir="auto">{!! nl2br(e($line['item_description'])) !!}</strong>
                            {{-- The issued snapshot contains each line's share of the total, not the original discount inputs. --}}
                            @include('partials.line-adjustments', [
                                'discountKey' => 'discount_share',
                                'discount' => $line['discount'] ?? null,
                                'tax' => $line['tax'] ?? null,
                            ])
                            @if(!empty($line['sku']))
                                <br><span class="code" dir="ltr" style="font-size: 8.5pt; color: #64748b;">{{ $line['sku'] }}</span>
                            @endif
                        </td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['quantity']) }}
                            @if(!empty($line['unit_name']))
                                <span dir="auto" style="font-size: 8.5pt; color: #475467;">{{ $line['unit_name'] }}</span>
                            @endif
                        </td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['unit_price']) }}
                        </td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['total']) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if($printControls ?? false)
            </div>
        @endif

        {{-- Totals Table --}}
        <table class="totals-table">
            <tbody>
                @if(isset($data->document['subtotal']))
                    <tr>
                        <td style="width: 60%;">{{ $transDoc('subtotal') }}</td>
                        <td class="number" dir="ltr" style="width: 40%;">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data->document['subtotal']) }} {{ $data->document['currency_code'] }}
                        </td>
                    </tr>
                @endif
                @if(! \App\Domain\Sales\Formatters\SalesMoneyFormatter::isZero($data->document['discount_total'] ?? null))
                    <tr>
                        <td>{{ $transDoc('discount') }}</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data->document['discount_total']) }} {{ $data->document['currency_code'] }}
                        </td>
                    </tr>
                @endif
                @if(! \App\Domain\Sales\Formatters\SalesMoneyFormatter::isZero($data->document['tax_total'] ?? null))
                    <tr>
                        <td>{{ $transDoc('tax') }}</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data->document['tax_total']) }} {{ $data->document['currency_code'] }}
                        </td>
                    </tr>
                @endif
                @if(isset($data->document['grand_total']))
                    <tr class="grand-total-row">
                        <td><strong>{{ $transDoc('grand_total') }}</strong></td>
                        <td class="number" dir="ltr">
                            <strong>
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data->document['grand_total']) }} {{ $data->document['currency_code'] }}
                            </strong>
                        </td>
                    </tr>
                @endif
                @if(!empty($data->document['amount_base']) && !empty($data->document['base_currency_code']) && $data->document['base_currency_code'] !== ($data->document['currency_code'] ?? null))
                    <tr class="base-amount-row">
                        <td>{{ $transDoc('amount_in_base_currency') }} ({{ $data->document['base_currency_code'] }})</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($data->document['amount_base'], $data->document['base_currency_code']) }} {{ $data->document['base_currency_code'] }}
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>
    @endif

    {{-- Terms, Notes & Footer Container --}}
    @if(!empty($data->document['terms']) || !empty($data->document['notes']) || (!empty($qrDataUri) && $showQr) || !empty($data->presentation['footer']))
        <div class="terms-container">
            @if(!empty($data->document['terms']))
                <div class="terms-block">
                    <strong>{{ $transDoc('terms') }}</strong>
                    <p dir="auto">{!! nl2br(e($data->document['terms'])) !!}</p>
                </div>
            @endif

            @if(!empty($data->document['notes']))
                <div class="notes-block">
                    <strong>{{ $transDoc('notes') }}</strong>
                    <p dir="auto">{!! nl2br(e($data->document['notes'])) !!}</p>
                </div>
            @endif

            @if(!empty($qrDataUri) && $showQr)
                <table class="footer-qr-table">
                    <tr>
                        <td style="text-align: {{ $data->locale === 'ar' ? 'right' : 'left' }};">
                            <img src="{{ $qrDataUri }}" alt="QR" width="85" height="85">
                        </td>
                    </tr>
                </table>
            @endif

            @if(!empty($data->presentation['footer']))
                <div class="decorative-footer">
                    <p dir="auto">{!! nl2br(e($data->presentation['footer'])) !!}</p>
                </div>
            @endif
        </div>
    @endif
</body>
</html>
