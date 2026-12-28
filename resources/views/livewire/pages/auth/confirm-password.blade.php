<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public string $password = '';

    /**
     * Confirm the current user's password.
     */
    public function confirmPassword(): void
    {
        $this->validate([
            'password' => ['required', 'string'],
        ]);

        if (! app(\App\Application\Platform\PlatformSessionProof::class)->confirmPassword(Auth::user(), $this->password)) {
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        session(['auth.password_confirmed_at' => time()]);

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: true);
    }
}; ?>

<div>
    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('auth.confirm_password') }}</h1>

    <form wire:submit="confirmPassword" x-data
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $el.elements.password.focus()">
        <x-input-label for="password" :value="__('Current Password')" />
        <x-password-input wire:model="password" id="password" class="mt-1 block" name="password" required autocomplete="current-password"
                          :aria-invalid="$errors->has('password') ? 'true' : 'false'"
                          :aria-describedby="$errors->has('password') ? 'password-error' : null" />
        <x-input-error id="password-error" :messages="$errors->get('password')" x-init="$el.closest('form').elements.password.focus()" />

        <x-primary-button wire:loading.attr="disabled" class="mt-5 w-full">
            {{ __('auth.continue') }}
        </x-primary-button>
    </form>
</div>
