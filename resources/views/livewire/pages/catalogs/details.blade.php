<x-card class="space-y-3">
    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_minmax(12rem,0.6fr)]">
        @foreach(['ar', 'en'] as $lang)
            @php($field = 'headers.name_'.$lang)
            <div class="min-w-0 space-y-1">
                <x-input-label for="catalog-name-{{ $lang }}">
                    {{ __('catalogs.name_'.$lang) }}
                    @if($lang === 'ar') <span class="text-danger">*</span> @endif
                </x-input-label>
                <x-text-input id="catalog-name-{{ $lang }}" class="w-full" wire:model.live.debounce.400ms="{{ $field }}"
                    dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}" maxlength="160" :required="$lang === 'ar'" :disabled="! $canManage"
                    aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}"
                    :aria-describedby="$errors->has($field) ? 'catalog-name-'.$lang.'-error' : null" />
                <x-input-error id="catalog-name-{{ $lang }}-error" :messages="$errors->get($field)" />
            </div>
        @endforeach
        <div class="min-w-0 space-y-1">
            <x-input-label for="catalog-locale" :value="__('catalogs.default_locale')" />
            <x-select-input id="catalog-locale" wire:model.live="headers.locale" :disabled="! $canManage" class="w-full">
                <option value="ar">{{ __('catalogs.locale_ar') }}</option>
                <option value="en">{{ __('catalogs.locale_en') }}</option>
            </x-select-input>
        </div>
    </div>
    <details @if(filled($headers['description_ar']) || filled($headers['description_en']) || $errors->has('headers.description_*')) open @endif>
        <summary class="cursor-pointer py-3 text-sm font-semibold text-primary hover:underline">{{ __('catalog_workflow.description') }}</summary>
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach(['ar', 'en'] as $lang)
                @php($field = 'headers.description_'.$lang)
                <div class="space-y-1">
                    <x-input-label for="catalog-desc-{{ $lang }}" :value="__('catalogs.description_'.$lang)" />
                    <x-textarea-input id="catalog-desc-{{ $lang }}" class="w-full" wire:model.live.debounce.400ms="{{ $field }}"
                        dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}" maxlength="2000" rows="2" :disabled="! $canManage"
                        aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}"
                        :aria-describedby="$errors->has($field) ? 'catalog-desc-'.$lang.'-error' : null" />
                    <x-input-error id="catalog-desc-{{ $lang }}-error" :messages="$errors->get($field)" />
                </div>
            @endforeach
        </div>
    </details>
    <fieldset class="min-w-0 border-t border-border">
        <legend class="pe-3 font-bold">{{ __('catalog_workflow.visibility') }}</legend>
        <div class="flex flex-wrap gap-x-5">
            @foreach(['images', 'sku', 'description', 'prices'] as $option)
                @continue($option === 'prices' && ! $canShowPrices)
                <label class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium" for="catalog-show-{{ $option }}">
                    <x-checkbox id="catalog-show-{{ $option }}" wire:model.live="headers.show_{{ $option }}" :disabled="! $canManage" />
                    {{ __('catalogs.show_'.$option) }}
                </label>
            @endforeach
        </div>
        @if($headers['show_images'])
            <p class="text-sm text-text-secondary">{{ __('catalog_workflow.photos') }}</p>
        @endif
    </fieldset>
    @if($priced)
        <div class="grid gap-3 sm:grid-cols-[minmax(10rem,1fr)_2fr]">
            <div class="min-w-0 space-y-1">
                <x-input-label for="catalog-currency" :value="__('catalogs.currency')" />
                <x-select-input id="catalog-currency" wire:model.live="headers.currency_code" :disabled="! $canManage"
                    class="w-full" aria-invalid="{{ $errors->has('headers.currency_code') ? 'true' : 'false' }}"
                    :aria-describedby="$errors->has('headers.currency_code') ? 'catalog-currency-error' : null">
                    <option value="">{{ __('catalogs.select_currency') }}</option>
                    @foreach($currencies as $code)
                        <option dir="ltr" value="{{ $code }}">{{ $code }}</option>
                    @endforeach
                </x-select-input>
                <x-input-error id="catalog-currency-error" :messages="$errors->get('headers.currency_code')" />
            </div>
            <div class="min-w-0 space-y-1">
                <x-input-label for="catalog-tax-basis" :value="__('catalog_workflow.tax')" />
                <x-text-input id="catalog-tax-basis" wire:model.live.debounce.400ms="headers.tax_basis" :disabled="! $canManage"
                    maxlength="160" class="w-full" :placeholder="__('catalogs.tax_basis_placeholder')"
                    aria-invalid="{{ $errors->has('headers.tax_basis') ? 'true' : 'false' }}"
                    :aria-describedby="$errors->has('headers.tax_basis') ? 'catalog-tax-basis-error' : null" />
                <x-input-error id="catalog-tax-basis-error" :messages="$errors->get('headers.tax_basis')" />
            </div>
        </div>
        <p class="text-sm text-text-secondary">{{ __('catalog_workflow.prices') }}</p>
    @endif
</x-card>
