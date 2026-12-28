@php
    $unavailable = $unavailable ?? false;
    $requiresPassword = $requiresPassword ?? false;
    $data = $requiresPassword || $unavailable ? [] : ($data ?? []);
    $locale = $data['locale'] ?? app()->getLocale();
    $other = $locale === 'ar' ? 'en' : 'ar';
    $isPriced = isset($data['currency_code']);
    $page = (int) ($data['page'] ?? 1);
    $pages = (int) ($data['pages'] ?? 1);
    $path = '/catalog/'.($token ?? '');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ filled($data['title'] ?? null) ? $data['title'].' - '.$data['company']['name'] : __('catalogs.public_view_title') }}</title>
    <style>
        :root {
            --color-primary: #255fd6;
            --color-primary-hover: #1f52bd;
            --color-canvas: #f7f9fc;
            --color-surface: #fff;
            --color-border: #e4e9f1;
            --color-border-control: #78869a;
            --color-text-primary: #172033;
            --color-text-secondary: #475467;
            --color-danger: #b42318;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--color-canvas);
            color: var(--color-text-primary);
            font: 1rem/1.6 "IBM Plex Sans Arabic", system-ui, sans-serif;
            overflow-wrap: anywhere;
        }
        h1, h2, p { margin: 0; }
        h1 { font-size: 1.5rem; line-height: 1.4; }
        h2 { font-size: 1.125rem; }
        bdi[dir=ltr] { font-variant-numeric: tabular-nums; }
        .wrap { width: min(72rem, 100%); padding-inline: 1rem; margin-inline: auto; }
        .row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; }
        .muted { color: var(--color-text-secondary); font-size: .9375rem; }
        .row > * { min-width: 0; }
        .actions { gap: .5rem; }
        a, button, input {
            border: 1px solid var(--color-border-control);
            background: var(--color-surface);
            border-radius: .5rem;
            color: inherit;
            font: inherit;
            min-height: 44px;
            min-width: 44px;
            padding: .5rem .875rem;
        }
        a, button { display: inline-flex; align-items: center; justify-content: center; text-decoration: none; font-weight: 600; cursor: pointer; }
        [hidden] { display: none; }
        a:hover, button:hover { border-color: var(--color-primary); color: var(--color-primary); }
        a:active, button:active { filter: brightness(.94); }
        :focus-visible { outline: 3px solid var(--color-primary); outline-offset: 3px; }
        .primary, a[aria-current] { background: var(--color-primary); color: white; border-color: var(--color-primary); }
        .primary:hover, a[aria-current]:hover { background: var(--color-primary-hover); color: white; }
        .panel { background: var(--color-surface); border: 1px solid var(--color-border); border-radius: .875rem; }
        .gate { min-height: 100svh; display: grid; place-items: center; padding: 1rem; }
        .gate section { width: min(100%, 26rem); padding: 1.5rem; }
        .gate form { display: grid; gap: .625rem; margin-block-start: 1rem; }
        .gate input { width: 100%; min-width: 0; }
        [role=alert] { color: var(--color-danger); }
        [aria-invalid=true] { border-color: var(--color-danger); }
        header { background: var(--color-surface); border-block-end: 1px solid var(--color-border); padding-block: 1.25rem; }
        header .row { justify-content: space-between; }
        header .identity { flex: 1 1 18rem; }
        header p { margin-block-start: .375rem; }
        .contact { display: flex; flex-wrap: wrap; gap: .25rem 1rem; margin-block-start: .75rem; }
        .basis { margin-block-start: 1rem; }
        .products { display: grid; gap: .875rem; margin-block: 1rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 21rem), 1fr)); }
        article { padding: 1rem; min-width: 0; }
        article img { width: 6rem; height: 6rem; object-fit: contain; }
        .product { flex: 1 1 10rem; }
        .amount { font-weight: 700; font-size: 1.25rem; }
        .description { margin-block-start: .625rem; white-space: pre-line; }
        nav, footer { padding-block: 1rem; justify-content: center; text-align: center; }
        @media print {
            body { background: white; color: black; }
            header { padding-block: .5rem; }
            .actions, nav, footer { display: none; }
            .products { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            article { break-inside: avoid; }
        }
    </style>
</head>
<body>
@if($unavailable || $requiresPassword)
    <main class="gate">
        <section class="panel">
            @if($unavailable)
                <h1>{{ __('catalogs.catalog_unavailable_title') }}</h1>
                <p class="muted">{{ __('catalogs.catalog_unavailable_desc') }}</p>
            @else
                <h1>{{ __('catalogs.password_required_title') }}</h1>
                <p class="muted">{{ __('catalogs.password_required_desc') }}</p>
                <form method="POST" action="{{ $path }}">
                    @csrf
                    <label for="catalog-password">{{ __('catalogs.enter_password') }}</label>
                    <input id="catalog-password" name="password" type="password" required minlength="8" maxlength="128"
                           autocomplete="current-password" @if(session('error') || $errors->has('password')) aria-invalid="true" aria-describedby="password-error" @endif>
                    @if(session('error') || $errors->has('password'))
                        <p role="alert" id="password-error">{{ __('catalogs.invalid_password') }}</p>
                    @endif
                    <button type="submit" class="primary">{{ __('catalogs.unlock_catalog') }}</button>
                </form>
            @endif
        </section>
    </main>
@else
    <header>
        <div class="wrap">
            <div class="row">
                <div class="identity">
                    <h1><bdi>{{ $data['title'] }}</bdi></h1>
                    <p><bdi>{{ $data['company']['name'] }}</bdi></p>
                </div>
                <div class="row actions">
                    <a href="{{ $path }}?locale={{ $other }}&amp;page={{ $page }}" hreflang="{{ $other }}" lang="{{ $other }}">{{ __('catalogs.switch_language') }}</a>
                    <a class="primary" href="{{ $path }}?locale={{ $locale }}&amp;format=pdf" target="_blank" rel="noopener noreferrer">{{ __('catalog_workflow.open_pdf') }}</a>
                    <button type="button" id="print-page" hidden>{{ __('catalog_workflow.print_page') }}</button>
                </div>
            </div>
            @if(filled($data['description'] ?? null))
                <p class="muted description" dir="auto">{{ $data['description'] }}</p>
            @endif
            @if(filled($data['company']['phone'] ?? null) || filled($data['company']['email'] ?? null))
                <div class="contact muted">
                    @if(filled($data['company']['phone'] ?? null))
                        <span>{{ __('catalog_workflow.phone') }} <bdi dir="ltr">{{ $data['company']['phone'] }}</bdi></span>
                    @endif
                    @if(filled($data['company']['email'] ?? null))
                        <span>{{ __('catalog_workflow.email') }} <bdi dir="ltr">{{ $data['company']['email'] }}</bdi></span>
                    @endif
                </div>
            @endif
        </div>
    </header>

    <main class="wrap">
        @if($isPriced)
            <div class="row basis"><strong><bdi dir="ltr">{{ $data['currency_code'] }}</bdi></strong> <bdi>{{ $data['tax_basis'] }}</bdi></div>
        @endif
        @if($pages > 1)
            <p class="muted basis">{{ __('catalogs.page_info', ['current' => $page, 'total' => $pages]) }}</p>
        @endif
        <div class="products">
            @forelse($data['items'] as $item)
                <article class="panel">
                    <div class="row">
                        @if(filled($item['image'] ?? null))
                            <img src="{{ $item['image'] }}" alt="{{ $item['name'] }}" loading="lazy" width="96" height="96">
                        @endif
                        <div class="product">
                            <h2><bdi>{{ $item['name'] }}</bdi></h2>
                            <div class="row muted">
                                <bdi>{{ $item['unit'] }}</bdi>
                                @if(filled($item['sku'] ?? null))
                                    <span>{{ __('labels.sku') }} <bdi dir="ltr">{{ $item['sku'] }}</bdi></span>
                                @endif
                            </div>
                            @if($isPriced && array_key_exists('price', $item))
                                @if($item['price'] !== null)
                                    <bdi class="amount" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($item['price']) }} {{ $data['currency_code'] }}</bdi>
                                @else
                                    <strong>{{ __('catalogs.price_on_request') }}</strong>
                                @endif
                            @endif
                        </div>
                    </div>
                    @if(filled($item['description'] ?? null))
                        <p class="description muted" dir="auto">{{ $item['description'] }}</p>
                    @endif
                </article>
            @empty
                <p role="status">{{ __('catalog_workflow.public_empty') }}</p>
            @endforelse
        </div>
        @if($pages > 1 || $page > 1)
            <nav class="row actions" aria-label="{{ __('platform.pagination') }}">
                @for($number = 1; $number <= min($pages, 11); $number++)
                    <a href="{{ $path }}?locale={{ $locale }}&amp;page={{ $number }}" @if($number === $page) aria-current="page" @endif
                       aria-label="{{ __('catalogs.page_info', ['current' => $number, 'total' => $pages]) }}">
                        <bdi dir="ltr">{{ $number }}</bdi>
                    </a>
                @endfor
            </nav>
        @endif
    </main>
    <footer class="wrap muted">
        <p>{{ __('catalog_workflow.version') }} <bdi dir="ltr">{{ $data['revision'] }}</bdi></p>
        <p>&copy; <bdi dir="ltr">{{ date('Y') }}</bdi> <bdi>{{ $data['company']['name'] }}</bdi> {{ __('catalogs.all_rights_reserved') }}</p>
    </footer>
    @php($cspNonce = request()->attributes->get('document_csp_nonce') ?? (function_exists('csp_nonce') ? csp_nonce() : null))
    <script @if(!empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        const printPage = document.getElementById('print-page');
        if (typeof window.print === 'function') {
            printPage.hidden = false;
            printPage.addEventListener('click', () => window.print());
        }
    </script>
@endif
</body>
</html>
