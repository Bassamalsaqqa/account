<?php

use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component {};
?>

<div>
    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('Log in') }}</h1>
    <x-auth-session-status role="status" class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('login.store') }}" x-data
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) ($el.querySelector('[aria-invalid=true]') ?? $el.elements.email).focus()">
        @csrf

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="mt-1 block w-full" type="email" name="email" :value="old('email')"
                          required autocomplete="username" dir="ltr" autocapitalize="none" spellcheck="false"
                          :aria-invalid="$errors->has('email') ? 'true' : 'false'"
                          :aria-describedby="$errors->has('email') ? 'email-error' : null" />
            <x-input-error id="email-error" :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />
            <x-password-input id="password" class="mt-1 block" name="password" required autocomplete="current-password"
                              :aria-invalid="$errors->has('password') ? 'true' : 'false'"
                              :aria-describedby="$errors->has('password') ? 'password-error' : null" />
            <x-input-error id="password-error" :messages="$errors->get('password')" class="mt-2" />
        </div>

        <label for="remember" class="my-2 inline-flex min-h-11 cursor-pointer items-center gap-2 text-sm text-text-secondary">
            <x-checkbox id="remember" name="remember" value="1" :checked="old('remember') === '1'" />
            {{ __('auth.remember_device') }}
        </label>

        <x-primary-button class="w-full">{{ __('Log in') }}</x-primary-button>
    </form>

    @if (Route::has('password.request'))
        <div class="mt-2 text-center">
            <a class="inline-flex min-h-11 items-center rounded-control text-sm font-semibold text-primary underline underline-offset-4 hover:text-primary-hover" href="{{ route('password.request') }}">
                {{ __('Forgot your password?') }}
            </a>
        </div>
    @endif
</div>
