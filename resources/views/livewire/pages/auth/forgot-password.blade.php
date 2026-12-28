<?php

use Illuminate\Support\Facades\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    public function sendPasswordResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        // Let the broker enforce its own throttle. Unknown addresses and
        // throttled requests receive the same public acknowledgement.
        Password::sendResetLink($this->only('email'));
        session()->flash('status', __('passwords.sent'));
    }
}; ?>

<div>
    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('Reset Password') }}</h1>

    <form wire:submit="sendPasswordResetLink" x-data
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $el.elements.email.focus()">
        <x-input-label for="email" :value="__('Email')" />
        <x-text-input wire:model="email" id="email" class="mt-1 block w-full" type="email" name="email"
                      required autocomplete="username" dir="ltr" autocapitalize="none" spellcheck="false"
                      :aria-invalid="$errors->has('email') ? 'true' : 'false'" :aria-describedby="$errors->has('email') ? 'email-error' : null" />
        <x-input-error id="email-error" :messages="$errors->get('email')" x-init="$el.closest('form').elements.email.focus()" />

        <div role="status" class="text-sm leading-relaxed text-text-primary">
            @if (! $errors->has('email') && session('status') === __('passwords.sent'))
                <p class="mt-3">{{ __('passwords.sent') }}</p>
            @endif
        </div>

        <x-primary-button wire:loading.attr="disabled" class="mt-5 w-full whitespace-normal!">
            {{ __('auth.send_link') }}
        </x-primary-button>
    </form>

    <div class="mt-2 text-center">
        <a class="inline-flex min-h-11 items-center rounded-control text-sm font-semibold text-primary underline underline-offset-4 hover:text-primary-hover" href="{{ route('login') }}">
            {{ __('auth.back_to_login') }}
        </a>
    </div>
</div>
