<x-guest-layout>
    <h1 class="text-xl font-bold text-text-primary">{{ __('settings.no_active_company') }}</h1>
    <p class="mt-2 text-base leading-relaxed text-text-secondary">{{ __('auth.no_company') }}</p>

    <div class="mt-5 flex flex-col gap-2 text-center">
        @if(\App\Models\PlatformOperatorGrant::query()->where('user_id', auth()->id())->where('active', true)->whereJsonContains('permissions', 'company.read')->exists())
            <a href="{{ route('platform.index') }}" class="inline-flex min-h-11 items-center justify-center rounded-control bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('platform.title') }}</a>
        @endif
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <x-secondary-button type="submit" class="w-full">{{ __('settings.sign_out') }}</x-secondary-button>
        </form>
    </div>
</x-guest-layout>
