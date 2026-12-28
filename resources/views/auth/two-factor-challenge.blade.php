<x-guest-layout>
    @php($recovery = $errors->has('recovery_code'))
    <h1 class="mb-4 text-xl font-bold text-text-primary">{{ __('auth.two_factor_title') }}</h1>

    <form method="POST" action="{{ route('two-factor.login.store') }}"
          x-data="{ recovery: {{ $recovery ? 'true' : 'false' }} }"
          x-init="if (matchMedia('(min-width: 1024px) and (pointer: fine)').matches) $nextTick(() => (recovery ? $refs.recovery_code : $refs.code).focus())">
        @csrf

        <div x-bind:hidden="recovery" @if ($recovery) hidden @endif>
            <p class="mb-4 text-base text-text-secondary" id="code-prompt">{{ __('auth.two_factor_code_prompt') }}</p>
            <x-input-label for="code" :value="__('auth.two_factor_code')" />
            <x-text-input id="code" class="mt-1 block w-full text-center font-mono text-lg tracking-widest tabular-nums"
                          type="text" name="code" dir="ltr" inputmode="numeric" autocomplete="one-time-code"
                          x-ref="code" required :disabled="$recovery" x-bind:disabled="recovery"
                          :aria-invalid="$errors->has('code') ? 'true' : 'false'"
                          :aria-describedby="$errors->has('code') ? 'code-error' : 'code-prompt'" />
            <x-input-error id="code-error" :messages="$errors->get('code')" class="mt-2" />
        </div>

        <div x-bind:hidden="!recovery" @if (! $recovery) hidden @endif>
            <p class="mb-4 text-base text-text-secondary" id="recovery-code-prompt">{{ __('auth.two_factor_recovery_prompt') }}</p>
            <x-input-label for="recovery_code" :value="__('auth.two_factor_recovery_code')" />
            <x-text-input id="recovery_code" class="mt-1 block w-full font-mono tabular-nums"
                          type="text" name="recovery_code" dir="ltr" autocomplete="one-time-code"
                          autocapitalize="none" spellcheck="false" autocorrect="off"
                          x-ref="recovery_code" required :disabled="! $recovery" x-bind:disabled="!recovery"
                          :aria-invalid="$recovery ? 'true' : 'false'"
                          :aria-describedby="$recovery ? 'recovery-code-error' : 'recovery-code-prompt'" />
            <x-input-error id="recovery-code-error" :messages="$errors->get('recovery_code')" class="mt-2" />
        </div>

        <x-primary-button class="mt-5 w-full whitespace-normal!">{{ __('auth.confirm') }}</x-primary-button>

        <button type="button" class="mt-2 min-h-11 w-full cursor-pointer rounded-control text-sm font-semibold text-primary underline underline-offset-4 hover:text-primary-hover"
                x-on:click="recovery = !recovery; $nextTick(() => (recovery ? $refs.recovery_code : $refs.code).focus())">
            <span x-bind:hidden="recovery" @if ($recovery) hidden @endif>{{ __('auth.use_recovery_code') }}</span>
            <span x-bind:hidden="!recovery" @if (! $recovery) hidden @endif>{{ __('auth.use_auth_code') }}</span>
        </button>
    </form>
</x-guest-layout>
