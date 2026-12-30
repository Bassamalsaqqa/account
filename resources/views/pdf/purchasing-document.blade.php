<!DOCTYPE html>
<html lang="{{ $data['locale'] }}" dir="{{ $data['locale'] === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('purchasing_documents.' . ($data['type'] ?? 'purchase')) }} {{ $data['document']['number'] ?? '' }}</title>
    <style>
        @include('pdf.document-styles', ['accentColor' => '#1e3a8a'])
    </style>
    @includeWhen($printControls ?? false, 'pdf.preview-table-styles')
</head>
<body>
    @includeWhen($printControls ?? false, 'pdf.preview-controls')
    @php
        $status = $data['document']['status'] ?? null;
        $withCost = (bool) ($data['with_cost'] ?? false);
        $type = $data['type'] ?? 'purchase';
    @endphp

    {{-- Header: Company & Document Metadata --}}
    <table class="header-table">
        <tr>
            <td style="width: 55%;">
                @if(!empty($data['presentation']['logo']))
                    <div><img src="{{ $data['presentation']['logo'] }}" alt="Logo" class="company-logo"></div>
                @endif
                <h1>{{ $data['company']['name'] ?? '' }}</h1>
                @if(!empty($data['company']['business_name']))
                    <p>{{ $data['company']['business_name'] }}</p>
                @endif
                @if(!empty($data['company']['address']))
                    <p>{{ $data['company']['address'] }}</p>
                @endif
                <p>
                    @if(!empty($data['company']['phone']))<span dir="ltr">{{ $data['company']['phone'] }}</span>@endif
                    @if(!empty($data['company']['email'])) <span dir="ltr">{{ $data['company']['email'] }}</span>@endif
                </p>
                @if(!empty($data['company']['tax_number']))
                    <p>{{ __('purchasing_documents.tax_number') }}: <span class="code" dir="ltr">{{ $data['company']['tax_number'] }}</span></p>
                @endif
                @if(!empty($data['company']['registration_number']))
                    <p>{{ __('purchasing_documents.registration_number') }}: <span class="code" dir="ltr">{{ $data['company']['registration_number'] }}</span></p>
                @endif
            </td>
            <td style="width: 45%; text-align: {{ $data['locale'] === 'ar' ? 'left' : 'right' }};">
                <h2>{{ __('purchasing_documents.' . $type) }} <span class="code" dir="ltr">{{ $data['document']['number'] ?? '' }}</span></h2>

                {{-- Truthful quantity-only badge if costs/monetary projections are restricted --}}
                @if(! $withCost)
                    <div><span class="status-badge status-quantity-only">{{ __('purchasing_documents.quantity_only_badge') }}</span></div>
                @endif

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
                            'draft' => __('purchasing_documents.status_draft'),
                            'posted' => __('purchasing_documents.status_posted'),
                            'void', 'voided' => __('purchasing_documents.status_void'),
                            'reversed' => __('purchasing_documents.status_reversed'),
                            default => $status,
                        };
                    @endphp
                    <div><span class="status-badge {{ $statusClass }}">{{ $statusText }}</span></div>
                @endif

                @if(!empty($data['document']['issue_date']))
                    <p>{{ __('purchasing_documents.date') }}: <span class="date" dir="ltr">{{ $data['document']['issue_date'] }}</span></p>
                @endif
                @if(!empty($data['document']['due_date']))
                    <p>{{ __('purchasing_documents.due_date') }}: <span class="date" dir="ltr">{{ $data['document']['due_date'] }}</span></p>
                @endif
                @if(!empty($data['document']['posted_at']))
                    <p>{{ __('purchasing_documents.posted_at') }}: <span class="date" dir="ltr">{{ $data['document']['posted_at'] }}</span></p>
                @endif
                @if($data['statement'] !== null && empty($data['document']['from_date']))
                    <p>{{ __('financial_documents.from_start') }}</p>
                @endif
                @if(!empty($data['document']['from_date']))
                    <p>{{ __('purchasing_documents.from_date') }}: <span class="date" dir="ltr">{{ $data['document']['from_date'] }}</span></p>
                @endif
                @if(!empty($data['document']['to_date']))
                    <p>{{ __('purchasing_documents.to_date') }}: <span class="date" dir="ltr">{{ $data['document']['to_date'] }}</span></p>
                @endif
                @if(!empty($data['document']['vendor_invoice_number']))
                    <p>{{ __('purchasing_documents.vendor_invoice_number') }}: <span class="code" dir="ltr">{{ $data['document']['vendor_invoice_number'] }}</span></p>
                @endif
                @if(!empty($data['document']['original_reference']))
                    <p>{{ __('purchasing_documents.original_reference') }}: <span class="code" dir="ltr">{{ $data['document']['original_reference'] }}</span></p>
                @endif
                @if(!empty($data['document']['reference']))
                    <p>{{ __('purchasing_documents.reference') }}: <span class="code" dir="ltr">{{ $data['document']['reference'] }}</span></p>
                @endif
                @if(!empty($data['document']['warehouse_name']))
                    <p>{{ __('purchasing_documents.warehouse') }}: {{ $data['document']['warehouse_name'] }}</p>
                @endif
                @if(!empty($data['document']['payment_method']))
                    <p>{{ __('purchasing_documents.payment_method') }}: {{ __('purchasing_documents.method_' . $data['document']['payment_method']) }}</p>
                @endif
                @if(!empty($data['document']['check_number']))
                    <p>{{ __('purchasing_documents.check_number') }}: <span class="code" dir="ltr">{{ $data['document']['check_number'] }}</span></p>
                @endif
                @if(!empty($data['document']['money_account']))
                    <p>{{ __('purchasing_documents.money_account') }}: {{ $data['document']['money_account'] }}</p>
                @endif

                @if($withCost && !empty($data['document']['currency_code']))
                    <p>{{ __('purchasing_documents.currency') }}: <span dir="ltr">{{ $data['document']['currency_code'] }}</span></p>
                @endif
                @if($withCost && !empty($data['document']['base_currency_code']) && $data['document']['base_currency_code'] !== ($data['document']['currency_code'] ?? null))
                    <p>{{ __('purchasing_documents.base_currency') }}: <span dir="ltr">{{ $data['document']['base_currency_code'] }}</span>
                    @if(!empty($data['document']['exchange_rate']))
                        | {{ __('purchasing_documents.exchange_rate') }}: <span dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($data['document']['exchange_rate']) }}</span>
                    @endif
                    </p>
                @endif
            </td>
        </tr>
    </table>

    {{-- Party / Vendor Identity Box --}}
    <div class="identity-box">
        <strong>{{ $data['vendor']['name'] ?? '' }}</strong>
        @if(!empty($data['vendor']['business_name']))
            <p>{{ $data['vendor']['business_name'] }}</p>
        @endif
        @if(!empty($data['vendor']['address']))
            <p>{{ $data['vendor']['address'] }}</p>
        @endif
        <p>
            @if(!empty($data['vendor']['phone']))<span dir="ltr">{{ $data['vendor']['phone'] }}</span>@endif
            @if(!empty($data['vendor']['email'])) <span dir="ltr">{{ $data['vendor']['email'] }}</span>@endif
        </p>
        @if(!empty($data['vendor']['tax_number']))
            <p>{{ __('purchasing_documents.tax_number') }}: <span class="code" dir="ltr">{{ $data['vendor']['tax_number'] }}</span></p>
        @endif
        @if(!empty($data['vendor']['registration_number']))
            <p>{{ __('purchasing_documents.registration_number') }}: <span class="code" dir="ltr">{{ $data['vendor']['registration_number'] }}</span></p>
        @endif
    </div>

    {{-- Content Section: Statement vs Payment vs Commercial Document --}}
    @if($data['statement'] !== null)
        @include('pdf.statement', ['statement' => $data['statement'], 'statementType' => $type, 'vendorStatement' => true])
    @elseif($type === 'vendor_payment')
        {{-- Vendor Payment Mode --}}
        @if($printControls ?? false)
            <div class="preview-table" role="region" tabindex="0" aria-label="{{ __('purchasing_documents.' . $type) }}">
        @endif
        <table class="data-table receipt-lines">
            <thead>
                <tr>
                    <th style="width: 35%;">{{ __('purchasing_documents.invoice') }}</th>
                    <th style="width: 20%;" class="number">{{ __('purchasing_documents.purchase_principal') }}</th>
                    <th style="width: 22%;" class="number">{{ __('purchasing_documents.payment_applied') }}</th>
                    <th style="width: 23%;" class="number">{{ __('purchasing_documents.settlement_base_value') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($data['lines'] as $line)
                    @php
                        $principalCurr = $line['currency_code'] ?? ($data['document']['currency_code'] ?? '');
                        $paymentCurr = $line['payment_currency_code'] ?? ($data['document']['currency_code'] ?? '');
                        $baseCurr = $line['base_currency_code'] ?? ($data['document']['base_currency_code'] ?? '');
                    @endphp
                    <tr>
                        <td><strong dir="ltr">{{ $line['item_description'] }}</strong></td>
                        <td class="number" dir="ltr" data-label="{{ __('purchasing_documents.purchase_principal') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['allocated_amount']) }} {{ $principalCurr }}</td>
                        <td class="number" dir="ltr" data-label="{{ __('purchasing_documents.payment_applied') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['payment_currency_amount']) }} {{ $paymentCurr }}</td>
                        <td class="number" dir="ltr" data-label="{{ __('purchasing_documents.settlement_base_value') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['settlement_base_value']) }} {{ $baseCurr }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" style="text-align: center;">{{ __('financial_documents.no_allocations') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        @if($printControls ?? false)
            </div>
        @endif

        {{-- Totals for Payment --}}
        <table class="totals-table">
            <tbody>
                <tr class="grand-total-row">
                    <td style="width: 60%;"><strong>{{ __('purchasing_documents.payment_amount') }}</strong></td>
                    <td class="number" style="width: 40%;" dir="ltr">
                        <strong>{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['amount'] ?? '') }} {{ $data['document']['currency_code'] ?? '' }}</strong>
                    </td>
                </tr>
                @if(!empty($data['document']['amount_base']) && !empty($data['document']['base_currency_code']) && $data['document']['base_currency_code'] !== ($data['document']['currency_code'] ?? null))
                    <tr class="base-amount-row">
                        <td>{{ __('purchasing_documents.amount_in_base_currency') }} ({{ $data['document']['base_currency_code'] }})</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($data['document']['amount_base']) }} {{ $data['document']['base_currency_code'] }}
                        </td>
                    </tr>
                @endif
                @if(!empty($data['document']['unallocated_amount']) && $data['document']['unallocated_amount'] !== '0' && $data['document']['unallocated_amount'] !== '0.00' && $data['document']['unallocated_amount'] !== '0.000000')
                    <tr>
                        <td>{{ __('purchasing_documents.unallocated_amount') }}</td>
                        <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['unallocated_amount']) }} {{ $data['document']['currency_code'] ?? '' }}</td>
                    </tr>
                @endif
            </tbody>
        </table>

        {{-- Distinct Later Applications Appendix --}}
        @if(!empty($data['applications']))
            <div class="later-applications-section">
                <h4>{{ __('purchasing_documents.later_applications_appendix') }}</h4>
                @if($printControls ?? false)
                    <div class="preview-table" role="region" tabindex="0" aria-label="{{ __('purchasing_documents.later_applications_appendix') }}">
                @endif
                <table class="data-table receipt-lines" style="margin: 4px 0;">
                    <thead>
                        <tr>
                            <th style="width: 25%;">{{ __('purchasing_documents.invoice') }}</th>
                            <th style="width: 20%;">{{ __('purchasing_documents.application_date') }}</th>
                            <th style="width: 15%;">{{ __('purchasing.status') }}</th>
                            <th style="width: 20%;" class="number">{{ __('purchasing_documents.payment_applied') }}</th>
                            <th style="width: 20%;" class="number">{{ __('purchasing_documents.settlement_base_value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($data['applications'] as $app)
                            @php
                                $appPayCurr = $app['payment_currency_code'] ?? ($data['document']['currency_code'] ?? '');
                                $appBaseCurr = $app['base_currency_code'] ?? ($data['document']['base_currency_code'] ?? '');
                            @endphp
                            <tr>
                                <td class="code" dir="ltr">{{ $app['item_description'] }}</td>
                                <td class="date" dir="ltr">{{ $app['application_date'] }}</td>
                                <td>
                                    {{ isset($app['status']) ? __('purchasing_documents.status_'.$app['status']) : '—' }}
                                    @if(!empty($app['reversed_at']))
                                        <br><span dir="ltr" style="font-size: 8.5pt; color: #b42318;">{{ $app['reversed_at'] }}</span>
                                    @endif
                                </td>
                                <td class="number" dir="ltr" data-label="{{ __('purchasing_documents.payment_applied') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($app['payment_currency_amount']) }} {{ $appPayCurr }}</td>
                                <td class="number" dir="ltr" data-label="{{ __('purchasing_documents.settlement_base_value') }}">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($app['settlement_base_value']) }} {{ $appBaseCurr }}</td>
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
        {{-- Commercial Document: Purchase Bill or Purchase Return --}}
        @if($printControls ?? false)
            <div class="preview-table" role="region" tabindex="0" aria-label="{{ __('purchasing_documents.' . $type) }}">
        @endif
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 5%;">{{ __('purchasing_documents.line_number') }}</th>
                    <th style="width: {{ $withCost ? '31%' : '60%' }};">{{ __('purchasing_documents.product') }}</th>
                    <th style="width: {{ $withCost ? '15%' : '20%' }};">{{ __('purchasing_documents.sku') }}</th>
                    <th style="width: 15%;" class="number">{{ __('purchasing_documents.quantity') }}</th>
                    @if($withCost)
                        <th style="width: 10%;" class="number">{{ __('purchasing_documents.unit_cost') }}</th>
                        <th style="width: 12%;" class="number">
                            {{ ($data['document']['discount_scope'] ?? null) === 'document' && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($data['document']['discount_total'] ?? null)
                                ? __('documents.discount_share') : __('purchasing_documents.discount') }}
                        </th>
                        <th style="width: 12%;" class="number">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($data['document']['discount_total'] ?? null) ? __('documents.after_discount') : __('purchasing_documents.total') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($data['lines'] as $line)
                    <tr>
                        <td dir="ltr">{{ $line['line_number'] ?? $loop->iteration }}</td>
                        <td>
                            <strong dir="auto">{!! nl2br(e($line['item_description'])) !!}</strong>
                            @if($withCost)
                                @include('partials.line-adjustments', ['discount' => null, 'tax' => $line['tax'] ?? null])
                            @endif
                            @if(!empty($line['lots']))
                                <ul class="lots-list">
                                    @foreach($line['lots'] as $lot)
                                        <li>
                                            {{ __('purchasing_documents.lot_number') }}: <span class="code" dir="ltr">{{ $lot['lot_number'] }}</span>
                                            @if(!empty($lot['expiry_date'])) | {{ __('purchasing_documents.expiry_date') }}: <span class="date" dir="ltr">{{ $lot['expiry_date'] }}</span>@endif
                                            | {{ __('purchasing_documents.quantity') }}: <span class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($lot['quantity']) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if(!empty($line['allocations']))
                                <ul class="lots-list">
                                    @foreach($line['allocations'] as $alloc)
                                        <li>
                                            {{ __('purchasing_documents.lot_number') }}: <span class="code" dir="ltr">{{ $alloc['lot_number'] }}</span>
                                            @if(!empty($alloc['expiry_date'])) | {{ __('purchasing_documents.expiry_date') }}: <span class="date" dir="ltr">{{ $alloc['expiry_date'] }}</span>@endif
                                            | {{ __('purchasing_documents.quantity') }}: <span class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($alloc['quantity']) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </td>
                        <td class="code" dir="ltr">{{ $line['sku'] }}</td>
                        <td class="number" dir="ltr">
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($line['quantity']) }}
                            @if(!empty($line['unit_name']))
                                <span dir="auto" style="font-size: 8.5pt; color: #475467;">{{ $line['unit_name'] }}</span>
                            @endif
                        </td>
                        @if($withCost)
                            <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['unit_cost']) }}</td>
                            <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['discount']) }}</td>
                            <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['total']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if($printControls ?? false)
            </div>
        @endif

        {{-- Totals Table (Only when with_cost is true) --}}
        @if($withCost)
            <table class="totals-table">
                <tbody>
                    @if(isset($data['document']['subtotal']))
                        <tr>
                            <td style="width: 60%;">{{ __('purchasing_documents.subtotal') }}</td>
                            <td class="number" style="width: 40%;" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['subtotal']) }} {{ $data['document']['currency_code'] ?? '' }}
                            </td>
                        </tr>
                    @endif
                    @if(isset($data['document']['discount_total']) && $data['document']['discount_total'] !== '0' && $data['document']['discount_total'] !== '0.00' && $data['document']['discount_total'] !== '0.000000')
                        <tr>
                            <td>{{ __('purchasing_documents.discount') }}</td>
                            <td class="number" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['discount_total']) }} {{ $data['document']['currency_code'] ?? '' }}
                            </td>
                        </tr>
                    @endif
                    @if(isset($data['document']['tax_total']) && $data['document']['tax_total'] !== '0' && $data['document']['tax_total'] !== '0.00' && $data['document']['tax_total'] !== '0.000000')
                        <tr>
                            <td>{{ __('purchasing_documents.tax') }}</td>
                            <td class="number" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['tax_total']) }} {{ $data['document']['currency_code'] ?? '' }}
                            </td>
                        </tr>
                    @endif
                    @if(isset($data['document']['grand_total']))
                        <tr class="grand-total-row">
                            <td><strong>{{ __('purchasing_documents.grand_total') }}</strong></td>
                            <td class="number" dir="ltr">
                                <strong>{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['grand_total']) }} {{ $data['document']['currency_code'] ?? '' }}</strong>
                            </td>
                        </tr>
                    @endif
                    @if(!empty($data['document']['amount_base']) && !empty($data['document']['base_currency_code']) && $data['document']['base_currency_code'] !== ($data['document']['currency_code'] ?? null))
                        <tr class="base-amount-row">
                            <td>{{ __('purchasing_documents.amount_in_base_currency') }} ({{ $data['document']['base_currency_code'] }})</td>
                            <td class="number" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($data['document']['amount_base']) }} {{ $data['document']['base_currency_code'] }}
                            </td>
                        </tr>
                    @endif
                    @if(!empty($data['document']['total_landed_cost_base']) && $data['document']['total_landed_cost_base'] !== '0' && $data['document']['total_landed_cost_base'] !== '0.00' && $data['document']['total_landed_cost_base'] !== '0.000000')
                        <tr class="base-amount-row">
                            <td>{{ __('purchasing_documents.total_landed_cost_base') }}</td>
                            <td class="number" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($data['document']['total_landed_cost_base']) }} {{ $data['document']['base_currency_code'] ?? '' }}
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>
        @endif
    @endif

    {{-- Notes, Terms, Reversal Reason, Footer --}}
    @if(!empty($data['document']['notes']) || !empty($data['document']['terms']) || !empty($data['document']['reason']) || !empty($data['document']['reversal_reason']) || !empty($data['presentation']['footer']))
        <div class="terms-container">
            @if(!empty($data['document']['reason']))
                <div class="notes-block">
                    <strong>{{ __('purchasing_documents.reason') }}</strong>
                    <p dir="auto">{!! nl2br(e($data['document']['reason'])) !!}</p>
                </div>
            @endif

            @if(!empty($data['document']['reversal_reason']))
                <div class="reversal-block">
                    <strong>{{ __('purchasing_documents.reversal_reason') }}</strong>
                    <p dir="auto">{!! nl2br(e($data['document']['reversal_reason'])) !!}</p>
                </div>
            @endif

            @if(!empty($data['document']['notes']))
                <div class="notes-block">
                    <strong>{{ __('purchasing_documents.notes') }}</strong>
                    <p dir="auto">{!! nl2br(e($data['document']['notes'])) !!}</p>
                </div>
            @endif

            @if(!empty($data['document']['terms']))
                <div class="terms-block">
                    <strong>{{ __('purchasing_documents.terms') }}</strong>
                    <p dir="auto">{!! nl2br(e($data['document']['terms'])) !!}</p>
                </div>
            @endif

            @if(!empty($data['presentation']['footer']))
                <div class="decorative-footer">
                    <p dir="auto">{!! nl2br(e($data['presentation']['footer'])) !!}</p>
                </div>
            @endif
        </div>
    @endif
</body>
</html>
