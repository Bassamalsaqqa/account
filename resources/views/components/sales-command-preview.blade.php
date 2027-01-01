@props([
    'preview' => [],
    'invoice' => null,
    'currency' => 'ILS',
    'confirmAction' => 'confirmPost',
    'cancelAction' => 'cancelPreview',
    'cancelReturnId' => 'invoice-post-button',
])

@php
    $invoiceData = is_array($preview['invoice'] ?? null) ? $preview['invoice'] : [];
    $totalsData = is_array($preview['totals'] ?? null) ? $preview['totals'] : [];
    $linesData = is_array($preview['lines'] ?? null) ? $preview['lines'] : [];
    $stockData = is_array($preview['stock_availability'] ?? null) ? $preview['stock_availability'] : [];
    $stockProducts = is_array($stockData['products'] ?? null) ? $stockData['products'] : [];
    $blockers = is_array($preview['blockers'] ?? null) ? $preview['blockers'] : [];
    $warnings = is_array($preview['warnings'] ?? null) ? $preview['warnings'] : [];
    $hasBlockers = !empty($blockers);

    // Fail-closed validation: must be array with all required totals, currency, and rate keys
    $hasValidPreview = !empty($preview)
        && is_array($preview)
        && isset($totalsData['grand_total_currency'], $totalsData['subtotal_currency'], $totalsData['discount_total_currency'], $totalsData['tax_total_currency'])
        && isset($invoiceData['currency_code'], $invoiceData['exchange_rate'])
        && is_array($linesData)
        && is_array($stockData);

    if ($hasValidPreview) {
        $subtotal = (string) $totalsData['subtotal_currency'];
        $discountTotal = (string) $totalsData['discount_total_currency'];
        $taxTotal = (string) $totalsData['tax_total_currency'];
        $grandTotal = (string) $totalsData['grand_total_currency'];
        $currencyCode = (string) $invoiceData['currency_code'];
        $exchangeRate = (string) $invoiceData['exchange_rate'];
        $canExecute = ($preview['can_execute'] ?? true) && !$hasBlockers && !empty($preview['confirmation_token']);
    } elseif ($invoice !== null) {
        // Fallback only to real columns on actual SalesInvoice model
        $subtotal = (string) $invoice->subtotal_currency;
        $discountTotal = (string) $invoice->discount_total_currency;
        $taxTotal = (string) $invoice->tax_total_currency;
        $grandTotal = (string) $invoice->grand_total_currency;
        $currencyCode = (string) $invoice->currency_code;
        $exchangeRate = (string) $invoice->exchange_rate;
        $canExecute = false;
    } else {
        $subtotal = null;
        $discountTotal = null;
        $taxTotal = null;
        $grandTotal = null;
        $currencyCode = $currency;
        $exchangeRate = '';
        $canExecute = false;
    }

    $customer = $invoiceData['customer'] ?? ($invoice?->customer ? [
        'name_ar' => $invoice->customer->name_ar,
        'name_en' => $invoice->customer->name_en,
        'business_name' => $invoice->customer->business_name,
    ] : null);
    $warehouse = $invoiceData['warehouse'] ?? ($invoice?->warehouse ? [
        'name_ar' => $invoice->warehouse->name_ar,
        'name_en' => $invoice->warehouse->name_en,
    ] : null);

    $customerName = '';
    if ($customer) {
        $customerName = app()->getLocale() === 'en'
            ? ($customer['name_en'] ?: $customer['name_ar'])
            : ($customer['name_ar'] ?: $customer['name_en']);
        if (!empty($customer['business_name'])) {
            $customerName .= ' (' . $customer['business_name'] . ')';
        }
    }

    $warehouseName = '';
    if ($warehouse) {
        $warehouseName = app()->getLocale() === 'en'
            ? ($warehouse['name_en'] ?: $warehouse['name_ar'])
            : ($warehouse['name_ar'] ?: $warehouse['name_en']);
    }

@endphp

