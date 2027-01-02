@php
    $errorLocale = in_array($errorLocale ?? null, ['ar', 'en'], true) ? $errorLocale : 'ar';
    $errorRequestId = \App\Support\Diagnostics\RequestId::current();
@endphp
<!DOCTYPE html>
<html lang="{{ $errorLocale }}" dir="{{ $errorLocale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 1.25rem;
            color: #112543;
            background: #e3ebf4;
            font-family: system-ui, sans-serif;
            line-height: 1.75;
        }
        main {
            width: 100%;
            max-width: 36rem;
            padding: clamp(1.25rem, 5vw, 2.5rem);
            border-radius: 1rem;
            background: #fff;
            overflow-wrap: anywhere;
        }
        h1 { margin: 0 0 .75rem; color: #112543; font-size: 1.75rem; line-height: 1.4; }
        p { margin: 0 0 1.5rem; }
        .status { margin-bottom: .5rem; color: #455c76; font-weight: 600; text-align: start; }
        .ref-box {
            margin: 0 0 1.5rem;
            padding: .75rem 1rem;
            border-radius: .5rem;
            background: #edf3fa;
            font-size: .875rem;
        }
        .ref-box code {
            display: inline-block;
            margin-top: .25rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-weight: 700;
            color: #112543;
            user-select: all;
            word-break: break-all;
        }
        a {
            display: inline-block;
            padding: .65rem 1rem;
            border: 2px solid #194fc9;
            border-radius: .75rem;
            color: #fff;
            background: #194fc9;
            font-weight: 600;
            text-decoration: underline;
            text-underline-offset: .2em;
        }
        a:hover { background: #113da3; border-color: #113da3; }
        a:focus-visible { outline: 3px solid #194fc9; outline-offset: 4px; }
    </style>
</head>
<body>
    <main aria-labelledby="error-title">
        @yield('content')
        @if(!empty($errorRequestId))
            <div class="ref-box">
                <div>{{ __('errors.reference_label', [], $errorLocale) }}</div>
                <code dir="ltr">{{ $errorRequestId }}</code>
            </div>
        @endif
        <a href="/">{{ __('errors.home', [], $errorLocale) }}</a>
    </main>
</body>
</html>
