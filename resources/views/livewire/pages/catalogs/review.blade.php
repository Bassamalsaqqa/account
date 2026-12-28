<x-dialog-shell :title="__('catalog_workflow.review')" title-id="catalog-preview-title" max-width="max-w-3xl"
                close-action="$set('showPreviewModal', false)" save-target="publish">
    <x-form-attention />
    <p x-ref="firstInput" tabindex="-1" class="text-sm text-text-secondary">{{ __('catalog_workflow.review_help') }}</p>
    <div class="space-y-1 wrap-anywhere">
        @foreach(['ar', 'en'] as $lang)
            @if(filled($previewPayload['name_'.$lang]) || filled($previewPayload['description_'.$lang]) || filled($previewPayload['company']['name_'.$lang]))
                <div lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
                    <h4 class="font-bold">{{ $previewPayload['name_'.$lang] }}</h4>
                    <p class="text-sm">{{ $previewPayload['company']['name_'.$lang] }}</p>
                    <p class="text-sm text-text-secondary">{{ $previewPayload['description_'.$lang] }}</p>
                </div>
            @endif
        @endforeach
        <div class="flex flex-wrap gap-x-4 text-sm">
            <bdi dir="ltr" class="tabular-nums">{{ $previewPayload['company']['phone'] }}</bdi>
            <bdi dir="ltr">{{ $previewPayload['company']['email'] }}</bdi>
        </div>
        @if(isset($previewPayload['currency_code']))
            <p class="font-semibold"><bdi dir="ltr">{{ $previewPayload['currency_code'] }}</bdi> · <bdi>{{ $previewPayload['tax_basis'] }}</bdi></p>
        @endif
    </div>
    <ol class="divide-y divide-border border-y border-border">
        @foreach($previewPayload['items'] as $i => $row)
            <li class="flex flex-wrap items-start gap-3 py-3 wrap-anywhere">
                @if($previewImages[$i] ?? null)
                    <img src="{{ $previewImages[$i] }}" alt="" loading="lazy" class="size-16 rounded-control border border-border object-contain">
                @elseif(isset($row['media']))
                    <span class="text-sm text-warning">{{ __('catalog_workflow.image_unavailable') }}</span>
                @endif
                <div class="min-w-0 flex-1 basis-44">
                    @foreach(['ar', 'en'] as $lang)
                        @if(filled($row['name_'.$lang]) || filled($row['unit_'.$lang]) || filled($row['description_'.$lang] ?? null))
                            <div lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
                                <strong>{{ $row['name_'.$lang] ?: $row['name_ar'] }}</strong> · {{ $row['unit_'.$lang] ?: $row['unit_ar'] }}
                                @if(filled($row['description_'.$lang] ?? null))
                                    <p class="text-sm text-text-secondary">{{ $row['description_'.$lang] }}</p>
                                @endif
                            </div>
                        @endif
                    @endforeach
                    @isset($row['sku'])
                        <bdi dir="ltr" class="font-mono text-sm text-text-secondary tabular-nums">{{ $row['sku'] }}</bdi>
                    @endisset
                </div>
                @if(isset($previewPayload['currency_code']))
                    @if($row['price'] === null)
                        <span class="text-sm font-semibold">{{ __('catalogs.price_on_request') }}</span>
                    @else
                        <bdi dir="ltr" class="font-mono font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($row['price']) }} {{ $previewPayload['currency_code'] }}</bdi>
                    @endif
                @endif
            </li>
        @endforeach
    </ol>
    @if($previewImages)
        <p class="text-sm text-text-secondary">{{ __('catalog_workflow.review_photos') }} {{ __('catalog_workflow.photos') }}</p>
    @endif
    @if(isset($previewPayload['currency_code']))
        <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm font-semibold">
            <x-checkbox id="catalog-price-ack" wire:model.live="priceAcknowledged" />
            {{ __('catalog_workflow.price_check') }}
        </label>
    @endif
    <div class="flex flex-wrap justify-end gap-2">
        <x-secondary-button wire:click="$set('showPreviewModal', false)" wire:loading.attr="disabled">{{ __('catalog_workflow.back_edit') }}</x-secondary-button>
        <x-primary-button type="button" wire:click="publish" wire:loading.attr="disabled" :disabled="isset($previewPayload['currency_code']) && ! $priceAcknowledged">
            <span wire:loading.remove wire:target="publish">{{ __('catalogs.publish') }}</span>
            <span wire:loading wire:target="publish">{{ __('catalogs.saving') }}</span>
        </x-primary-button>
    </div>
</x-dialog-shell>
