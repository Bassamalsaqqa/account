@php
    $limit = \App\Services\Inventory\BarcodeLabelService::MAX_TOTAL_LABELS;
    $missing = count($selectedBarcodes) < count($quantities);
    $ready = ! $missing && $sheets !== null && $sheets > 0;
@endphp
<div class="min-w-0 space-y-4" x-data
     x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $nextTick(() => document.getElementById('search-input').focus({ preventScroll: true }))">
    <x-page-heading :title="__('labels.title')">
        <a href="{{ route('products.index') }}" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline">
            <x-icon name="arrow-right" class="size-5 ltr:rotate-180" /> {{ __('catalog_workflow.products_back') }}
        </a>
    </x-page-heading>
    <x-form-attention />
    @if($errorMessage)
        <p role="alert" tabindex="-1" x-data x-init="$nextTick(() => $el.focus())" class="rounded-control border border-danger/30 bg-danger-bg p-3 text-sm text-danger">{{ $errorMessage }}</p>
    @endif
    <div class="grid items-start gap-4 lg:grid-cols-2">
        <x-card class="min-w-0 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-x-3">
                <h2 class="text-lg font-bold">{{ __('catalog_workflow.choose_products') }}</h2>
                <a href="#selected-labels" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline">
                    {{ __('labels.total_distinct') }} <bdi class="font-mono tabular-nums" dir="ltr">{{ count($quantities) }}</bdi>
                </a>
            </div>
            @include('livewire.pages.catalogs.search', ['searchId' => 'search-input', 'field' => 'search', 'hint' => __('catalog_workflow.product_search')])
            <ul class="max-h-[min(42dvh,30rem)] divide-y divide-border overflow-y-auto border-y border-border lg:max-h-[55dvh]"
                wire:loading.class="opacity-60" wire:target="search">
                @forelse($availableBarcodes as $barcode)
                    <li class="flex flex-wrap items-center gap-2 py-2 pe-1" wire:key="label-available-{{ $barcode->id }}">
                        @include('livewire.pages.products.label-product')
                        @if(array_key_exists($barcode->id, $quantities))
                            <a href="#qty-{{ $barcode->id }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-semibold text-success hover:underline">
                                <x-icon name="check-circle" aria-hidden="true" class="size-4" /> {{ __('catalog_workflow.added') }}
                                <span class="sr-only">{{ $barcode->barcode }}</span>
                            </a>
                        @else
                            <x-secondary-button wire:click="selectBarcode({{ $barcode->id }})" wire:loading.attr="disabled"
                                :aria-label="__('labels.select').' '.$barcode->product?->name().' '.$barcode->barcode">
                                <x-icon name="plus" class="size-4 text-primary" /> {{ __('labels.select') }}
                            </x-secondary-button>
                        @endif
                    </li>
                @empty
                    <li role="status" class="py-5 text-sm text-text-secondary">{{ trim($search) === '' ? __('catalog_workflow.no_barcodes') : __('labels.empty_search') }}</li>
                @endforelse
            </ul>
            @if($availableBarcodes->count() || $availableBarcodes->currentPage() > 1)
                <x-table-pagination :paginator="$availableBarcodes" />
            @endif
        </x-card>

        <x-card id="selected-labels" tabindex="-1" class="min-w-0 scroll-mt-24 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-x-3">
                <h2 class="text-lg font-bold">{{ __('labels.total_distinct') }}</h2>
                <bdi dir="ltr" class="font-mono text-sm text-text-secondary tabular-nums">{{ count($quantities) }} / {{ \App\Services\Inventory\BarcodeLabelService::MAX_DISTINCT_BARCODES }}</bdi>
            </div>
            <ol class="max-h-[44dvh] divide-y divide-border overflow-y-auto border-y border-border">
                @forelse($quantities as $id => $count)
                    @php
                        $barcode = $selectedBarcodes->get($id);
                        $invalid = ! is_int($count) || $count < 1 || $count > $limit;
                    @endphp
                    <li wire:key="selected-label-{{ $id }}" class="flex flex-wrap items-center gap-2 py-2 pe-1">
                        @if($barcode)
                            @include('livewire.pages.products.label-product')
                            <label for="qty-{{ $id }}" class="flex items-center gap-2 text-sm font-semibold">
                                {{ __('labels.quantity') }}
                                <span class="sr-only">{{ $barcode->barcode }}</span>
                                <x-text-input type="text" inputmode="numeric" maxlength="6" autocomplete="off" dir="ltr"
                                    id="qty-{{ $id }}" wire:model.live.debounce.300ms="quantities.{{ $id }}"
                                    class="w-20 scroll-mt-24 text-center font-mono tabular-nums"
                                    aria-invalid="{{ $invalid ? 'true' : 'false' }}" :aria-describedby="$invalid ? 'qty-'.$id.'-error' : null" />
                            </label>
                        @else
                            <p class="flex-1 text-sm text-danger">{{ __('catalog_workflow.unavailable_product') }}</p>
                        @endif
                        <button type="button" wire:click="removeBarcode({{ $id }})" wire:loading.attr="disabled"
                                title="{{ __('labels.remove') }}" aria-label="{{ __('labels.remove') }} {{ $barcode?->barcode }}"
                                class="inline-flex min-w-11 cursor-pointer items-center justify-center rounded-control text-danger hover:bg-danger-bg">
                            <x-icon name="trash" />
                        </button>
                        @if($invalid && $barcode)
                            <p class="w-full text-sm font-semibold text-danger" role="alert" id="qty-{{ $id }}-error">{{ __('catalog_workflow.quantity_error') }}</p>
                        @endif
                    </li>
                @empty
                    <li class="py-5 text-sm text-text-secondary">{{ __('catalog_workflow.labels_empty') }}</li>
                @endforelse
            </ol>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="min-w-0 space-y-1">
                    <x-input-label for="preset-select" :value="__('labels.sheet_preset')" />
                    <x-select-input id="preset-select" wire:model.live="preset" class="w-full">
                        <option value="a4-3x8" dir="ltr">A4 · 3 × 8</option>
                        <option value="a4-2x7" dir="ltr">A4 · 2 × 7</option>
                    </x-select-input>
                </div>
                <div class="min-w-0 space-y-1">
                    <x-input-label for="locale-select" :value="__('labels.label_language')" />
                    <x-select-input id="locale-select" wire:model.live="locale" class="w-full">
                        <option value="ar">{{ __('labels.arabic') }}</option>
                        <option value="en">{{ __('labels.english') }}</option>
                    </x-select-input>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 border-t border-border pt-3" role="status">
                <strong>{{ __('labels.total_labels') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $total ?? '—' }} / {{ $limit }}</bdi></strong>
                @if($ready)
                    <span>{{ __('catalog_workflow.sheets') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $sheets }}</bdi></span>
                @endif
            </div>
            @if($total > $limit)
                <p role="alert" class="text-sm text-danger">{{ __('labels.max_labels_limit') }}</p>
            @endif
            <div class="flex flex-wrap gap-2">
                <x-primary-button id="barcode-labels-preview-trigger" type="button" class="grow whitespace-normal!" wire:click="preview"
                    wire:loading.attr="disabled" :disabled="! $ready">
                    <span wire:loading.remove wire:target="preview">{{ __('labels.preview') }}</span>
                    <span wire:loading wire:target="preview">{{ __('labels.loading') }}</span>
                </x-primary-button>
                <x-secondary-button class="grow whitespace-normal!" wire:click="downloadPdf" wire:loading.attr="disabled" :disabled="! $ready">
                    <x-icon name="pdf" />
                    <span wire:loading.remove wire:target="downloadPdf">{{ __('labels.download_pdf') }}</span>
                    <span wire:loading wire:target="downloadPdf">{{ __('labels.loading') }}</span>
                </x-secondary-button>
            </div>
            @if($quantities)
                <a href="#search-input" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline">
                    <x-icon name="plus" class="size-4" /> {{ __('catalog_workflow.more_products') }}
                </a>
            @endif
        </x-card>
    </div>

    @if($showPreviewModal && $ready && $this->previewHtml)
        <x-dialog-shell :title="__('labels.preview_modal_title')" title-id="preview-title" close-action="closePreview" max-width="max-w-5xl">
            <div class="min-w-0 space-y-3" x-data="{ failed: false }">
                <p class="text-sm">{{ __('catalog_workflow.print_help') }}</p>
                <iframe id="labels-preview-frame" wire:key="label-sheet-{{ $previewFingerprint }}" x-ref="sheet"
                        srcdoc="{{ $this->previewHtml }}" title="{{ __('labels.preview_modal_title') }}"
                        class="h-[55dvh] w-full rounded-control border border-border bg-surface"></iframe>
                <p x-cloak x-show="failed" class="text-sm text-danger" role="alert">{{ __('catalog_workflow.print_error') }}</p>
                <div class="flex flex-wrap justify-end gap-2">
                    <x-secondary-button wire:click="closePreview" wire:loading.attr="disabled">{{ __('catalog_workflow.back_selection') }}</x-secondary-button>
                    <x-primary-button type="button" class="whitespace-normal!" wire:loading.attr="disabled"
                        x-on:click="failed = false; try {
                            const frame = $refs.sheet;
                            if (await $wire.confirmPrint() === true) {
                                if (frame.isConnected && frame === $refs.sheet && frame.contentDocument?.readyState === 'complete'
                                    && frame.contentDocument.querySelector('.label-page')) frame.contentWindow.print();
                                else failed = true;
                            }
                        } catch { failed = true }">
                        <span wire:loading.remove wire:target="confirmPrint">{{ __('catalog_workflow.open_print') }}</span>
                        <span wire:loading wire:target="confirmPrint">{{ __('labels.loading') }}</span>
                    </x-primary-button>
                </div>
            </div>
        </x-dialog-shell>
    @endif
</div>
