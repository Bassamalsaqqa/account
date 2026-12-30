@extends('layouts.platform')

@php
    $canBrowse = in_array('company.read', request()->attributes->get('platform_permissions', []), true);
    $options = [
        'base_currency_code' => ['ILS' => 'ILS', 'USD' => 'USD', 'JOD' => 'JOD'],
        'default_locale' => ['ar' => __('platform.language_ar'), 'en' => __('platform.language_en')],
        'timezone' => ['Asia/Hebron' => 'Asia/Hebron', 'Asia/Gaza' => 'Asia/Gaza', 'Asia/Amman' => 'Asia/Amman'],
    ];
    $labels = ['base_currency_code' => 'currency', 'default_locale' => 'locale', 'timezone' => 'timezone'];
@endphp

@section('breadcrumb')
    @if($canBrowse)
        <span class="text-border-strong">/</span>
        <a href="{{ route('platform.index') }}" class="hover:text-primary text-text-secondary font-semibold">{{ __('platform.companies') }}</a>
    @endif
    <span class="text-border-strong">/</span>
    <span class="text-text-primary font-semibold">{{ __('platform.create') }}</span>
@endsection

@section('content')
<div class="max-w-4xl mx-auto space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h1 class="text-xl sm:text-2xl font-bold">{{ __('platform.create') }}</h1>
        @if($canBrowse)
            <a href="{{ route('platform.index') }}" class="inline-flex min-h-11 lg:min-h-9.5 items-center gap-1.5 text-sm font-semibold text-text-secondary hover:text-primary">
                <x-icon name="chevron" class="size-4 rtl:rotate-180" />
                {{ __('platform.back') }}
            </a>
        @endif
    </div>

    @if($errors->any())
        <div role="alert" tabindex="-1" autofocus class="scroll-mt-20 rounded-card border border-danger/20 bg-danger-bg p-4 text-sm text-danger">
            <p class="font-bold">{{ __('platform.check_fields') }}</p>
            <ul class="list-disc list-inside">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST"
          action="{{ route('platform.companies.store') }}"
          class="platform-provision rounded-card bg-surface p-4 sm:p-5"
          x-data="{ review: false, saving: false, summary: {}, dirty: false }"
          @input="dirty = true"
          @change="dirty = true"
          @native-submit-restored="saving = false"
          @submit="if (!review || saving) { $event.preventDefault() } else { saving = true }"
          @beforeunload.window="if (dirty && !saving) { $event.preventDefault(); $event.returnValue = '' }">
        @csrf
        <input type="hidden" name="request_key" value="{{ is_string(old('request_key')) ? old('request_key') : $requestKey }}">

        <div class="space-y-5" x-show="!review">
            <fieldset class="min-w-0 space-y-4">
                <legend class="font-bold text-lg">{{ __('platform.company_details') }}</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach(['name_ar', 'name_en'] as $field)
                        <div class="min-w-0">
                            <x-input-label :for="$field" :value="__('platform.'.$field)" class="mb-1" />
                            <x-text-input x-ref="{{ $field }}" :id="$field" :name="$field" type="text" dir="auto"
                                          :required="$field === 'name_ar'" maxlength="255" class="w-full"
                                          :value="is_string(old($field)) ? old($field) : ''"
                                          :aria-invalid="$errors->has($field) ? 'true' : null"
                                          :aria-describedby="$errors->has($field) ? $field.'-error' : null" />
                            <x-input-error id="{{ $field }}-error" :messages="$errors->get($field)" />
                        </div>
                    @endforeach
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    @foreach($options as $field => $choices)
                        <div class="min-w-0">
                            <x-input-label :for="$field" :value="__('platform.'.$labels[$field])" class="mb-1" />
                            <x-select-input x-ref="{{ $field }}" :id="$field" :name="$field" required class="w-full"
                                            :dir="$field === 'default_locale' ? null : 'ltr'"
                                            :aria-invalid="$errors->has($field) ? 'true' : null"
                                            :aria-describedby="$errors->has($field) ? $field.'-error' : null">
                                @foreach($choices as $value => $label)
                                    <option value="{{ $value }}" @selected(old($field, array_key_first($choices)) === $value)>{{ $label }}</option>
                                @endforeach
                            </x-select-input>
                            <x-input-error id="{{ $field }}-error" :messages="$errors->get($field)" />
                        </div>
                    @endforeach
                </div>
            </fieldset>

            <fieldset class="min-w-0">
                <legend class="font-bold text-lg">{{ __('platform.owner_account') }}</legend>
                <p class="mt-1 mb-3 text-sm text-text-secondary">{{ __('platform.owner_help') }}</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach(['owner_name', 'owner_email', 'password', 'password_confirmation'] as $field)
                        <div class="min-w-0">
                            <x-input-label :for="$field" :value="__('platform.'.$field)" class="mb-1" />
                            @if(str_starts_with($field, 'password'))
                                <x-password-input x-ref="{{ $field }}" :id="$field" :name="$field" required
                                                  minlength="8" maxlength="255" autocomplete="new-password"
                                                  :aria-invalid="$errors->has($field) ? 'true' : null"
                                                  :aria-describedby="$errors->has($field) ? $field.'-error' : null" />
                            @else
                                <x-text-input x-ref="{{ $field }}" :id="$field" :name="$field" required
                                              :type="$field === 'owner_email' ? 'email' : 'text'"
                                              :dir="$field === 'owner_email' ? 'ltr' : 'auto'"
                                              :value="is_string(old($field)) ? old($field) : ''"
                                              maxlength="255" class="w-full"
                                              :aria-invalid="$errors->has($field) ? 'true' : null"
                                              :aria-describedby="$errors->has($field) ? $field.'-error' : null" />
                            @endif
                            <x-input-error id="{{ $field }}-error" :messages="$errors->get($field)" />
                        </div>
                    @endforeach
                </div>
            </fieldset>

            <div class="platform-provision-actions flex items-center justify-end pt-4">
                <button type="button"
                        class="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-primary px-6 text-sm font-semibold text-white hover:bg-primary-hover transition-colors cursor-pointer"
                        @click="if ($el.form.reportValidity()) { summary = Object.fromEntries(['name_ar', 'name_en', 'base_currency_code', 'default_locale', 'timezone', 'owner_name', 'owner_email'].map(field => [field, $refs[field].value])); review = true; $nextTick(() => requestAnimationFrame(() => $refs.reviewHeading.focus())) }">
                    <span>{{ __('platform.review') }}</span>
                    <x-icon name="arrow-right" class="size-4 rtl:rotate-180" />
                </button>
            </div>
        </div>

        <!-- Read-Only Review Confirmation Step -->
        <section x-show="review" x-cloak class="space-y-6">
            <div>
                <h2 x-ref="reviewHeading" tabindex="-1" class="scroll-mt-20 text-lg font-bold text-text-primary">
                    {{ __('platform.review') }}
                </h2>
                <p class="text-sm text-text-secondary mt-1 leading-relaxed">
                    {{ __('platform.create_help') }}
                </p>
            </div>

            <div class="border-y border-border py-4">
                <dl class="grid gap-5 sm:grid-cols-2 text-sm">
                    @foreach(['name_ar' => 'name_ar', 'name_en' => 'name_en', 'base_currency_code' => 'currency', 'default_locale' => 'locale', 'timezone' => 'timezone', 'owner_name' => 'owner_name', 'owner_email' => 'owner_email'] as $field => $label)
                        <div class="min-w-0">
                            <dt class="text-sm text-text-secondary mb-1">
                                {{ __('platform.'.$label) }}
                            </dt>
                            <dd class="font-semibold text-text-primary wrap-anywhere" x-text="summary.{{ $field }}" @if($field === 'owner_email' || $field === 'base_currency_code' || $field === 'timezone') dir="ltr" @endif></dd>
                        </div>
                    @endforeach
                </dl>
            </div>

            <div class="platform-provision-actions flex flex-wrap items-center justify-end gap-3 pt-2">
                <button type="button"
                        class="inline-flex min-h-11 items-center justify-center rounded-control border border-border bg-surface px-5 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer"
                        @click="review = false; $nextTick(() => requestAnimationFrame(() => $refs.name_ar.focus()))"
                        :disabled="saving">
                    {{ __('platform.edit') }}
                </button>
                {{-- Keep the submit control out of the editable form until review, including for implicit Enter. --}}
                <template x-if="review">
                    <button type="submit"
                            class="inline-flex min-h-11 items-center justify-center rounded-control bg-primary px-5 py-2 text-sm font-semibold text-white hover:bg-primary-hover cursor-pointer disabled:opacity-50"
                            :disabled="saving">
                        {{ __('platform.confirm') }}
                    </button>
                </template>
            </div>
        </section>

        <noscript>
            <p class="mt-4 text-sm text-warning font-semibold">{{ __('platform.javascript_required') }}</p>
        </noscript>
    </form>
</div>
@endsection
