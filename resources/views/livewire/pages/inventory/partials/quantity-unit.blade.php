<!-- Quantity -->
<div class="@container">
    <label for="{{ $prefix }}-quantity" class="block text-sm font-semibold text-text-primary mb-1.5">{{ $quantityLabel }} <span class="text-danger">*</span></label>
    <div class="grid grid-cols-2 items-center gap-2 @[13rem]:flex" dir="ltr">
        <button type="button" @click="run('stepInventoryQuantity', ['down'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 shrink-0 basis-[44px] lg:pointer-fine:min-h-9.5 lg:pointer-fine:basis-9.5 rounded-control border border-border-control bg-danger-bg text-danger hover:opacity-90 active:bg-rose-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.decrease_quantity') }}">-</button>
        <x-text-input id="{{ $prefix }}-quantity" type="text" required inputmode="decimal" wire:model="quantity" dir="ltr" placeholder="0" aria-label="{{ $quantityLabel }}" class="min-h-11 lg:min-h-9.5 order-first col-span-2 min-w-0 w-full px-3 @[13rem]:order-none rounded-control border border-border-control bg-canvas text-base lg:text-sm text-center font-mono tabular-nums"  ::disabled="documentBusy || saving" :aria-invalid="$errors->has('quantity') ? 'true' : 'false'" :aria-describedby="$errors->has('quantity') ? $prefix.'-quantity-error' : null" />
        <button type="button" @click="run('stepInventoryQuantity', ['up'])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 shrink-0 basis-[44px] lg:pointer-fine:min-h-9.5 lg:pointer-fine:basis-9.5 rounded-control border border-border-control bg-success-bg text-success hover:opacity-90 active:bg-emerald-200 text-xl font-bold disabled:opacity-50 cursor-pointer" aria-label="{{ __('refinement.increase_quantity') }}">+</button>
    </div>
    @error('quantity') <p id="{{ $prefix }}-quantity-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
</div>

<!-- Unit -->
<div>
    <label for="{{ $prefix }}-unit-id" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('inventory.unit') }}</label>
    <x-select-input id="{{ $prefix }}-unit-id" wire:model="unit_id" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary" ::disabled="documentBusy || saving" :aria-invalid="$errors->has('unit_id') ? 'true' : 'false'" :aria-describedby="$errors->has('unit_id') ? $prefix.'-unit-id-error' : null">
        @forelse ($availableUnits as $unit)
            @php($mapping = $selectedProduct->productUnits->firstWhere('unit_id', $unit->id))
            <option value="{{ $unit->id }}">{{ $unit->name() }} ({{ $unit->code }})@if ($mapping && !$mapping->is_base) · {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($mapping->conversion_to_base) }} {{ $selectedProduct->baseUnit?->name() }}@endif</option>
        @empty
            <option value="">{{ __('inventory.select_product_first') }}</option>
        @endforelse
    </x-select-input>
    @error('unit_id') <p id="{{ $prefix }}-unit-id-error" role="alert" class="mt-1 text-danger text-sm">{{ $message }}</p> @enderror
</div>
