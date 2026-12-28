@php
    $id = $item['product_id'];
    $meta = $selectedProductsMeta[$id] ?? [];
    $name = \App\Services\Sales\DocumentDescription::choose(null, $meta['name_ar'] ?? null, $meta['name_en'] ?? null, $locale);
    $units = $selectableUnitsByProduct[$id] ?? [];
    $images = $selectableImagesByProduct[$id] ?? [];
    $image = collect($images)->firstWhere('id', $item['image_id']);
    $missingImage = filled($item['image_id']) && ! $image;
    $missingUnit = ! in_array((int) $item['unit_id'], array_column($units, 'id'), true);
    $prefix = 'catalog-item-'.$id;
    $key = 'items.'.$idx;
@endphp
<li wire:key="{{ $prefix }}-{{ $idx }}" id="{{ $prefix }}" tabindex="-1" class="scroll-mt-24 space-y-2 py-3">
    <div class="flex flex-wrap items-center gap-2">
        @if($headers['show_images'] && $image)
            <img src="{{ $image['thumbnail'] }}" alt="" loading="lazy" class="size-12 rounded-control border border-border object-contain">
        @endif
        <div class="min-w-0 flex-1 basis-28 wrap-anywhere">
            <h3 class="font-semibold">
                <bdi dir="ltr" class="font-mono text-sm text-text-secondary tabular-nums">{{ $idx + 1 }}.</bdi>
                <bdi>{{ $name }}</bdi>
            </h3>
            @unless($meta['active'] ?? false)
                <p class="text-sm font-semibold text-danger">{{ __('catalog_workflow.unavailable_product') }}</p>
            @endunless
            <bdi dir="ltr" class="font-mono text-sm text-text-secondary tabular-nums">{{ $meta['sku'] ?? '' }}</bdi>
        </div>
        @if($canManage)
            <div class="flex min-w-0 flex-wrap gap-1">
                @foreach(['up', 'down', 'remove'] as $action)
                    @php
                        $method = match ($action) { 'up' => 'moveItemUp', 'down' => 'moveItemDown', default => 'removeItem' };
                        $label = __($action === 'remove' ? 'catalogs.remove' : 'catalogs.move_'.$action);
                    @endphp
                    <button type="button" wire:click="{{ $method }}({{ $idx }})" wire:loading.attr="disabled"
                        @disabled(($action === 'up' && $idx === 0) || ($action === 'down' && $idx === count($items) - 1))
                        title="{{ $label }}" aria-label="{{ $label }} · {{ $name }}"
                        class="inline-flex min-w-[44px] cursor-pointer items-center justify-center rounded-control hover:bg-surface-soft {{ $action === 'remove' ? 'text-danger' : 'text-text-secondary' }}">
                        <x-icon :name="$action === 'remove' ? 'trash' : 'chevron-down'" class="size-5 {{ $action === 'up' ? 'rotate-180' : '' }}" />
                    </button>
                @endforeach
            </div>
        @endif
    </div>
    <div class="grid gap-3 {{ $priced ? 'sm:grid-cols-2' : '' }}">
        <div class="min-w-0 space-y-1">
            <x-input-label for="{{ $prefix }}-unit" :value="__('catalogs.unit')" />
            <x-select-input id="{{ $prefix }}-unit" class="w-full" wire:model.live="{{ $key }}.unit_id" :disabled="! $canManage"
                aria-invalid="{{ $missingUnit || $errors->has($key.'.unit_id') ? 'true' : 'false' }}"
                :aria-describedby="$missingUnit || $errors->has($key.'.unit_id') ? $prefix.'-unit-error' : null">
                @if($missingUnit)
                    <option value="{{ $item['unit_id'] }}" disabled>{{ __('catalog_workflow.unit_unavailable') }}</option>
                @endif
                @foreach($units as $unit)
                    <option value="{{ $unit['id'] }}">{{ $unit['name_'.$locale] ?: $unit['name_ar'] }}</option>
                @endforeach
            </x-select-input>
            <x-input-error id="{{ $prefix }}-unit-error" :messages="$missingUnit ? [__('catalog_workflow.unit_unavailable')] : $errors->get($key.'.unit_id')" />
        </div>
        @if($priced)
            <div class="min-w-0 space-y-1">
                <x-input-label for="{{ $prefix }}-price">
                    {{ __('catalogs.custom_price') }} <bdi dir="ltr">{{ $headers['currency_code'] }}</bdi>
                </x-input-label>
                <x-text-input id="{{ $prefix }}-price" class="w-full font-mono tabular-nums" wire:model.live.debounce.400ms="{{ $key }}.custom_price"
                    type="text" inputmode="decimal" dir="ltr" :disabled="! $canManage" :placeholder="__('catalogs.price_on_request_short')"
                    aria-invalid="{{ $errors->has($key.'.custom_price') ? 'true' : 'false' }}"
                    :aria-describedby="$errors->has($key.'.custom_price') ? $prefix.'-price-error' : null" />
                <x-input-error id="{{ $prefix }}-price-error" :messages="$errors->get($key.'.custom_price')" />
            </div>
        @endif
    </div>
    <details @if($missingImage || $errors->has($key.'.name_*') || $errors->has($key.'.description_*') || $errors->has($key.'.image_id')) open @endif>
        <summary class="cursor-pointer py-3 text-sm font-semibold text-primary hover:underline">{{ __('catalog_workflow.customize') }}</summary>
        <div class="grid gap-3 sm:grid-cols-2">
            @if(($headers['show_images'] && $images) || $missingImage)
                <div class="min-w-0 space-y-1 sm:col-span-2">
                    <x-input-label for="{{ $prefix }}-image" :value="__('catalogs.image')" />
                    <x-select-input id="{{ $prefix }}-image" class="w-full" wire:model.live="{{ $key }}.image_id" :disabled="! $canManage"
                        aria-invalid="{{ $missingImage || $errors->has($key.'.image_id') ? 'true' : 'false' }}"
                        :aria-describedby="$missingImage || $errors->has($key.'.image_id') ? $prefix.'-image-error' : null">
                        <option value="">{{ __('catalogs.no_image') }}</option>
                        @if($missingImage)
                            <option value="{{ $item['image_id'] }}" disabled>{{ __('catalog_workflow.image_unavailable') }}</option>
                        @endif
                        @foreach($images as $choice)
                            <option value="{{ $choice['id'] }}">{{ __('catalogs.image') }} {{ $loop->iteration }}</option>
                        @endforeach
                    </x-select-input>
                    <x-input-error id="{{ $prefix }}-image-error" :messages="$missingImage ? [__('catalog_workflow.image_unavailable')] : $errors->get($key.'.image_id')" />
                </div>
            @endif
            @foreach(['ar', 'en'] as $lang)
                @php($field = $key.'.name_'.$lang)
                <div class="min-w-0 space-y-1">
                    <x-input-label for="{{ $prefix }}-name-{{ $lang }}" :value="__('catalogs.custom_name_'.$lang)" />
                    <x-text-input id="{{ $prefix }}-name-{{ $lang }}" class="w-full" wire:model.live.debounce.400ms="{{ $field }}"
                        maxlength="160" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}" :disabled="! $canManage" :placeholder="__('catalogs.default_from_product')"
                        aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}" :aria-describedby="$errors->has($field) ? $prefix.'-name-'.$lang.'-error' : null" />
                    <x-input-error id="{{ $prefix }}-name-{{ $lang }}-error" :messages="$errors->get($field)" />
                </div>
            @endforeach
            @if($headers['show_description'])
                @foreach(['ar', 'en'] as $lang)
                    @php($field = $key.'.description_'.$lang)
                    <div class="min-w-0 space-y-1">
                        <x-input-label for="{{ $prefix }}-desc-{{ $lang }}" :value="__('catalogs.custom_description_'.$lang)" />
                        <x-textarea-input id="{{ $prefix }}-desc-{{ $lang }}" class="w-full" wire:model.live.debounce.400ms="{{ $field }}"
                            maxlength="2000" rows="2" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}" :disabled="! $canManage" :placeholder="__('catalogs.default_from_product')"
                            aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}" :aria-describedby="$errors->has($field) ? $prefix.'-desc-'.$lang.'-error' : null" />
                        <x-input-error id="{{ $prefix }}-desc-{{ $lang }}-error" :messages="$errors->get($field)" />
                    </div>
                @endforeach
            @endif
        </div>
    </details>
</li>
