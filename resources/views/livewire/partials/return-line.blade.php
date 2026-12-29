@php
    $quantityId = ($sales ? 'sales' : 'purchase').'-return-quantity-'.$idx;
    $original = $sales ? $line['original_quantity'] : $line['purchased_quantity'];
    $returned = $sales ? $line['already_returned_quantity'] : $line['prior_returned_quantity'];
    $available = $sales ? $line['max_returnable'] : $line['available_quantity'];
    $unit = $line['unit_name'];
@endphp
<div class="grid items-start gap-3 md:grid-cols-2">
    <div class="min-w-0 space-y-1 wrap-anywhere">
        <h3 class="font-bold"><bdi>{{ $line['item_description'] }}</bdi></h3>
        <p class="flex flex-wrap gap-x-2 text-sm text-text-secondary">
            <span>{{ __('return_workflow.source_line') }} <bdi dir="ltr" class="tabular-nums">{{ $line['source_line'] }}</bdi></span>
            @if (!empty($line['product_sku']))<bdi dir="ltr" class="tabular-nums">{{ $line['product_sku'] }}</bdi>@endif
            @if ($sales)
                <span>{{ __('sales.unit_price') }} <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['unit_price']) }} {{ $currencyCode }}</bdi></span>
            @endif
        </p>
        <dl class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-text-secondary">
            <div>
                <dt class="inline">{{ __('refinement.original_quantity') }}</dt>
                <dd class="inline"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($original) }}</bdi> <bdi>{{ $unit }}</bdi></dd>
            </div>
            <div>
                <dt class="inline">{{ __('refinement.previously_returned') }}</dt>
                <dd class="inline"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($returned) }}</bdi> <bdi>{{ $unit }}</bdi></dd>
            </div>
            @if (!$sales && !$staged && $line['remaining_quantity'] !== $available)
                <div>
                    <dt class="inline">{{ __('purchasing.remaining_quantity') }}</dt>
                    <dd class="inline"><bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($line['remaining_quantity']) }}</bdi> <bdi>{{ $unit }}</bdi></dd>
                </div>
            @endif
        </dl>
        <p class="font-semibold">
            {{ __(!$sales && $staged ? 'staged_return.available' : 'return_workflow.returnable') }}
            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($available) }}</bdi>
            <bdi>{{ $unit }}</bdi>
        </p>
    </div>
    <div class="min-w-0 space-y-1">
        <label for="{{ $quantityId }}" class="block text-sm font-semibold">{{ __('refinement.return_quantity') }} <bdi>{{ $unit }}</bdi></label>
        <div class="flex flex-wrap items-start gap-x-2">
            <div dir="ltr" @class([
                'min-w-0 max-w-full grow [&_[data-touch-stepper]]:w-full [&_[data-touch-stepper]>.inline-flex]:w-full [&_input]:flex-1',
                strlen((string) $line['return_quantity']) > 8 ? 'basis-full' : 'basis-44',
            ])>
                <x-touch-quantity-stepper :index="$idx" field="return_quantity"
                    :step="$line['quantity_step']" :allows-fraction="$line['quantity_step'] !== '1'"
                    :max="$available" :id="$quantityId"
                    :aria-label="__('refinement.return_quantity').' · '.$line['item_description'].' · '.$unit.' · '.__('return_workflow.source_line').' '.$line['source_line']" />
            </div>
            <button type="button" @click="run('returnFullRemaining', [{{ $idx }}])"
                    :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
                    class="min-h-11 cursor-pointer rounded-control border border-border-control px-3 text-sm font-semibold text-primary hover:bg-surface-soft disabled:opacity-50 lg:min-h-9.5">
                {{ __('refinement.return_remaining') }}
            </button>
        </div>
        @error("lines.{$idx}.return_quantity")
            <p id="{{ $quantityId }}-error" role="alert" class="text-sm font-medium text-danger">{{ $message }}</p>
        @enderror
        @if ($line['line_total'] !== null && !$returnCalculationError && $preReturnTotal !== null)
            <p class="flex flex-wrap justify-between gap-1 text-sm">
                {{ __('return_workflow.line_value') }}
                <bdi dir="ltr" class="wrap-anywhere font-bold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($line['line_total']) }} {{ $currencyCode }}</bdi>
            </p>
        @endif
    </div>
</div>
