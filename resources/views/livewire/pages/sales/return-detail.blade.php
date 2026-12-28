<div class="space-y-4">
    @include('livewire.partials.return-detail-header', [
        'sales' => true, 'withCost' => true, 'showingVoid' => $showVoidModal, 'needsTransfer' => false,
        'publicId' => $return->public_id, 'number' => $return->return_number, 'status' => $return->status,
        'date' => $return->issue_date?->toDateString(), 'currency' => $return->currency_code, 'total' => $return->grand_total_currency,
        'name' => $return->customer?->displayName() ?: '—',
        'partyHref' => $return->customer && auth()->user()->can('customers.view') ? route('customers.show', $return->customer->public_id) : null,
        'sourceNumber' => $return->salesInvoice?->invoice_number,
        'sourceHref' => $return->salesInvoice && auth()->user()->can('sales.invoice.view') ? route('invoices.show', $return->salesInvoice->public_id) : null,
        'voidReason' => $return->void_reason, 'voidDate' => $return->voided_at?->toDateString(),
    ])

    <!-- Lines Table -->
    <div class="bg-surface rounded-card border border-border shadow-xs overflow-hidden">
        <div class="p-4 border-b border-border font-bold text-sm text-text-primary">
            {{ __('sales.return_details') }}
        </div>
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-start text-sm border-collapse">
                <thead>
                    <tr class="border-b border-border bg-surface-soft text-text-muted font-bold text-xs uppercase">
                        <th class="py-2.5 px-4 text-start">{{ __('return_workflow.source_line') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.product') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.returned_quantity') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.unit_price') }}</th>
                        <th class="py-2.5 px-4 text-start">{{ __('sales.tax') }}</th>
                        <th class="py-2.5 px-4 text-end">{{ __('sales.total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($return->lines as $line)
                        <tr wire:key="ret-detail-line-{{ $line->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/40">
                            <td class="td-secondary py-2.5 px-4 text-text-muted" data-label="{{ __('return_workflow.source_line') }}"><bdi dir="ltr" class="tabular-nums">{{ $line->invoiceLine?->line_number ?? '—' }}</bdi></td>
                            <x-sales-line-cells :line="$line" :currency="$return->currency_code" :sku="$line->product_sku" returned />
                            <td class="td-secondary py-2.5 px-4 font-mono" data-label="{{ __('sales.tax') }}" dir="ltr">
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->line_tax, $return->currency_code) }}
                            </td>
                            <td class="td-end py-2.5 px-4 font-mono font-bold text-end">
                                <div class="inline-flex items-center gap-2">
                                    <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->line_total, $return->currency_code) }}<span class="lg:hidden"> {{ $return->currency_code }}</span></bdi>
                                    <x-row-details-toggle labelled />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="p-6 bg-surface-soft/40 border-t border-border flex flex-col md:flex-row justify-between gap-6 text-xs">
            <div class="space-y-3 max-w-md">
                @if ($return->reason)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.return_reason') }}:</span>
                        <p class="text-text-secondary text-xs">{{ $return->reason }}</p>
                    </div>
                @endif
                @if ($return->notes)
                    <div>
                        <span class="font-bold text-text-primary block">{{ __('sales.notes') }}:</span>
                        <p class="text-text-secondary text-xs">{{ $return->notes }}</p>
                    </div>
                @endif
            </div>

            <div class="w-full md:w-64 space-y-2 wrap-anywhere">
                <div class="flex justify-between py-1 border-b border-border/50">
                    <span class="text-text-muted">{{ __('sales.subtotal') }}:</span>
                    <span class="font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($return->subtotal, $return->currency_code) }} {{ $return->currency_code }}</span>
                </div>
                <div class="flex justify-between py-1 border-b border-border/50">
                    <span class="text-text-muted">{{ __('sales.tax') }}:</span>
                    <span class="font-mono font-bold" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($return->tax_total, $return->currency_code) }} {{ $return->currency_code }}</span>
                </div>
                <div class="flex flex-wrap justify-between py-1">
                    <span class="text-text-secondary">{{ __('sales.discount') }}</span>
                    <bdi dir="ltr" class="font-mono font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($return->discount_total_currency, $return->currency_code) }} {{ $return->currency_code }}</bdi>
                </div>
            </div>
        </div>
    </div>

    <!-- Void Modal -->
    @if ($showVoidModal && $canVoid)
        <x-dialog-shell :title="__('return_workflow.void_action')" title-id="return-void-modal-title" close-action="$set('showVoidModal', false)" save-target="voidReturn" max-width="max-w-md">
            <div class="space-y-3 text-sm">
                <div>
                    <label for="return-void-reason" class="block font-bold text-text-primary mb-1">{{ __('sales.void_reason') }} <span class="text-danger">*</span></label>
                    <textarea id="return-void-reason"
                              wire:model="voidReason"
                              rows="3"
                              required
                              aria-invalid="{{ $errors->has('voidReason') ? 'true' : 'false' }}"
                              @if ($errors->has('voidReason')) aria-describedby="return-void-reason-error" @endif
                              class="w-full p-2.5 rounded-control border border-border-control text-base lg:text-sm"></textarea>
                    @error('voidReason') <span id="return-void-reason-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span> @enderror
                </div>
            </div>
            <x-slot:footer>
                <x-secondary-button type="button" wire:click="$set('showVoidModal', false)" wire:loading.attr="disabled">
                    {{ __('sales.cancel') }}
                </x-secondary-button>
                <x-danger-button type="button" wire:click="voidReturn" wire:loading.attr="disabled" wire:target="voidReturn">
                    {{ __('sales.void') }}
                </x-danger-button>
            </x-slot:footer>
        </x-dialog-shell>
    @endif

    @if ($canShare && auth()->user()->can('sales.return.view'))
        <livewire:financial-share-manager subject-type="sales_return" :subject-id="$return->id" :key="'financial-share-'.$return->public_id" />
    @endif
</div>
