@props(['focus' => true, 'inlineFields' => [], 'summarizeFields' => [], 'quickCreateOpen' => false])
@php
    // Keep existing parent errors mounted so closing a modal restores the trigger's focus.
    $summary = collect($errors->getMessages())->except($inlineFields)
        ->reject(fn ($messages, $key) => $quickCreateOpen && str_starts_with($key, 'quick_'))
        // Keep a focusable summary. Field-specific instructions already appear beside these inputs.
        ->map(fn ($messages, $key) => count($messages) === 1 && \Illuminate\Support\Str::is($summarizeFields, $key)
            ? [__('platform.check_fields')] : $messages)
        ->flatten()->unique();
@endphp

@if ($summary->isNotEmpty())
    <div role="alert" tabindex="-1" data-form-attention
         @if ($focus) x-data x-init="$nextTick(() => requestAnimationFrame(() => { const form = $el.closest('[data-entry-form]') ?? $el.parentElement; const field = [...form.querySelectorAll('[aria-invalid=true]')].find(el => el.getClientRects().length && !el.disabled); (field ?? $el).focus(); (field ?? $el).scrollIntoView({ block: 'center', behavior: 'instant' }); }))" @endif
         {{ $attributes->class('rounded-control border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger') }}>
        <ul class="space-y-1">
            @foreach ($summary as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
