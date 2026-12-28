<div data-entry-form class="max-w-4xl mx-auto space-y-4 pb-28 md:pb-6" x-data="{
        saving: false, documentBusy: false, operationFailed: false,
        async changeSource(select) {
            const source = select.value;
            select.value = $wire.returnSource;
            if (this.saving || window.isDocumentBusy($wire) || window.isDocumentBlocked($wire)) return;
            this.saving = true;
            this.operationFailed = false;
            try {
                await $wire.selectSource(source);
            } catch {
                this.operationFailed = true;
            } finally {
                this.saving = false;
            }
        },
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...document.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = true; })
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" x-init="$nextTick(() => {
        if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches && !location.hash && !$el.querySelector('[aria-invalid=true]')) {
            const target = $el.querySelector('[data-touch-stepper] input:not([disabled])') || $el.querySelector('select:not([disabled])');
            target?.focus({ preventScroll: true });
        }
    })" @document-operation-state.window="if ($event.detail.id === $wire.$id) documentBusy = $event.detail.busy">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('return_workflow.unknown_result') }}</p>
    <x-form-attention :focus="false" />
    <header class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                {{ $mode === 'create' ? __('purchasing.create_purchase_return') : __('purchasing.edit_purchase_return') }}
            </h1>
        </div>
        <a href="{{ $mode === 'create' ? route('purchases.show', $purchasePublicId) : route('purchase-returns.show', $returnPublicId) }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
            {{ __('purchasing.back') }}
        </a>
    </header>

    <form novalidate :aria-busy="saving || documentBusy" @submit.prevent="run('saveDraft', [], true)" class="space-y-4">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 wrap-anywhere border-b border-border pb-3 text-sm">
        <strong class="text-base"><bdi>{{ $vendorName }}</bdi></strong>
        <span>{{ __('purchasing.purchase_number') }} <bdi dir="ltr" class="font-semibold tabular-nums">{{ $purchaseNumber }}</bdi></span>
        <bdi dir="ltr" class="tabular-nums">{{ $purchaseDate }}</bdi>
        @if ($warehouseName !== '')
            <span>{{ __($staged ? 'staged_return.warehouse' : 'purchasing.receiving_warehouse') }} <bdi>{{ $warehouseName }}</bdi></span>
        @endif
        <bdi dir="ltr">{{ $currencyCode }}</bdi>
    </div>

    @php
        $hasOptionalErrors = $errors->hasAny(['notes']);
        $optionalDetailsOpen = $hasOptionalErrors || trim((string) ($notes ?? '')) !== '';
    @endphp
    <section class="bg-surface border border-border rounded-card p-4 space-y-4">
        @if($staged)
            <div>
                <label for="return-source" class="block text-sm font-semibold mb-1.5">{{ __('staged_return.source') }}</label>
                <x-select-input id="return-source" class="w-full" required
                    :disabled="! $sourceOptions" x-bind:disabled="documentBusy || saving || window.isDocumentBlocked($wire) || $el.options.length === 1"
                    x-on:change="changeSource($event.target)"
                    x-bind:value="$wire.returnSource"
                    aria-describedby="return-source-help return-source-error"
                    :aria-invalid="$errors->has('return_source') ? 'true' : 'false'">
                    <option value="" disabled @selected(! $sourceReady)>{{ __('staged_return.choose') }}</option>
                    @foreach($sourceOptions as $value => $label)
                        <option value="{{ $value }}" @selected($sourceReady && $returnSource === $value)>{{ $label }}</option>
                    @endforeach
                </x-select-input>
                <p id="return-source-help" class="mt-1 text-sm text-text-secondary">{{ __('staged_return.help') }}</p>
                @if($needsTransfer)
                    <p role="status" class="mt-1 text-sm font-semibold">{{ __('staged_return.handoff') }}</p>
                @endif
                <p id="return-source-error" role="alert" class="text-sm text-danger">{{ $errors->first('return_source') ?: (! $sourceOptions ? __('staged_return.unavailable') : '') }}</p>
            </div>
        @endif
        <div class="entry-grid grid sm:grid-cols-2 gap-4">
            <div>
                <label for="return_date" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.return_date') }} <span class="text-danger">*</span>
                </label>
                <input type="date" id="return_date" wire:model="return_date" min="{{ $receiptDate ?? $purchaseDate }}" @error('return_date') aria-invalid="true" aria-describedby="return_date-error" @enderror required class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary outline-hidden" :disabled="documentBusy || saving"/>
                @error('return_date') <p id="return_date-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="reason" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.return_reason') }}
                </label>
                <input type="text" id="reason" wire:model="reason" @error('reason') aria-invalid="true" aria-describedby="reason-error" @enderror placeholder="{{ __('purchasing.return_reason') }}" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary outline-hidden" :disabled="documentBusy || saving"/>
                @error('reason') <p id="reason-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p> @enderror
            </div>
        </div>
        <details id="purchase-return-optional-details"
                 class="entry-options"
                 data-entry-disclosure
                 data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}"
                 @if ($optionalDetailsOpen) open @endif>
            <summary>{{ __('purchasing.notes') }} ({{ __('purchasing.optional') }})</summary>
            <div class="pt-3">
                <label for="notes" class="block text-sm font-semibold text-text-primary mb-1.5">
                    {{ __('purchasing.notes') }}
                </label>
                <textarea id="notes" wire:model="notes" rows="2" @error('notes') aria-invalid="true" aria-describedby="notes-error" @enderror class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm focus:border-primary focus:ring-1 focus:ring-primary outline-hidden" :disabled="documentBusy || saving"></textarea>
                @error('notes') <p id="notes-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p> @enderror
            </div>
        </details>
    </section>

    @if (!$staged || $sourceReady)
    <section class="divide-y divide-border rounded-card border border-border bg-surface">
        <h2 class="sr-only">{{ __('purchasing.purchase_lines') }}</h2>
        @foreach($lines as $idx => $line)
            <article class="space-y-3 p-4" wire:key="return-line-{{ $returnSource }}-{{ $line['purchase_line_id'] }}">
                @include('livewire.partials.return-line', ['sales' => false])

                @if($line['track_expiry'] && count($line['allocations']))
                    <div class="mt-3 pt-3 border-t border-border space-y-2">
                        <h4 class="text-xs font-bold text-text-secondary">{{ __('purchasing.original_lots') }}</h4>
                        <p class="text-xs text-text-secondary">{{ __('inventory.return_lot_hint') }}</p>
                        <div class="space-y-2">
                            @foreach($line['allocations'] as $aIdx => $alloc)
                                <div class="grid grid-cols-2 items-center gap-2 wrap-anywhere border-t border-border py-2 text-sm sm:grid-cols-5" wire:key="alloc-{{ $idx }}-{{ $aIdx }}">
                                    <div>
                                        <span class="text-text-secondary block text-xs">{{ __('purchasing.lot_number') }}</span>
                                        <bdi dir="ltr" class="font-semibold">{{ $alloc['lot_number'] ?? '—' }}</bdi>
                                    </div>
                                    <div>
                                        <span class="text-text-secondary block text-xs">{{ __('purchasing.expiry_date') }}</span>
                                        <bdi dir="ltr">{{ $alloc['expiry_date'] ?? __('purchasing.unknown_expiry') }}</bdi>
                                    </div>
                                    <div>
                                        <span class="text-text-secondary block text-xs">{{ __('purchasing.remaining_quantity') }}</span>
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($alloc['remaining_quantity']) }}</bdi> {{ $line['unit_name'] }}
                                    </div>
                                    <div>
                                        <span class="text-text-secondary block text-xs">{{ __($staged ? 'staged_return.available' : 'purchasing.available_quantity') }}</span>
                                        <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($alloc['available_quantity']) }}</bdi> {{ $line['unit_name'] }}
                                    </div>
                                    <div>
                                        <label for="alloc_qty_{{ $idx }}_{{ $aIdx }}" class="text-text-secondary block text-xs font-semibold mb-1">{{ __('purchasing.return_quantity') }}</label>
                                        <input type="text"
                                               id="alloc_qty_{{ $idx }}_{{ $aIdx }}"
                                               @if($staged)
                                                   wire:model.live.change="lines.{{ $idx }}.allocations.{{ $aIdx }}.quantity"
                                               @else
                                                   wire:model="lines.{{ $idx }}.allocations.{{ $aIdx }}.quantity"
                                               @endif
                                               @error("lines.{$idx}.allocations.{$aIdx}.quantity") aria-invalid="true" aria-describedby="alloc_qty_{{ $idx }}_{{ $aIdx }}-error" @enderror
                                               placeholder="0"
                                               class="w-full min-h-11 lg:min-h-9.5 px-2 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums text-end"
                                               dir="ltr"
                                               inputmode="decimal"
                                               :disabled="documentBusy || saving || ($wire.staged && !$wire.sourceReady)"/>
                                        @error("lines.{$idx}.allocations.{$aIdx}.quantity")
                                            <p id="alloc_qty_{{ $idx }}_{{ $aIdx }}-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </article>
        @endforeach
    </section>

    @include('livewire.partials.return-summary', ['sales' => false, 'mayConfirm' => !$needsTransfer])
    @endif
    </form>
</div>
