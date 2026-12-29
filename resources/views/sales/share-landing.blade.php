<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
    <title>{{ __('sharing.neutral_title') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    @vite(['resources/css/app.css'])
</head>
<body>
    <x-public-document-gate :title="__('sharing.neutral_title')">
        @if($unavailable ?? false)
            <p role="alert">{{ __('sharing.unavailable') }}</p>
        @else
            <p>{{ __('sharing.deliberate_notice') }}</p>
            <form method="POST" action="{{ route('public.share', ['token' => $token]) }}" class="grid gap-3">
                @csrf
                @if($requiresPassword ?? false)
                    <label for="share-password" class="font-semibold">{{ __('sharing.password') }}</label>
                    <x-text-input id="share-password" name="password" type="password" required maxlength="128" autocomplete="current-password" />
                @endif
                <x-primary-button>{{ __('sharing.view_document') }}</x-primary-button>
            </form>
            <p class="text-sm text-text-secondary">{{ __('sharing.cookie_notice') }}</p>
        @endif
    </x-public-document-gate>
</body>
</html>
