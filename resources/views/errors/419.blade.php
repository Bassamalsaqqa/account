@php
    try {
        // The request guard can reject an expired form before the locale middleware runs.
        // Ignore the submitted form, even when it was a language switch.
        $browser = request();
        $activeLocale = $browser->hasSession() ? $browser->session()->get('locale') : null;
        // With no supported match the first locale is the fallback.
        $activeLocale ??= $browser->getPreferredLanguage(app()->getLocale() === 'en' ? ['en', 'ar'] : ['ar', 'en']);
    } catch (\Throwable) {
        $activeLocale = 'ar';
    }
    $errorLocale = in_array($activeLocale, ['ar', 'en'], true) ? $activeLocale : 'ar';
@endphp
@extends('errors.layout')

@section('title'){{ __('errors.expired.title', [], $errorLocale) }}@endsection

@section('content')
    <p class="status"><bdi>419</bdi></p>
    <h1 id="error-title">{{ __('errors.expired.title', [], $errorLocale) }}</h1>
    <p>{{ __('errors.expired.message', [], $errorLocale) }}</p>
@endsection
