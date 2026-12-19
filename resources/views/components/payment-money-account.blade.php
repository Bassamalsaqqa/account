@props(['id', 'accounts', 'selected', 'label', 'placeholder'])

<div>
    <label for="{{ $id }}" class="block text-sm font-semibold text-text-primary mb-1.5">
        {{ $label }} <span class="text-danger">*</span>
    </label>
    <select id="{{ $id }}"
            wire:model.live="money_account_id"
            @error('money_account_id') aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror
            required
            class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
            :disabled="documentBusy || saving">
        <option value="">{{ $placeholder }}</option>
        @foreach ($accounts as $account)
            <option value="{{ $account->id }}" wire:key="{{ $id }}-{{ $account->id }}" @selected($selected === $account->id)>{{ $account->displayName() }} ({{ $account->currency_code }})</option>
        @endforeach
    </select>
    @error('money_account_id') <span id="{{ $id }}-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
</div>
