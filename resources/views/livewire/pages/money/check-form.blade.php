<div class="min-w-0 space-y-6">
@include('livewire.pages.money.nav')
<h1 class="text-2xl font-bold">{{ __('money.'.($direction === 'incoming' ? 'receive_check' : 'issue_check')) }}</h1>
@if($checkRecorded)
    <x-card>
        <p role="status" class="font-semibold text-success">{{ __('money.check_recorded') }}</p>
        <a href="{{ route('money.checks.create', ['direction' => $direction]) }}"
            class="touch-action mt-3 inline-flex min-h-11 items-center gap-2 rounded-control border border-border-control bg-surface text-text-primary hover:bg-surface-soft">
            {{ __('money.record_another_check') }}
        </a>
    </x-card>
@else
<form wire:submit="save" class="rounded-card border border-border bg-surface p-4 sm:p-6 space-y-5">
@php($summaryErrors = collect($errors->getMessages())->reject(fn ($messages, $key) => str_starts_with($key, 'allocations.'))->flatten())
@if($summaryErrors->isNotEmpty())
<div role="alert" class="rounded-control border border-danger/20 bg-danger-bg p-3 text-sm text-danger">
    @foreach($summaryErrors as $error)<p>{{ $error }}</p>@endforeach
    @if($recordedCheckUrl !== null)
        <a href="{{ $recordedCheckUrl }}" class="inline-flex min-h-11 items-center rounded-control underline focus-visible:ring-2 focus-visible:ring-primary">{{ __('money.view_recorded_check') }}</a>
    @elseif($errors->has('checkRetryConflict'))
        <p>{{ __('money.check_retry_verify_before_resubmitting') }}</p>
    @endif
</div>
@endif
<div class="grid gap-4 sm:grid-cols-2">
<label class="text-sm space-y-1">
<span>{{ __('money.party') }}</span>
<select wire:model.live="partyId" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary">
<option value="">{{ __('money.select_party') }}</option>@foreach($parties as $party)<option value="{{ $party->id }}">{{ $party->displayName() }}</option>@endforeach</select>
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.check_number') }}</span>
<input type="text" wire:model="number" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.bank_name') }}</span>
<input type="text" wire:model="bankName" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.drawer') }}</span>
<input type="text" wire:model="drawer" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.date') }}</span>
<input type="date" wire:model="date" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.due_date') }}</span>
<input type="date" wire:model="dueDate" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<label class="text-sm space-y-1">
<span>{{ __('money.currency') }}</span>
<select wire:model.live="currency" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary">@foreach($currencies as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach</select>
</label>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.amount') }}</span>
<input type="text" wire:model="amount" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary" inputmode="decimal" dir="ltr">
</label>
@if ($currency !== $baseCurrency)
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.rate') }}</span>
<input type="text" wire:model="rate" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary" inputmode="decimal" dir="ltr">
</label>
            @endif@if($direction === 'outgoing')<label class="text-sm space-y-1">
<span>{{ __('money.drawn_bank') }}</span>
<select wire:model="bankId" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary">
<option value="">{{ __('money.select_account') }}</option>@foreach($banks as $bank)<option value="{{ $bank->id }}">{{ $bank->displayName() }}</option>@endforeach</select>
</label>@endif</div>
<section class="space-y-3">
<h2 class="font-bold">{{ __('money.allocations') }}</h2>
<p class="text-xs text-text-secondary">{{ __('money.allocation_help') }}</p>@foreach($targets as $target)
@php($sameCurrency = $target['currency'] === $currency)
@php($documentError = 'allocations.'.$target['id'].'.document')
@php($paymentError = 'allocations.'.$target['id'].'.payment')
<div class="grid items-end gap-3 border-b border-border py-3 {{ $sameCurrency ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}" wire:key="target-{{ $target['id'] }}-{{ $currency }}">
<div>
<bdi>{{ $target['number'] }}</bdi>
<p class="text-xs">{{ __('money.outstanding') }}: <bdi dir="ltr" class="font-mono tabular-nums font-semibold">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($target['outstanding']) }} {{ $target['currency'] }}</bdi>
</p>
</div>
<div class="text-sm space-y-1">
<label for="check-allocation-{{ $target['id'] }}-document">{{ __('money.apply_document') }} (<bdi dir="ltr">{{ $target['currency'] }}</bdi>)</label>
<input id="check-allocation-{{ $target['id'] }}-document" wire:model="allocations.{{ $target['id'] }}.document" @error($documentError) aria-invalid="true" aria-describedby="check-allocation-{{ $target['id'] }}-document-error" @enderror inputmode="decimal" dir="ltr" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary">
@error($documentError)<p id="check-allocation-{{ $target['id'] }}-document-error" class="text-sm text-danger" role="alert">{{ $message }}</p>@enderror
</div>
@if (! $sameCurrency)
<div class="text-sm space-y-1">
<label for="check-allocation-{{ $target['id'] }}-payment">{{ __('money.use_payment') }} (<bdi dir="ltr">{{ $currency }}</bdi>)</label>
<input id="check-allocation-{{ $target['id'] }}-payment" wire:model="allocations.{{ $target['id'] }}.payment" @error($paymentError) aria-invalid="true" aria-describedby="check-allocation-{{ $target['id'] }}-payment-error" @enderror inputmode="decimal" dir="ltr" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-primary">
@error($paymentError)<p id="check-allocation-{{ $target['id'] }}-payment-error" class="text-sm text-danger" role="alert">{{ $message }}</p>@enderror
</div>
@endif
</div>@endforeach</section>
<label class="block min-w-0 text-sm space-y-1">
<span>{{ __('money.notes') }}</span>
<input type="text" wire:model="notes" class="w-full min-w-0 min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-canvas px-3 text-base lg:text-sm focus:border-primary focus:ring-primary" >
</label>
<div class="flex justify-end pt-2 border-t border-border">
<button type="submit" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 inline-flex justify-center items-center rounded-control bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover focus:ring-2 focus:ring-primary focus:ring-offset-2 cursor-pointer">{{ __('money.'.($direction === 'incoming' ? 'receive_check' : 'issue_check')) }}</button>
</div>
</form>
@endif
</div>