<div id="sales-command-preview-panel"
     role="region"
     aria-labelledby="sales-command-preview-heading"
     tabindex="-1"
     x-data="{
         returnFocusId: @js($cancelReturnId),
         init() { this.$nextTick(() => this.$el.focus()); },
         destroy() { document.getElementById(this.returnFocusId)?.focus(); }
     }"
     class="bg-surface rounded-card p-3 sm:p-5 space-y-4 transition-colors">

    <!-- Header & Status (Static indicator badge avoiding pointless pulsing) -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-border">
        <div>
            <div class="flex items-center gap-2">
                <h2 id="sales-command-preview-heading" class="text-sm md:text-base font-bold text-text-primary">
                    {{ __('commands.preview_title') }}
                </h2>
            </div>
        </div>

    </div>

    <!-- Missing / Malformed Preview Alert (Fail-Closed) -->
    @if (! $hasValidPreview)
        <div role="alert" class="p-3.5 rounded-control bg-danger-bg border border-danger/40 text-danger text-xs font-bold">
            {{ __('commands.preview_unavailable') }}
        </div>
    @endif

    <dl class="space-y-1 text-sm wrap-anywhere">
        <div class="flex flex-wrap justify-between gap-x-3">
            <dt class="text-text-secondary">{{ __('commands.customer') }}</dt>
            <dd class="font-bold"><bdi>{{ $customerName ?: '—' }}</bdi></dd>
        </div>
        @if (!empty($invoiceData['due_date']))
            <div class="flex flex-wrap justify-between gap-x-3">
                <dt class="text-text-secondary">{{ __('sales.due_date') }}</dt>
                <dd><bdi dir="ltr" class="tabular-nums">{{ $invoiceData['due_date'] }}</bdi></dd>
            </div>
        @endif
    </dl>

    <!-- Blockers (if any) - Strict localized code or generic, never raw message leak -->
    @if ($hasBlockers)
        <div role="alert" aria-live="assertive" class="p-3.5 rounded-control bg-danger-bg border border-danger/40 text-danger text-xs space-y-1.5">
            <div class="font-bold flex items-center gap-1.5 text-xs">
                <span aria-hidden="true">🚫</span>
                <span>{{ __('commands.blockers') }} ({{ count($blockers) }})</span>
            </div>
            <ul class="list-disc list-inside ps-1 space-y-1 text-xs text-danger/90">
                @foreach ($blockers as $blocker)
                    @php
                        $code = is_array($blocker) ? ($blocker['code'] ?? null) : (is_string($blocker) ? $blocker : null);
                        $key = $code ? 'commands.code_' . $code : null;
                        $msg = ($key && \Illuminate\Support\Facades\Lang::has($key))
                            ? __($key)
                            : __('commands.code_generic');
                    @endphp
                    <li>{{ $msg }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <!-- Warnings (if any) - Strict localized code or generic, never raw message leak -->
    @if (!empty($warnings))
        <div role="status" class="p-3.5 rounded-control bg-warning/10 border border-warning/30 text-text-primary text-xs space-y-1.5">
            <div class="font-bold text-warning flex items-center gap-1.5 text-xs">
                <span aria-hidden="true">⚠️</span>
                <span>{{ __('commands.warnings') }} ({{ count($warnings) }})</span>
            </div>
            <ul class="list-disc list-inside ps-1 space-y-1 text-xs text-text-secondary">
                @foreach ($warnings as $warning)
                    @php
                        $code = is_array($warning) ? ($warning['code'] ?? null) : (is_string($warning) ? $warning : null);
                        $key = $code ? 'commands.code_' . $code : null;
                        $msg = ($key && \Illuminate\Support\Facades\Lang::has($key))
                            ? __($key)
                            : __('commands.code_generic');
                    @endphp
                    <li>{{ $msg }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($grandTotal !== null)
        <dl class="space-y-1 text-sm wrap-anywhere">
            @foreach (['subtotal' => ['', $subtotal], 'discount_total' => ['-', $discountTotal], 'tax_total' => ['+', $taxTotal]] as $label => [$sign, $amount])
                <div class="flex flex-wrap justify-between gap-x-3">
                    <dt class="text-text-secondary">{{ __('commands.'.$label) }}</dt>
                    <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ $sign }}{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($amount) }}</bdi></dd>
                </div>
            @endforeach
            <div class="flex flex-wrap justify-between gap-x-3 border-t border-border pt-1 font-bold text-primary">
                <dt>{{ __('commands.grand_total') }}</dt>
                <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($grandTotal) }} {{ $currencyCode }}</bdi></dd>
            </div>
        </dl>
    @endif

    @if (isset($preview['settlement']))
        @include('livewire.partials.immediate-sale-review', ['review' => $preview['settlement'], 'change' => $preview['cash_change'] ?? null, 'tendered' => $preview['cash_tendered'] ?? null, 'baseCurrency' => $preview['base_currency'] ?? null])
    @endif

    <!-- Line Items Table -->
    <div class="space-y-2">
        <h3 class="text-xs font-bold text-text-primary">
            {{ __('commands.lines_summary') }}
        </h3>
        @php
            $amountLabel = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($discountTotal) ? __('documents.after_discount') : __('commands.line_total');
        @endphp
        <div class="review-lines overflow-x-auto">
            <table class="w-full text-start text-xs border-collapse">
                <thead>
                    <tr class="bg-surface-soft text-text-muted font-bold text-xs border-b border-border">
                        <th scope="col" class="py-2 px-3 text-start">#</th>
                        <th scope="col" class="py-2 px-3 text-start">{{ __('commands.product') }}</th>
                        <th scope="col" class="py-2 px-3 text-start">{{ __('commands.unit') }}</th>
                        <th scope="col" class="py-2 px-3 text-start">{{ __('commands.quantity') }}</th>
                        <th scope="col" class="py-2 px-3 text-start">{{ __('commands.unit_price') }}</th>
                        <th scope="col" class="py-2 px-3 text-end">{{ $amountLabel }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($linesData as $idx => $line)
                        @php
                            $lineNumber = $line['line_number'] ?? ($idx + 1);
                            $productName = app()->getLocale() === 'en'
                                ? ($line['product_name_en'] ?? $line['item_description'] ?? '')
                                : ($line['product_name_ar'] ?? $line['item_description'] ?? '');
                            $description = $line['item_description'] ?? '';
                            $unitName = app()->getLocale() === 'en'
                                ? ($line['unit_name_en'] ?? '')
                                : ($line['unit_name_ar'] ?? '');
                            $quantity = (string) ($line['quantity'] ?? '');
                            $unitPrice = (string) ($line['unit_price'] ?? '');
                            $lineTotal = (string) ($line['line_total'] ?? '');
                        @endphp
                        <tr class="hover:bg-surface-soft/40">
                            <td class="py-2 px-3 text-text-muted">{{ $lineNumber }}</td>
                            <td class="py-2 px-3">
                                <span class="font-bold text-text-primary">{{ $description ?: $productName }}</span>
                                @include('partials.line-adjustments', [
                                    'discountKey' => $invoice?->discount_scope === 'document' ? 'discount_share' : 'discount',
                                    'discount' => $line['line_discount'] ?? null,
                                    'tax' => $line['line_tax'] ?? null,
                                ])
                                @if (!empty($line['product_sku']))
                                    <span class="text-xs text-text-muted font-mono block">{{ __('commands.sku') }}: {{ $line['product_sku'] }}</span>
                                @endif
                            </td>
                            <td class="py-2 px-3 text-text-muted">
                                <span class="review-caption" aria-hidden="true">{{ __('commands.unit') }}</span>
                                <bdi>{{ $unitName ?: '—' }}</bdi>
                            </td>
                            <td class="py-2 px-3 font-mono break-all">
                                <span class="review-caption" aria-hidden="true">{{ __('commands.quantity') }}</span>
                                <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($quantity) }}</bdi>
                            </td>
                            <td class="py-2 px-3 font-mono break-all">
                                <span class="review-caption" aria-hidden="true">{{ __('commands.unit_price') }}</span>
                                <bdi dir="ltr">{{ $unitPrice !== '' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($unitPrice) : '—' }}</bdi>
                            </td>
                            <td class="py-2 px-3 font-mono font-bold text-end break-all">
                                <span class="review-caption" aria-hidden="true">{{ $amountLabel }}</span>
                                <bdi dir="ltr">{{ $lineTotal !== '' ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($lineTotal) : '—' }}</bdi>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-3 px-3 text-center text-text-muted">{{ __('commands.no_stock_allocation') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="grid gap-2 sm:grid-cols-3 bg-surface-soft/60 rounded-control p-3 text-xs wrap-anywhere">
        <div>
            <span class="text-text-muted block">{{ __('commands.warehouse') }}</span>
            <bdi class="font-bold">{{ $warehouseName ?: '—' }}</bdi>
        </div>
        @if ($grandTotal !== null)
            <div>
                <span class="text-text-muted block text-xs">{{ __('commands.currency') }}</span>
                <span class="font-bold font-mono text-text-primary break-all" dir="ltr">{{ $currencyCode }}</span>
            </div>
            @if (($preview['base_currency'] ?? null) !== $currencyCode || !preg_match('/^1(?:\.0+)?$/D', $exchangeRate))
                <div>
                    <span class="text-text-muted block text-xs">{{ __('commands.exchange_rate') }}</span>
                    <span class="font-bold font-mono text-text-primary break-all" dir="ltr">{{ $exchangeRate }}</span>
                </div>
            @endif
        @endif
    </div>

    <!-- Stock Availability & FEFO Allocations -->
    @if (!empty($stockProducts))
        <div class="space-y-3 pt-3 border-t border-border">
            <h3 class="text-xs font-bold text-text-primary">
                {{ __('commands.stock_allocation') }}
            </h3>

            <div class="space-y-2">
                @foreach ($stockProducts as $productStock)
                    <div class="p-3 bg-surface-soft/60 rounded-control space-y-2 text-xs">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1">
                            <bdi class="min-w-0 font-bold text-text-primary wrap-anywhere">{{ $productStock['product_name'] }}</bdi>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                                <span>{{ __('commands.quantity_needed') }}: <strong class="inline-block text-text-primary tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($productStock['quantity_needed_base']) }}</strong></span>
                                <span>{{ __('commands.quantity_available') }}: <strong class="inline-block text-text-primary tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($productStock['quantity_available_base']) }}</strong></span>
                                <span class="px-2 py-0.5 rounded-full text-xs font-bold {{ $productStock['is_sufficient'] ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                    {{ $productStock['is_sufficient'] ? __('commands.sufficient_stock') : __('commands.insufficient_stock') }}
                                </span>
                            </div>
                        </div>

                        @if (!empty($productStock['fefo_allocations']))
                            <div class="mt-1 pt-1.5 border-t border-border/50 text-xs space-y-1">
                                <span class="text-text-muted font-bold block">{{ __('commands.lot_number') }}:</span>
                                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                    @foreach ($productStock['fefo_allocations'] as $alloc)
                                        <div class="p-1.5 bg-surface rounded-control border border-border/60 text-xs tabular-nums wrap-anywhere">
                                            <div>{{ __('commands.lot') }}: <bdi class="font-bold text-text-primary">{{ $alloc['lot_number'] }}</bdi></div>
                                            @if (!empty($alloc['expiry_date']))
                                                <div class="text-text-muted">{{ __('commands.expiry') }}: <bdi dir="ltr">{{ $alloc['expiry_date'] }}</bdi></div>
                                            @endif
                                            <div class="text-primary font-bold">{{ __('commands.qty') }}: <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($alloc['quantity']) }}</bdi></div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Keep actions after the full review for warnings, checks, conversion and excess receipts. --}}
    @php
        $payment = $preview['settlement'] ?? null;
        $simpleReview = !$payment || ($payment['payment_method'] !== 'check'
            && $payment['payment_currency'] === $payment['invoice_currency']
            && !\App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($payment['unallocated_payment_amount']));
    @endphp
    <div @class([
        'flex flex-wrap items-center justify-end gap-2 bg-surface py-2',
        'max-lg:[@media(min-height:36rem)]:sticky bottom-(--mobile-nav-height) z-10' => $canExecute && empty($warnings) && $simpleReview && preg_match('/^1(?:\.0+)?$/D', $exchangeRate),
    ])>
        <button type="button"
                wire:click="{{ $cancelAction }}"
                @click="if (returnFocusId) { setTimeout(() => document.getElementById(returnFocusId)?.focus(), 50); }"
                wire:loading.attr="disabled"
                class="min-h-11 px-3 py-2 rounded-control border border-border text-xs font-bold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer">
            {{ __('commands.cancel_preview') }}
        </button>

        @if ($canExecute && $hasValidPreview)
            <button type="button"
                    wire:click="{{ $confirmAction }}"
                    wire:loading.attr="disabled"
                    class="min-h-11 px-3 py-2 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors cursor-pointer flex items-center gap-2">
                <span wire:loading wire:target="{{ $confirmAction }}" class="inline-block w-3 h-3 border-2 border-white border-t-transparent rounded-full animate-spin" aria-hidden="true"></span>
                <span>{{ __('commands.confirm_post') }}</span>
            </button>
        @else
            <button type="button"
                    disabled
                    aria-disabled="true"
                    title="{{ __('commands.cannot_confirm_blockers') }}"
                    class="min-h-11 px-3 py-2 rounded-control bg-slate-200 text-slate-500 text-sm font-bold cursor-not-allowed">
                {{ __('commands.confirm_post') }}
            </button>
        @endif
    </div>
</div>
