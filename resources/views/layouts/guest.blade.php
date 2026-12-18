@php
    $showHelp = auth()->check() && request()->routeIs('companies.select', 'companies.setup');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @if ($showHelp)
        <meta name="app-request-id" content="{{ \App\Support\Diagnostics\RequestId::forRequest(request()) }}">
        <meta name="app-route-name" content="{{ request()->route()->getName() }}">
    @endif

    <title>{{ config('app.name', 'التاجر الصغير') }} — {{ __('app.app_subtitle') }}</title>

    <!-- Favicons -->
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/apple-touch-icon.png') }}">

    <!-- Open Graph & Social Cards -->
    <meta property="og:title" content="{{ config('app.name', 'التاجر الصغير') }} — {{ __('app.app_subtitle') }}">
    <meta property="og:description" content="{{ __('app.app_subtitle') }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('og-image.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="{{ asset('og-image.png') }}">

    <!-- Scripts & Styles -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if(request()->routeIs('two-factor.login'))
        @livewireStyles
    @endif

    @if (config('pwa.enabled', false))
        <meta name="pwa-enabled" content="true">
        <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
        <meta name="theme-color" content="{{ config('pwa.theme_color', '#255fd6') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="{{ config('pwa.short_name', 'التاجر الصغير') }}">
        <link rel="apple-touch-icon" href="{{ asset('icons/icon-192.png') }}">
    @endif
</head>
<body class="guest-app bg-canvas text-text-primary antialiased font-arabic min-h-screen flex flex-col justify-between p-4 sm:p-6">

    <!-- Top Navigation / Language Switcher -->
    <div class="flex flex-wrap items-center justify-between gap-3 max-w-md w-full mx-auto pt-2">
        <div class="flex min-w-0 max-w-full items-center gap-2">
            <div class="w-8 h-8 shrink-0 rounded-control bg-primary text-white grid place-items-center shadow-xs">
                <x-icon name="store" class="w-4.5 h-4.5" />
            </div>
            <span class="min-w-0 font-extrabold text-sm text-text-primary">{{ __('app.app_name') }}</span>
        </div>

        <form method="POST" action="{{ route('locale.switch') }}" class="inline">
            @csrf
            <input type="hidden" name="locale" value="{{ app()->getLocale() === 'ar' ? 'en' : 'ar' }}">
            <button type="submit"
               class="px-2.5 min-h-11 rounded-control border border-border bg-surface text-sm font-bold text-text-secondary hover:bg-surface-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary transition-colors flex items-center gap-1.5 cursor-pointer">
                <x-icon name="globe" class="w-3.5 h-3.5 text-text-muted" />
                <span>{{ app()->getLocale() === 'ar' ? 'English' : 'العربية' }}</span>
            </button>
        </form>
    </div>

    <!-- Centered Form Container -->
    <div class="w-full max-w-md mx-auto my-auto py-6">
        <div class="bg-surface border border-border rounded-card p-4 sm:p-8 shadow-panel">
            {{ $slot }}
        </div>
    </div>

    @if ($showHelp)
        <div class="text-center">
            <x-secondary-button data-report-problem-trigger aria-haspopup="dialog">
                <x-icon name="help" class="size-4" />
                {{ __('diagnostics.help_title') }}
            </x-secondary-button>
        </div>
        <x-problem-reporter />
    @endif

    <!-- Footer Copyright / Version -->
    <div class="text-center text-xs text-text-muted py-2 font-mono">
        {{ __('app.app_name') }} &bull; <x-release-version />
    </div>
    @if(request()->routeIs('two-factor.login'))
        @livewireScripts
    @endif
</body>
</html>
