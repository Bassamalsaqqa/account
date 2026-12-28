@php
    $prefix = $vendorStatement ? 'purchasing_documents.' : 'documents.';
    $vendorTypes = [
        'purchase' => 'purchasing_documents.purchase',
        'purchase_return' => 'purchasing_documents.purchase_return',
        'vendor_payment' => 'purchasing_documents.vendor_payment',
        'payment_reversal' => 'purchasing.vendor_payment_reversal',
        'reversal' => 'accounting.reversal',
        'opening_balance' => 'accounting.opening_balance',
        'currency_allocation' => 'documents.currency_allocation',
    ];
@endphp
@forelse($statement['currencies'] as $currency => $group)
    <h3><span dir="ltr">{{ $currency }}</span></h3>
    @if(isset($group['opening_balance']))
        <p><strong>{{ __($prefix.'opening_balance') }}</strong> <span class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($group['opening_balance'], $currency) }} {{ $currency }}</span></p>
    @endif
    @if($printControls ?? false)
        <div class="preview-table" role="region" tabindex="0" aria-label="{{ __($prefix.$statementType).' '.$currency }}">
    @endif
    <table class="data-table">
        <thead>
            <tr>
                <th scope="col" style="width: 17%;">{{ __($prefix.'date') }}</th>
                <th scope="col" style="width: 29%;">{{ __('sales.document_type') }} / {{ __($prefix.'number') }}</th>
                <th scope="col" style="width: 17%;" class="number">{{ __($prefix.'debit') }}</th>
                <th scope="col" style="width: 17%;" class="number">{{ __($prefix.'credit') }}</th>
                <th scope="col" style="width: 20%;" class="number">{{ __($prefix.'running_balance') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($group['entries'] as $entry)
                @php
                    // The queries generate descriptions in the party's language. Localize the type
                    // in the requested document language and keep both stored identifiers intact.
                    $entryType = $entry['type'] ?? '';
                    $entryLabel = $vendorStatement ? ($vendorTypes[$entryType] ?? null) : 'sales.statement_type_'.$entryType;
                @endphp
                <tr>
                    <td class="date" dir="ltr">{{ $entry['date'] }}</td>
                    <td>
                        {{ $entryLabel && \Illuminate\Support\Facades\Lang::has($entryLabel) ? __($entryLabel) : ($entry['description'] ?? '') }}
                        <br><span class="code" dir="ltr">{{ $entry['number'] }}</span>
                        @if(filled($entry['reference'] ?? null) && $entry['reference'] !== $entry['number'])
                            <br>{{ __($prefix.'reference') }} <span class="code" dir="ltr">{{ $entry['reference'] }}</span>
                        @endif
                    </td>
                    @foreach(['debit', 'credit', 'balance'] as $column)
                        <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($entry[$column], $currency) }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="5">{{ __('sales.no_transactions') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @if($printControls ?? false)
        </div>
    @endif
    <table class="totals-table">
        <tbody>
            @foreach(['total_debits', 'total_credits'] as $field)
                @if(isset($group[$field]))
                    <tr>
                        <td>{{ __('purchasing_documents.'.$field) }}</td>
                        <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($group[$field], $currency) }} {{ $currency }}</td>
                    </tr>
                @endif
            @endforeach
            <tr class="grand-total-row">
                <td>{{ __($prefix.'closing_balance') }}<br>{{ \App\Services\Sales\StatementPresentation::balanceLabel($group['closing_balance'], $vendorStatement) }}</td>
                <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($group['closing_balance'], $currency) }} {{ $currency }}</td>
            </tr>
        </tbody>
    </table>
    @if(!empty($group['aging']))
        <h4>{{ __($prefix.'aging') }}</h4>
        <table class="data-table">
            <tbody>
                @foreach($vendorStatement ? array_keys($group['aging']) : array_keys(\App\Services\Sales\StatementPresentation::CUSTOMER_AGING) as $bucket)
                    @if(isset($group['aging'][$bucket]))
                        <tr>
                            <td style="width: 60%;">{{ $vendorStatement ? __('purchasing_documents.'.$bucket) : __('sales.'.\App\Services\Sales\StatementPresentation::CUSTOMER_AGING[$bucket]) }}</td>
                            <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($group['aging'][$bucket], $currency) }} {{ $currency }}</td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif
@empty
    <p>{{ __('sales.no_transactions') }}</p>
@endforelse
