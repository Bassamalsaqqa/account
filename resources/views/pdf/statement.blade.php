@php
    $prefix = $vendorStatement ? 'purchasing_documents.' : 'documents.';
@endphp
@forelse($statement['currencies'] as $currency => $group)
    <h3><span dir="ltr">{{ $currency }}</span></h3>
    @if(isset($group['opening_balance']))
        <p><strong>{{ __($prefix.'opening_balance') }}</strong> <span class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($group['opening_balance']) }} {{ $currency }}</span></p>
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
                <tr>
                    <td class="date" dir="ltr">{{ $entry['date'] }}</td>
                    <td>
                        {{ \App\Services\Sales\StatementPresentation::entryLabel($entry, $vendorStatement) }}
                        <br><span class="code" dir="ltr">{{ $entry['number'] }}</span>
                        @if(filled($entry['reference'] ?? null) && $entry['reference'] !== $entry['number'])
                            <br>{{ __($prefix.'reference') }} <span class="code" dir="ltr">{{ $entry['reference'] }}</span>
                        @endif
                    </td>
                    @foreach(['debit', 'credit', 'balance'] as $column)
                        <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($entry[$column]) }}</td>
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
                        <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($group[$field]) }} {{ $currency }}</td>
                    </tr>
                @endif
            @endforeach
            <tr class="grand-total-row">
                <td>{{ __($prefix.'closing_balance') }}<br>{{ \App\Services\Sales\StatementPresentation::balanceLabel($group['closing_balance'], $vendorStatement) }}</td>
                <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($group['closing_balance']) }} {{ $currency }}</td>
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
                            <td class="number" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($group['aging'][$bucket]) }} {{ $currency }}</td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif
@empty
    <p>{{ __('sales.no_transactions') }}</p>
@endforelse
