<div class="space-y-4">
    @include('livewire.partials.return-detail-header', [
        'sales' => false, 'showingVoid' => false,
        'publicId' => $document['public_id'], 'number' => $document['return_number'], 'status' => $document['status'],
        'date' => $document['return_date'], 'currency' => $document['currency_code'], 'total' => $document['grand_total_currency'] ?? null,
        'name' => $document['vendor_name'], 'partyHref' => null,
        'sourceNumber' => $document['purchase_number'],
        'sourceHref' => $document['purchase_public_id'] ? route('purchases.show', $document['purchase_public_id']) : null,
        'voidReason' => $document['void_reason'] ?? null, 'voidDate' => $document['void_business_date'] ?? null,
    ])

    <section class="divide-y divide-border rounded-card border border-border bg-surface">
        @foreach($document['lines'] as $line)
            <article class="space-y-3 p-4 wrap-anywhere" wire:key="detail-line-{{ $line['public_id'] }}">
                <div class="flex flex-wrap justify-between gap-2">
                    <h2 class="font-bold"><bdi>{{ $line['item_description'] }}</bdi></h2>
                    <span class="text-sm text-text-secondary">{{ __('return_workflow.source_line') }} <bdi dir="ltr" class="tabular-nums">{{ $sourceLines[$line['public_id']] ?? '—' }}</bdi></span>
                    <bdi dir="ltr" class="text-sm tabular-nums text-text-secondary">{{ $line['product_sku'] }}</bdi>
                </div>
                <dl class="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                    <div>
                        <dt class="text-xs text-text-secondary">{{ __('purchasing.returned_quantity') }}</dt>
                        <dd><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['quantity']) }}</bdi> {{ $line['unit_name'] }}</dd>
                    </div>
                    @if($withCost)
                        <div>
                            <dt class="text-xs text-text-secondary">{{ __('purchasing.unit_cost') }}</dt>
                            <dd><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['unit_cost'], $document['currency_code']) }}</bdi></dd>
                        </div>
                        <div>
                            <dt class="text-xs text-text-secondary">{{ __('purchasing.line_discount') }}</dt>
                            <dd><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['line_discount'], $document['currency_code'], $document['currency_minor_units']) }}</bdi></dd>
                        </div>
                        <div>
                            <dt class="text-xs text-text-secondary">{{ __('purchasing.line_tax') }}</dt>
                            <dd><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['line_tax'], $document['currency_code'], $document['currency_minor_units']) }}</bdi></dd>
                        </div>
                        <div>
                            <dt class="text-xs text-text-secondary">{{ __('purchasing.line_total') }}</dt>
                            <dd><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line['line_total'], $document['currency_code'], $document['currency_minor_units']) }}</bdi></dd>
                        </div>
                    @endif
                </dl>
                @if(count($line['allocations']))
                    <h3 class="text-xs font-bold text-text-secondary">{{ __('purchasing.return_allocations') }}</h3>
                    @foreach($line['allocations'] as $lot)
                        <div class="grid grid-cols-3 gap-2 text-xs bg-surface-soft p-3 rounded-control">
                            <span><bdi dir="ltr" class="tabular-nums">{{ $lot['lot_number'] ?? '—' }}</bdi></span>
                            <span><bdi dir="ltr" class="tabular-nums">{{ $lot['expiry_date'] ?? __('purchasing.unknown_expiry') }}</bdi></span>
                            <span><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($lot['quantity']) }}</bdi> {{ $line['unit_name'] }}</span>
                        </div>
                    @endforeach
                @endif
            </article>
        @endforeach
    </section>

    @if($withCost)
        <section class="bg-surface border border-border rounded-card p-4 grid grid-cols-2 md:grid-cols-3 gap-4 wrap-anywhere">
            <div>
                <span class="text-xs text-text-secondary">{{ __('purchasing.subtotal') }}</span>
                <p class="font-bold mt-1"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($document['subtotal_currency'], $document['currency_code'], $document['currency_minor_units']) }} {{ $document['currency_code'] }}</bdi></p>
            </div>
            <div>
                <span class="text-xs text-text-secondary">{{ __('purchasing.discount') }}</span>
                <p class="font-bold mt-1"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($document['discount_total_currency'], $document['currency_code'], $document['currency_minor_units']) }} {{ $document['currency_code'] }}</bdi></p>
            </div>
            <div>
                <span class="text-xs text-text-secondary">{{ __('purchasing.tax') }}</span>
                <p class="font-bold mt-1"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($document['tax_total_currency'], $document['currency_code'], $document['currency_minor_units']) }} {{ $document['currency_code'] }}</bdi></p>
            </div>
        </section>
    @endif

    @if(!empty($document['reason']))
        <section class="bg-surface border border-border rounded-card p-4">
            <h2 class="font-bold text-sm">{{ __('purchasing.return_reason') }}</h2>
            <p class="text-sm mt-2 whitespace-pre-wrap wrap-anywhere">{{ $document['reason'] }}</p>
        </section>
    @endif

    @if(!empty($document['notes']))
        <section class="bg-surface border border-border rounded-card p-4">
            <h2 class="font-bold text-sm">{{ __('purchasing.notes') }}</h2>
            <p class="text-sm mt-2 whitespace-pre-wrap wrap-anywhere">{{ $document['notes'] }}</p>
        </section>
    @endif
</div>
