@php
    $password = $prefix.'Password';
    $expires = $prefix.'Expires';
    $changing = $prefix === 'linkAccess';
@endphp
<div class="space-y-1">
    <x-input-label for="{{ $group }}-password" :value="$changing ? __('catalogs.new_password_label') : __('catalogs.password_optional')" />
    <x-password-input id="{{ $group }}-password" wire:model="{{ $password }}" minlength="8" maxlength="128" autocomplete="new-password"
        aria-invalid="{{ $errors->has($password) ? 'true' : 'false' }}"
        aria-describedby="{{ $group }}-password-help{{ $errors->has($password) ? ' '.$group.'-password-error' : '' }}" />
    <p id="{{ $group }}-password-help" class="text-sm text-text-secondary">
        {{ $changing ? __('catalog_workflow.keep_password') : __('catalog_workflow.open_password') }}
    </p>
    <x-input-error id="{{ $group }}-password-error" :messages="$errors->get($password)" />
</div>
<div class="min-w-0 space-y-1">
    <x-input-label for="{{ $group }}-expires" :value="__('catalogs.expiry_date')" />
    <x-text-input id="{{ $group }}-expires" type="date" dir="ltr" wire:model="{{ $expires }}" class="w-full min-w-0 tabular-nums"
        aria-invalid="{{ $errors->has($expires) ? 'true' : 'false' }}"
        aria-describedby="{{ $group }}-expires-help{{ $errors->has($expires) ? ' '.$group.'-expires-error' : '' }}" />
    <p id="{{ $group }}-expires-help" class="text-sm text-text-secondary">
        {{ __('catalog_workflow.valid_through', ['timezone' => $companyTimezone]) }}
    </p>
    <x-input-error id="{{ $group }}-expires-error" :messages="$errors->get($expires)" />
</div>
