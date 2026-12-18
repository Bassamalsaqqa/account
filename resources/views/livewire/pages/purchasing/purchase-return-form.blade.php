<div data-entry-form class="max-w-4xl mx-auto space-y-6 pb-28 md:pb-6" x-data="{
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
    }" @document-operation-state.window="if ($event.detail.id === $wire.$id) documentBusy = $event.detail.busy">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <x-form-attention />
    <header class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                {{ $mode === 'create' ? __('purchasing.create_purchase_return') : __('purchasing.edit_purchase_return') }}
            </h1>
            <p class="text-xs text-text-secondary mt-1">{{ __('purchasing.return_details') }}</p>
        </div>
        <a href="{{ $mode === 'create' ? route('purchases.show', $purchasePublicId) : route('purchase-returns.show', $returnPublicId) }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
            {{ __('purchasing.back') }}
        </a>
    </header>

    <form novalidate @submit.prevent="run('saveDraft', [], true)" class="space-y-6">
    @error('save')
        <p role="alert" class="p-3 bg-danger-bg text-danger rounded-control text-sm">{{ $message }}</p>
    @enderror

    @error('lines')
        <p role="alert" class="p-3 bg-danger-bg text-danger rounded-control text-sm">{{ $message }}</p>
    @enderror

    <section class="bg-surface border border-border rounded-card p-4">
        <dl class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4 text-sm">
            <div>
                <dt class="text-xs text-text-secondary">{{ __('purchasing.purchase_number') }}</dt>
                <dd class="mt-1 font-semibold"><bdi dir="ltr">{{ $purchaseNumber !== '' ? $purchaseNumber : '—' }}</bdi></dd>
            </div>
            <div>
                <dt class="text-xs text-text-secondary">{{ __('purchasing.vendor') }}</dt>
                <dd class="mt-1 font-semibold"><bdi>{{ $vendorName }}</bdi></dd>
            </div>
            <div>
                <dt class="text-xs text-text-secondary">{{ __('purchasing.purchase_date') }}</dt>
                <dd class="mt-1 font-semibold"><bdi dir="ltr">{{ $purchaseDate }}</bdi></dd>
            </div>
            <div>
                <dt class="text-xs text-text-secondary">{{ __($staged ? 'staged_return.warehouse' : 'purchasing.receiving_warehouse') }}</dt>
                <dd class="mt-1 font-semibold"><bdi>{{ $warehouseName ?: '—' }}</bdi></dd>
            </div>
            <div>
                <dt class="text-xs text-text-secondary">{{ __('purchasing.currency') }}</dt>
                <dd class="mt-1 font-semibold"><bdi dir="ltr">{{ $currencyCode }}</bdi></dd>
            </div>
        </dl>
    </section>

    @php
        $hasOptionalErrors = $errors->hasAny(['notes']);
        $optionalDetailsOpen = $hasOptionalErrors || trim((string) ($notes ?? '')) !== '';
    @endphp
    <section class="bg-surface border border-border rounded-card p-4 space-y-4">
        <h2 class="text-base font-bold">{{ __('purchasing.return_details') }}</h2>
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

    <section class="space-y-4">
        <h2 class="text-base font-bold">{{ __('purchasing.purchase_lines') }}</h2>
        @foreach($lines as $idx => $line)
            <article class="bg-surface border border-border rounded-card p-4 space-y-3" wire:key="return-line-{{ $returnSource }}-{{ $line['purchase_line_id'] }}">
                <div class="flex flex-wrap justify-between items-start gap-2">
                    <div>
                        <h3 class="font-bold text-sm">{{ $line['item_description'] }}</h3>
                        <p class="text-xs text-text-secondary"><bdi>{{ $line['product_sku'] }}</bdi></p>
                    </div>
                    <div class="text-xs text-text-secondary text-end">
                        <span>{{ __($staged ? 'staged_return.available' : 'purchasing.remaining_quantity') }}: <bdi dir="ltr" class="font-mono font-bold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['remaining_quantity']) }}</bdi> {{ $line['unit_name'] }}</span>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-start text-xs bg-surface-soft p-3 rounded-control">
                    <dl class="grid grid-cols-3 gap-2 md:col-span-6">
                        <div class="min-w-0">
                            <dt class="text-text-secondary">{{ __('purchasing.original_quantity') }}</dt>
                            <dd class="font-mono tabular-nums font-semibold mt-1 text-text-primary"><bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['purchased_quantity']) }}</bdi> {{ $line['unit_name'] }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-text-secondary">{{ __('purchasing.previously_returned') }}</dt>
                            <dd class="font-mono tabular-nums font-semibold mt-1 text-text-primary"><bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['prior_returned_quantity']) }}</bdi> {{ $line['unit_name'] }}</dd>
                        </div>
                        <div class="min-w-0">
                            <dt class="text-text-secondary">{{ __($staged ? 'staged_return.available' : 'purchasing.remaining_quantity') }}</dt>
                            <dd class="font-mono tabular-nums font-bold mt-1 text-primary"><bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line['remaining_quantity']) }}</bdi> {{ $line['unit_name'] }}</dd>
                        </div>
                    </dl>
                    <div class="md:col-span-6 space-y-2">
                        <label for="purchase-return-quantity-{{ $idx }}" class="block text-xs font-semibold text-text-secondary">{{ __('purchasing.return_quantity') }}</label>
                        <div class="flex flex-wrap items-start gap-2">
                            <div dir="ltr" class="shrink-0">
                                <x-touch-quantity-stepper
                                    :index="$idx"
                                    :disabled="$staged && ! $sourceReady"
                                    field="return_quantity"
                                    :step="$line['quantity_step'] ?? '1'"
                                    :allows-fraction="($line['quantity_step'] ?? '1') !== '1'"
                                    :max="$line['remaining_quantity']"
                                    id="purchase-return-quantity-{{ $idx }}"
                                    :aria-label="__('refinement.return_quantity') . ' ' . ($idx + 1)"
                                />
                            </div>
                            <button type="button" @click="run('returnFullRemaining', [{{ $idx }}])" :disabled="saving || window.isDocumentBlocked($wire) || ($wire.staged && !$wire.sourceReady)" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 w-full sm:w-auto flex-1 rounded-control border border-primary px-3 py-2 text-sm text-primary font-semibold hover:bg-primary-50 transition-colors disabled:opacity-50 cursor-pointer">{{ __('refinement.return_remaining') }}</button>
                        </div>
                    </div>
                </div>

                @error("lines.{$idx}.return_quantity")
                    <p id="purchase-return-quantity-{{ $idx }}-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p>
                @enderror

                @if($line['track_expiry'] && count($line['allocations']))
                    <div class="mt-3 pt-3 border-t border-border space-y-2">
                        <h4 class="text-xs font-bold text-text-secondary">{{ __('purchasing.original_lots') }}</h4>
                        <p class="text-xs text-text-secondary">{{ __('inventory.return_lot_hint') }}</p>
                        <div class="space-y-2">
                            @foreach($line['allocations'] as $aIdx => $alloc)
                                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 items-center text-xs bg-surface p-2 rounded-control border border-border" wire:key="alloc-{{ $idx }}-{{ $aIdx }}">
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
                                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($alloc['remaining_quantity']) }}</bdi> {{ $line['unit_name'] }}
                                    </div>
                                    <div>
                                        <span class="text-text-secondary block text-xs">{{ __($staged ? 'staged_return.available' : 'purchasing.available_quantity') }}</span>
                                        <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($alloc['available_quantity']) }}</bdi> {{ $line['unit_name'] }}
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

    @if ($purchaseId && $preReturnTotal !== null)
        <div class="rounded-card border border-border bg-surface-soft p-4 space-y-3" data-testid="return-totals-summary">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-bold uppercase tracking-wider text-text-secondary">
                    {{ __('purchasing.return_summary') }}
                </h3>
                @if ($returnCalculationError)
                    <span role="alert" aria-live="polite" class="text-xs font-semibold text-danger flex items-center gap-1" data-testid="return-totals-error">
                        {{ $returnCalculationError }}
                    </span>
                @endif
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
                <div class="bg-surface rounded-control p-3 border border-border">
                    <span class="text-xs text-text-secondary block">{{ __('purchasing.pre_return_total') }}</span>
                    <div class="mt-1 font-mono text-base font-bold tabular-nums text-text-primary" dir="ltr">
                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($preReturnTotal, $currencyCode) }}
                        <span class="text-xs font-normal text-text-secondary">{{ $currencyCode }}</span>
                    </div>
                </div>
                <div class="bg-surface rounded-control p-3 border border-border">
                    <span class="text-xs text-text-secondary block">{{ __('purchasing.current_return_total') }}</span>
                    <div class="mt-1 font-mono text-base font-bold tabular-nums text-primary" dir="ltr">
                        @if ($returnCalculationError || $returnTotal === null)
                            <span class="text-text-muted text-sm font-normal">—</span>
                        @else
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($returnTotal, $currencyCode) }}
                            <span class="text-xs font-normal text-text-secondary">{{ $currencyCode }}</span>
                        @endif
                    </div>
                    @if (! $returnCalculationError && \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($returnTax))
                        <span class="text-xs text-text-muted block mt-0.5">
                            {{ __('purchasing.tax') }}: <span dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($returnTax, $currencyCode) }}</span> <span class="text-text-secondary">{{ $currencyCode }}</span>
                        </span>
                    @endif
                </div>
                <div class="bg-surface rounded-control p-3 border border-border">
                    <span class="text-xs text-text-secondary block">{{ __('purchasing.post_return_remaining') }}</span>
                    <div class="mt-1 font-mono text-base font-bold tabular-nums text-text-primary" dir="ltr">
                        @if ($returnCalculationError || $postReturnTotal === null)
                            <span class="text-text-muted text-sm font-normal">—</span>
                        @else
                            {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($postReturnTotal, $currencyCode) }}
                            <span class="text-xs font-normal text-text-secondary">{{ $currencyCode }}</span>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    <p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
            <div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-3 rounded-control border border-border bg-surface p-3 shadow-sm md:static md:shadow-none">
        <a href="{{ $mode === 'create' ? route('purchases.show', $purchasePublicId) : route('purchase-returns.show', $returnPublicId) }}" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors">
            {{ __('purchasing.cancel') }}
        </a>
        <button type="button" @click="run('saveDraft', [], true)" :disabled="saving || window.isDocumentBlocked($wire) || ($wire.staged && !$wire.sourceReady)" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-primary text-primary hover:bg-primary-50 text-sm font-bold transition-colors disabled:opacity-50 cursor-pointer">
            {{ __('purchasing.save_draft') }}
        </button>
        @unless($needsTransfer)
            <button type="button" data-mobile-confirm @click="run('saveAndConfirm', [], true)" :disabled="saving || window.isDocumentBlocked($wire) || ($wire.staged && !$wire.sourceReady)" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control bg-primary px-5 text-sm font-bold text-white hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary transition-colors shadow-sm disabled:opacity-50 cursor-pointer">{{ __('purchasing.post_return') }}</button>
        @endunless
    </div>
    </form>
</div>
