@if($this->reversalReview)
<x-dialog-shell data-pwa-protect :title="__('standalone.title')" close-action="closeReversalReview" save-target="confirmReversalReview"
                max-width="max-w-3xl scroll-pt-28 [@media(min-height:28rem)]:[&>div:first-child]:sticky [&>div:first-child]:top-[-1.3rem] [&>div:first-child]:z-10">
    @if($this->reversalReview['reversed'])
        <p x-ref="firstInput" role="status" tabindex="-1" class="mt-3 text-sm text-text-primary">{{ __('standalone.already_reversed') }}</p>
    @else
        <p x-ref="firstInput" tabindex="-1" class="mt-3 text-sm text-text-secondary">{{ __('standalone.effect_'.$this->reversalReview['kind']) }}</p>
        @error('review')<p role="alert" tabindex="-1" x-init="$nextTick(() => $el.focus())" class="text-sm text-danger">{{ $message }}</p>@enderror
        @if($this->reversalReview['blocked'] && $errors->first('review') !== __('standalone.blocked'))
            <p role="alert" class="text-sm text-danger">{{ __($this->reversalReview['kind'] === 'salary' ? 'payroll.cannot_reverse_entry_has_payments' : 'standalone.blocked') }}</p>
        @endif
    @endif
    @include('partials.reversal-review-rows', ['rows' => $this->reversalReview['rows'], 'kind' => $this->reversalReview['kind'], 'blocked' => $this->reversalReview['blocked']])
    @if($this->reversalReview['blocked'])
        @if(!$this->reversalReview['reversed'] && $this->reversalReview['recovery'])
            <a class="touch-action inline-flex min-h-11 items-center text-primary underline" href="{{ $this->reversalReview['recovery'] }}">{{ __('money.check') }}</a>
        @endif
        <div class="flex justify-end">
            <x-secondary-button type="button" x-on:click="dismiss()" wire:loading.attr="disabled" wire:target="closeReversalReview">{{ __('workflow.close') }}</x-secondary-button>
        </div>
    @else
        <form wire:submit="confirmReversalReview" class="space-y-2" x-data @submit="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())">
            @if(in_array($this->reversalReview['kind'], ['expense','advance','salary','salary_payment']))
                <label class="block text-sm space-y-1" for="review-date">{{ __('money.date') }}</label>
                <x-text-input id="review-date" type="date" dir="ltr" class="w-full" :aria-invalid="$errors->has('reversalDate') ? 'true' : null" :aria-describedby="$errors->has('reversalDate') ? 'review-date-error' : null" wire:model="reversalDate" required />
                @error('reversalDate')<span x-init="$nextTick(() => document.getElementById('review-date')?.focus())"></span><p id="review-date-error" role="alert" class="text-sm text-danger">{{ $message }}</p>@enderror
            @endif
            @php
                $kind = $this->reversalReview['kind'];
                $reasonRequired = in_array($kind, ['customer', 'expense', 'advance', 'salary', 'salary_payment'], true);
                $reasonField = $kind === 'transfer' ? 'reason' : 'reversalReason';
            @endphp
            <label class="block text-sm space-y-1" for="review-reason">{{ __($reasonRequired ? 'money.required_reason' : 'money.reason') }}</label>
            <x-text-input id="review-reason" dir="auto" class="w-full" :required="$reasonRequired" :minlength="$kind === 'customer' ? 3 : null"
                          :maxlength="in_array($kind, ['customer', 'vendor'], true) ? 255 : 500" wire:model="{{ $reasonField }}"
                          :aria-invalid="$errors->has($reasonField) ? 'true' : null"
                          :aria-describedby="$errors->has($reasonField) ? 'review-reason-error' : null" />
            @foreach([$reasonField, 'reversal', 'transfer'] as $field)
                @error($field)
                    <p @if($field === $reasonField) id="review-reason-error" @endif role="alert" class="text-sm text-danger"
                       x-init="$nextTick(() => document.getElementById('review-reason')?.focus())">{{ $message }}</p>
                @enderror
            @endforeach
            <div class="flex flex-wrap items-center justify-end gap-2 pt-2">
                <x-secondary-button type="button" x-on:click="dismiss()" wire:loading.attr="disabled" wire:target="closeReversalReview,confirmReversalReview">{{ __('workflow.cancel') }}</x-secondary-button>
                <x-danger-button type="submit" wire:loading.attr="disabled" wire:target="closeReversalReview,confirmReversalReview" class="min-h-11">{{ __('standalone.confirm') }}</x-danger-button>
            </div>
        </form>
    @endif
</x-dialog-shell>
@endif
