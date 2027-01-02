@props(['total', 'currency', 'currencyScale' => 2, 'valid' => true, 'canConfirm' => false, 'confirmLabel' => null, 'confirmDescription' => null, 'reviewFirst' => false, 'integrated' => false, 'emptyLabel' => null])
<div data-mobile-actions @class([
    'mobile-document-actions inset-x-0 z-30 border-t border-border-control bg-surface px-3 py-2',
    'md:hidden' => !$integrated,
    'lg:static lg:px-0 lg:pb-0' => $integrated,
])>
    <div class="mx-auto flex max-w-lg flex-wrap items-center justify-between gap-2">
        <div data-mobile-total @class(['min-w-20 flex-1' , 'lg:hidden' => $integrated])>
            <span class="block text-xs text-text-secondary">{{ __('mobile.grand_total') }}</span>
            <x-sales-preview>
                @if ($valid)
                    <bdi data-document-total class="block wrap-anywhere tabular-nums text-xl font-bold text-text-primary" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($total) }} {{ $currency }}</bdi>
                @elseif ($emptyLabel)
                    <span class="text-sm font-semibold">{{ $emptyLabel }}</span>
                @else
                    <span role="status" title="{{ __('camera.totals_unavailable') }}" class="text-xs text-text-secondary">{{ __('mobile.total_unavailable_short') }}</span>
                @endif
            </x-sales-preview>
        </div>
        <div @class(['flex max-w-full flex-wrap gap-2 wrap-anywhere', 'lg:w-full lg:[&_button]:flex-1' => $integrated])>
            <button type="button" @class(['min-h-11 lg:min-h-9.5 rounded-control border px-2 text-sm font-semibold focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-50', 'border-border-control bg-surface text-text-primary hover:bg-canvas' => $canConfirm, 'border-primary bg-primary text-white hover:bg-primary-hover' => ! $canConfirm])
                    data-row-mutation-action @click="handleSaveDraft()" :disabled="saving || operationBlocked" wire:loading.attr="disabled">{{ __('mobile.save_draft') }}</button>
            @if ($canConfirm)
                <button type="button" class="min-h-11 lg:min-h-9.5 rounded-control bg-primary px-2 text-sm font-semibold text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-50"
                        @if ($confirmDescription) aria-describedby="{{ $confirmDescription }}" @endif
                        data-row-mutation-action data-mobile-confirm @click="if (!saving && !window.isDocumentBlocked($wire) && ![...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) { saving = true; window.enqueueDocumentOperation($wire, 'saveAndConfirm', {{ $reviewFirst ? '[true]' : '[]' }}).catch(() => { operationFailed = true; }).finally(() => saving = false); }" :disabled="saving || operationBlocked" wire:loading.attr="disabled">{{ $reviewFirst ? __('commands.preview_title') : $confirmLabel }}</button>
            @endif
        </div>
    </div>
</div>
