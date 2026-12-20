<?php

use Illuminate\Support\Facades\Password;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $email = '';

    /**
     * Send a password reset link to the provided email address.
     */
    public function sendPasswordResetLink(): void
    {
        $this->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        $status = Password::sendResetLink(
            $this->only('email')
        );

        if ($status != Password::RESET_LINK_SENT) {
            $this->addError('email', __($status));

            return;
        }

        $this->reset('email');

        session()->flash('status', __($status));
    }
}; ?>

<div>
    @php
        // Only malformed input needs a field error. Never identify which addresses have accounts.
        $requested = $errors->has('email')
            ? in_array($errors->first('email'), [__('passwords.user'), __('passwords.throttled')], true)
            : session('status') === __('passwords.sent');
        $invalid = ! $requested && $errors->has('email');
    @endphp

    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('Reset Password') }}</h1>

    {{-- The component clears the address on success. Keep a retry editable for every outcome. --}}
    <form wire:submit="sendPasswordResetLink" x-data="{ submittedEmail: '' }"
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $el.elements.email.focus()"
          x-on:submit.capture="submittedEmail = $el.elements.email.value"
          x-on:input.capture="submittedEmail = ''"
          x-effect="if (submittedEmail && !$wire.email) $wire.email = submittedEmail">
        <x-input-label for="email" :value="__('Email')" />
        <x-text-input wire:model="email" id="email" class="mt-1 block w-full" type="email" name="email"
                      required autocomplete="username" dir="ltr" autocapitalize="none" spellcheck="false"
                      :aria-invalid="$invalid ? 'true' : 'false'" :aria-describedby="$invalid ? 'email-error' : null" />
        @if ($invalid)
            <x-input-error id="email-error" :messages="$errors->get('email')" x-init="$el.closest('form').elements.email.focus()" />
        @endif

        <div role="status" class="text-sm leading-relaxed text-text-primary">
            @if ($requested)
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
