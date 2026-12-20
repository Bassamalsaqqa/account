<?php

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    #[Locked]
    public string $token = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    /**
     * Mount the component.
     */
    public function mount(string $token): void
    {
        $this->token = $token;

        $this->email = request()->string('email');
    }

    /**
     * Reset the password for the given user.
     */
    public function resetPassword(): void
    {
        $this->validate([
            'token' => ['required'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
        ]);

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        $status = Password::reset(
            $this->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) {
                $user->forceFill([
                    'password' => Hash::make($this->password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status != Password::PASSWORD_RESET) {
            $this->addError('email', __($status));

            return;
        }

        Session::flash('status', __($status));

        $this->redirectRoute('login', navigate: true);
    }
}; ?>

<div>
    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('Reset Password') }}</h1>

    <form wire:submit="resetPassword" x-data
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $nextTick(() => ($wire.email ? $el.elements.password : $el.elements.email).focus())">
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input wire:model="email" id="email" class="mt-1 block w-full" type="email" name="email"
                          required autocomplete="username" dir="ltr" autocapitalize="none" spellcheck="false"
                          :aria-invalid="$errors->has('email') ? 'true' : 'false'"
                          :aria-describedby="$errors->has('email') ? 'email-error' : null" />
            <x-input-error id="email-error" :messages="$errors->get('email')" x-init="$el.closest('form').elements.email.focus()" />
        </div>

        <div class="mt-4">
            <x-input-label for="password" :value="__('New Password')" />
            <x-password-input wire:model="password" id="password" class="mt-1 block" name="password" required autocomplete="new-password"
                              :aria-invalid="$errors->has('password') ? 'true' : 'false'"
                              :aria-describedby="$errors->has('password') ? 'password-error' : null" />
            <x-input-error id="password-error" :messages="$errors->get('password')"
                           x-init="$el.closest('form').querySelector('[aria-invalid=true]')?.focus()" />
        </div>

        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />
            <x-password-input wire:model="password_confirmation" id="password_confirmation" class="mt-1 block"
                              name="password_confirmation" required autocomplete="new-password"
                              :aria-invalid="$errors->has('password_confirmation') ? 'true' : 'false'"
                              :aria-describedby="$errors->has('password_confirmation') ? 'password-confirmation-error' : null" />
            <x-input-error id="password-confirmation-error" :messages="$errors->get('password_confirmation')" />
        </div>

        <x-primary-button wire:loading.attr="disabled" class="mt-5 w-full whitespace-normal!">
            {{ __('auth.save_password') }}
        </x-primary-button>
    </form>

    <div class="mt-2 text-center">
        <a class="inline-flex min-h-11 items-center rounded-control text-sm font-semibold text-primary underline underline-offset-4 hover:text-primary-hover" href="{{ route('password.request') }}">
            {{ __('auth.request_new_link') }}
        </a>
    </div>
</div>
