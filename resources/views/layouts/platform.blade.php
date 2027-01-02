<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="app-request-id" content="{{ \App\Support\Diagnostics\RequestId::forRequest(request()) }}">
    <meta name="app-route-name" content="{{ \Illuminate\Support\Facades\Route::currentRouteName() ?? '' }}">

    <title>{{ __('platform.title') }} — {{ __('platform.scope') }}</title>

    <!-- Favicons -->
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/apple-touch-icon.png') }}">

    <!-- Open Graph & Social Cards -->
    <meta property="og:title" content="{{ __('platform.title') }} — {{ __('platform.scope') }}">
    <meta property="og:description" content="{{ __('platform.title') }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('og-image.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="{{ asset('og-image.png') }}">

    <!-- Styles & Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="platform-admin bg-canvas text-text-primary antialiased font-arabic selection:bg-primary-100 selection:text-primary min-h-screen flex flex-col">
    <x-native-submit-status />
    <a href="#platform-main" class="app-skip-link">{{ __('platform.skip_to_main') }}</a>

    @php
        $platformPermissions = request()->attributes->get('platform_permissions', []);
        $canManageAssistant = in_array('assistant.manage', $platformPermissions, true);
        $inSupport = session()->has(\App\Application\Platform\SupportViewSession::KEY);
        $hasCompanyNavigation = in_array('company.read', $platformPermissions, true) || in_array('company.provision', $platformPermissions, true);
    @endphp

    <!-- Fixed Desktop Sidebar (fluid width, matching the tenant workspace) -->
    <aside id="platform-sidebar" class="hidden shell:flex shell:flex-col shell:w-[var(--ij-rail)] shell:fixed shell:inset-y-0 shell:start-0 shell:z-30 overflow-y-auto bg-surface border-e border-border" aria-label="{{ __('platform.title') }}">
        <!-- Control Plane Identity -->
        <div class="min-h-16 flex items-center gap-3 px-4 border-b border-border/70 shrink-0">
            <div class="grid place-items-center text-primary shrink-0">
                <x-icon name="shield" class="w-6 h-6" />
            </div>
            <div class="min-w-0">
                <span class="text-[15px] font-extrabold text-text-primary truncate block leading-tight">{{ __('platform.title') }}</span>
                <span class="text-xs font-medium text-text-muted truncate block leading-tight mt-0.5">{{ $platformPermissions ? __('platform.operator_console') : __('platform.scope') }}</span>
            </div>
        </div>

        <!-- Desktop Navigation Groups -->
        <nav class="flex-1 min-h-24 overflow-y-auto px-3 py-4 space-y-4" aria-label="{{ __('platform.title') }}">
            <!-- Core Group -->
            @if($hasCompanyNavigation)
                <div class="space-y-1">
                    <span class="px-2.5 text-xs font-semibold text-text-muted block mb-1.5">{{ __('platform.nav_core') }}</span>
                    @if(in_array('company.read', $platformPermissions, true))
                        <a href="{{ route('platform.index') }}"
                           @if(request()->routeIs('platform.index', 'platform.companies.show', 'platform.companies.subscription.*')) aria-current="page" @endif
                           class="flex items-center gap-2.5 min-h-11 px-3 py-2 rounded-control text-sm font-semibold transition-colors {{ request()->routeIs('platform.index', 'platform.companies.show', 'platform.companies.subscription.*') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                            <x-icon name="store" class="w-4 h-4 shrink-0" />
                            <span>{{ __('platform.companies') }}</span>
                        </a>
                    @endif

                    @if(in_array('company.provision', $platformPermissions, true))
                        <a href="{{ route('platform.companies.create') }}"
                           @if(request()->routeIs('platform.companies.create')) aria-current="page" @endif
                           class="flex items-center gap-2.5 min-h-11 px-3 py-2 rounded-control text-sm font-semibold transition-colors {{ request()->routeIs('platform.companies.create') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                            <x-icon name="plus" class="w-4 h-4 shrink-0" />
                            <span>{{ __('platform.create') }}</span>
                        </a>
                    @endif
                </div>
            @endif

            <!-- Governance Group -->
            @if($canManageAssistant || in_array('audit.read', $platformPermissions, true) || in_array('support.bug_reports.view', $platformPermissions, true))
                <div class="space-y-1">
                    <span class="px-2.5 text-xs font-semibold text-text-muted block mb-1.5">{{ __('platform.nav_governance') }}</span>
                    @if($canManageAssistant)
                        <a href="{{ route('platform.assistant.index') }}"
                           @if(request()->routeIs('platform.assistant.*')) aria-current="page" @endif
                           class="flex items-center gap-2.5 min-h-11 px-3 py-2 rounded-control text-sm font-semibold transition-colors text-text-secondary hover:bg-surface-soft">
                            <x-icon name="message" class="w-4 h-4 shrink-0" />
                            <span>{{ __('assistant_platform.title') }}</span>
                        </a>
                    @endif
                    @if(in_array('audit.read', $platformPermissions, true))
                        <a href="{{ route('platform.audit') }}"
                           @if(request()->routeIs('platform.audit')) aria-current="page" @endif
                           class="flex items-center gap-2.5 min-h-11 px-3 py-2 rounded-control text-sm font-semibold transition-colors {{ request()->routeIs('platform.audit') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                            <x-icon name="history" class="w-4 h-4 shrink-0" />
                            <span>{{ __('platform.audit') }}</span>
                        </a>
                    @endif
                    @if(in_array('support.bug_reports.view', $platformPermissions, true))
                        <a href="{{ route('platform.bug-reports.index') }}"
                           @if(request()->routeIs('platform.bug-reports.*')) aria-current="page" @endif
                           class="flex items-center gap-2.5 min-h-11 px-3 py-2 rounded-control text-sm font-semibold transition-colors {{ request()->routeIs('platform.bug-reports.*') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                            <x-icon name="help" class="w-4 h-4 shrink-0" />
                            <span>{{ __('platform.bug_reports') }}</span>
                        </a>
                    @endif
                </div>
            @endif
        </nav>

        <!-- Sidebar Footer Controls -->
        <div class="p-3 border-t border-border/70 space-y-1 shrink-0">
            <a href="{{ route('dashboard') }}" class="flex min-h-9.5 items-center gap-2.5 px-2.5 py-2 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
                <x-icon name="dashboard" class="w-4 h-4 shrink-0 text-text-muted" />
                <span>{{ __('platform.tenant_portal') }}</span>
            </a>
            @unless($inSupport)
                <a href="{{ route('profile') }}" class="flex min-h-9.5 items-center gap-2.5 px-2.5 py-2 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
                    <x-icon name="settings" class="w-4 h-4 shrink-0 text-text-muted" />
                    <span>{{ __('platform.profile') }}</span>
                </a>
                @include('platform.logout')
            @endunless
            <button type="button" data-report-problem-trigger class="w-full flex items-center gap-2.5 min-h-11 px-2.5 py-2 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer text-start">
                <x-icon name="help" class="w-4 h-4 shrink-0 text-text-muted" />
                <span>{{ __('diagnostics.report_problem') }}</span>
            </button>
            @if(auth()->check())
                <div class="pt-2 mt-2 border-t border-border/70 flex items-center gap-2.5 px-2 py-1">
                    <div class="w-7 h-7 rounded-full bg-surface-soft text-text-secondary font-bold text-xs grid place-items-center shrink-0">
                        {{ mb_substr(auth()->user()->name ?? 'OP', 0, 2) }}
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-bold text-text-primary truncate leading-tight">{{ auth()->user()->name }}</p>
                        @if($platformPermissions)
                            <p class="text-xs font-medium text-text-muted truncate leading-tight">{{ __('platform.operator_badge') }}</p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </aside>

    <!-- Mobile Navigation Drawer (<dialog> Modal Sheet) -->
    <dialog aria-label="{{ __('platform.title') }}" id="platform-mobile-drawer" style="display: none;" class="fixed inset-0 z-50 p-0 m-0 h-full max-h-none w-full max-w-none bg-black/40 backdrop-blur-xs backdrop:bg-black/40 border-0 outline-none">
        <div id="platform-drawer-content" class="w-[min(320px,88vw)] max-w-[88vw] h-full max-h-dvh overflow-y-auto bg-surface flex flex-col outline-none ms-0 me-auto">
            <span data-submit-announcement aria-live="polite" aria-atomic="true" class="sr-only"></span>
            <!-- Drawer Header -->
            <div class="h-16 flex items-center justify-between px-4 border-b border-border/70 shrink-0">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="grid place-items-center text-primary shrink-0">
                        <x-icon name="shield" class="w-6 h-6" />
                    </div>
                    <span class="text-sm font-bold text-text-primary">{{ __('platform.title') }}</span>
                </div>
                <button type="button"
                        id="platform-drawer-close"
                        aria-label="{{ __('platform.close_menu') }}"
                        class="min-h-11 min-w-11 inline-flex items-center justify-center rounded-control text-text-muted hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer">
                    <x-icon name="close" class="w-5 h-5" />
                </button>
            </div>

            <!-- Drawer Navigation -->
            <nav class="flex-1 min-h-24 overflow-y-auto px-3 py-4 space-y-4" aria-label="{{ __('platform.title') }}">
                @if($hasCompanyNavigation)
                    <div class="space-y-1">
                        <span class="px-2.5 text-xs font-semibold text-text-muted block mb-1.5">{{ __('platform.nav_core') }}</span>
                        @if(in_array('company.read', $platformPermissions, true))
                            <a href="{{ route('platform.index') }}"
                               @if(request()->routeIs('platform.index', 'platform.companies.show', 'platform.companies.subscription.*')) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-medium transition-colors {{ request()->routeIs('platform.index', 'platform.companies.show', 'platform.companies.subscription.*') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                                <x-icon name="store" class="w-5 h-5 shrink-0" />
                                <span>{{ __('platform.companies') }}</span>
                            </a>
                        @endif

                        @if(in_array('company.provision', $platformPermissions, true))
                            <a href="{{ route('platform.companies.create') }}"
                               @if(request()->routeIs('platform.companies.create')) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-medium transition-colors {{ request()->routeIs('platform.companies.create') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                                <x-icon name="plus" class="w-5 h-5 shrink-0" />
                                <span>{{ __('platform.create') }}</span>
                            </a>
                        @endif
                    </div>
                @endif

                @if($canManageAssistant || in_array('audit.read', $platformPermissions, true) || in_array('support.bug_reports.view', $platformPermissions, true))
                    <div class="space-y-1">
                        <span class="px-2.5 text-xs font-semibold text-text-muted block mb-1.5">{{ __('platform.nav_governance') }}</span>
                        @if($canManageAssistant)
                            <a href="{{ route('platform.assistant.index') }}"
                               @if(request()->routeIs('platform.assistant.*')) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-medium transition-colors text-text-secondary hover:bg-surface-soft">
                                <x-icon name="message" class="w-5 h-5 shrink-0" />
                                <span>{{ __('assistant_platform.title') }}</span>
                            </a>
                        @endif
                        @if(in_array('audit.read', $platformPermissions, true))
                            <a href="{{ route('platform.audit') }}"
                               @if(request()->routeIs('platform.audit')) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-medium transition-colors {{ request()->routeIs('platform.audit') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                                <x-icon name="history" class="w-5 h-5 shrink-0" />
                                <span>{{ __('platform.audit') }}</span>
                            </a>
                        @endif
                        @if(in_array('support.bug_reports.view', $platformPermissions, true))
                            <a href="{{ route('platform.bug-reports.index') }}"
                               @if(request()->routeIs('platform.bug-reports.*')) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-medium transition-colors {{ request()->routeIs('platform.bug-reports.*') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                                <x-icon name="help" class="w-5 h-5 shrink-0" />
                                <span>{{ __('platform.bug_reports') }}</span>
                            </a>
                        @endif
                    </div>
                @endif
            </nav>

            <!-- Drawer Footer -->
            <div class="p-4 border-t border-border/70 space-y-2 shrink-0">
                <a href="{{ route('dashboard') }}" class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
                    <x-icon name="dashboard" class="w-5 h-5 shrink-0 text-text-muted" />
                    <span>{{ __('platform.tenant_portal') }}</span>
                </a>
                @unless($inSupport)
                    <a href="{{ route('profile') }}" class="flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors">
                        <x-icon name="settings" class="w-5 h-5 shrink-0 text-text-muted" />
                        <span>{{ __('platform.profile') }}</span>
                    </a>
                    @include('platform.logout')
                @endunless
                <button type="button" data-report-problem-trigger onclick="document.getElementById('platform-drawer-close')?.click()" class="w-full flex min-h-11 items-center gap-3 px-3 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer text-start">
                    <x-icon name="help" class="w-5 h-5 shrink-0 text-text-muted" />
                    <span>{{ __('diagnostics.report_problem') }}</span>
                </button>
                @if(auth()->check())
                    <div class="pt-2 border-t border-border/70 flex items-center gap-3 px-3 py-1">
                        <div class="w-8 h-8 rounded-full bg-surface-soft text-text-secondary font-bold text-xs grid place-items-center shrink-0">
                            {{ mb_substr(auth()->user()->name ?? 'OP', 0, 2) }}
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-bold text-text-primary truncate leading-tight">{{ auth()->user()->name }}</p>
                            @if($platformPermissions)
                                <p class="text-xs font-medium text-text-muted truncate leading-tight">{{ __('platform.operator_badge') }}</p>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </dialog>

    <!-- Main Outer Wrapper (Offset on desktop for fixed sidebar) -->
    <div class="shell:ps-[var(--ij-rail)] flex-1 flex flex-col min-w-0">
        <!-- Compact Context Header (Top Bar) -->
        <header class="sticky top-0 z-20 bg-surface/95 backdrop-blur-xs border-b border-border h-[var(--app-header)] flex items-center justify-between px-4 sm:px-6">
            <div class="flex items-center gap-3 min-w-0">
                <!-- Mobile Drawer Toggle Trigger -->
                <button type="button"
                        id="platform-drawer-open"
                        aria-controls="platform-mobile-drawer" aria-expanded="false"
                        aria-label="{{ __('platform.open_menu') }}"
                        class="shell:hidden min-h-11 min-w-11 inline-flex items-center justify-center rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer">
                    <x-icon name="menu" class="w-5 h-5" />
                </button>

                <!-- Breadcrumb Navigation -->
                <nav aria-label="{{ __('platform.breadcrumb_label') }}" class="flex items-center gap-1.5 text-xs sm:text-sm font-medium text-text-muted min-w-0 overflow-hidden">
                    @if(in_array('company.read', $platformPermissions, true))
                        <a href="{{ route('platform.index') }}" class="inline-flex min-h-11 items-center font-semibold text-text-secondary hover:text-primary shrink-0">{{ __('platform.breadcrumb_platform') }}</a>
                    @else
                        <span class="font-semibold text-text-secondary shrink-0">{{ __('platform.breadcrumb_platform') }}</span>
                    @endif
                    <div class="hidden lg:flex items-center gap-1.5 min-w-0 overflow-hidden truncate">
                        @yield('breadcrumb')
                    </div>
                </nav>
            </div>

            <!-- Topbar End Controls -->
            <div class="flex items-center gap-2 sm:gap-3 shrink-0">
                <!-- Language Switcher Form -->
                <form method="POST" action="{{ route($inSupport ? 'platform.support.locale' : 'locale.switch') }}" class="inline">
                    @csrf
                    <input type="hidden" name="locale" value="{{ app()->getLocale() === 'ar' ? 'en' : 'ar' }}">
                    <button type="submit"
                            class="min-h-11 px-3 rounded-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary flex items-center gap-1.5 transition-colors cursor-pointer"
                            title="{{ app()->getLocale() === 'ar' ? 'Switch to English' : 'التحويل إلى العربية' }}">
                        <x-icon name="globe" class="w-4 h-4 text-text-muted" />
                        <span class="font-bold">{{ app()->getLocale() === 'ar' ? 'EN' : 'عربي' }}</span>
                    </button>
                </form>

                <!-- Operator Account Pill (Desktop) -->
                @if(auth()->check() && ! $inSupport)
                    <a href="{{ route('profile') }}" class="hidden sm:flex items-center gap-2 py-1 px-2.5 rounded-control hover:bg-surface-soft text-text-secondary text-sm font-semibold min-h-11 transition-colors">
                        <div class="w-9 h-9 rounded-full bg-surface-soft text-text-secondary font-bold text-xs grid place-items-center shrink-0">
                            {{ mb_substr(auth()->user()->name ?? 'OP', 0, 2) }}
                        </div>
                        <span class="max-w-[120px] truncate text-text-primary font-semibold">{{ auth()->user()->name }}</span>
                    </a>
                @endif
            </div>
        </header>

        <!-- Main Page Content -->
        <main id="platform-main" tabindex="-1" class="flex-1 p-4 sm:p-6 shell:p-8 max-w-[1536px] w-full mx-auto outline-none">
            @if(session('platform_success'))
                <div role="status" class="mb-6 flex items-start gap-3 rounded-card border border-success/20 bg-success-bg/90 p-4 text-sm text-success">
                    <x-icon name="check-circle" class="w-5 h-5 text-success shrink-0 mt-0.5" />
                    <div class="font-semibold">{{ session('platform_success') }}</div>
                </div>
            @endif

            @yield('content')
        </main>

        <!-- Platform Footer -->
        <footer class="mt-auto border-t border-border bg-surface py-4 px-4 sm:px-6 shell:px-8 text-xs text-text-muted">
            <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-3">
                <p>{{ __('platform.permission_help') }}</p>
                <p>{{ __('app.app_name') }} &copy; {{ date('Y') }}</p>
            </div>
        </footer>
    </div>

    <!-- Client Script for Drawer Lifecycle -->
    <script>
        // Password confirmation can replace the body after DOMContentLoaded.
        (function () {
            const drawer = document.getElementById('platform-mobile-drawer');
            const openBtn = document.getElementById('platform-drawer-open');
            const closeBtn = document.getElementById('platform-drawer-close');
            const drawerContent = document.getElementById('platform-drawer-content');

            if (!drawer || !openBtn || !closeBtn || !drawerContent) return;

            openBtn.addEventListener('click', function () {
                drawer.style.display = 'flex';
                drawer.showModal();
                openBtn.setAttribute('aria-expanded', 'true');
                window.addEventListener('resize', closeOnDesktop);
                closeBtn.focus();
            });

            function closeDrawer() {
                if (drawer.open) {
                    drawer.close();
                }
                drawer.style.display = 'none';
                openBtn.setAttribute('aria-expanded', 'false');
                if (openBtn.getClientRects().length) openBtn.focus();
                else document.getElementById('platform-main').focus();
            }

            closeBtn.addEventListener('click', closeDrawer);

            drawer.addEventListener('click', function (e) {
                if (!drawerContent.contains(e.target)) {
                    closeDrawer();
                }
            });

            drawer.addEventListener('close', function () {
                window.removeEventListener('resize', closeOnDesktop);
                drawer.style.display = 'none';
                openBtn.setAttribute('aria-expanded', 'false');
                if (openBtn.getClientRects().length) openBtn.focus();
                else document.getElementById('platform-main').focus();
            });

            function closeOnDesktop() {
                if (window.matchMedia('(width >= 68.1875rem)').matches && drawer.open) {
                    closeDrawer();
                }
            }
        })();
    </script>

    <x-problem-reporter />

    @livewireScripts
</body>
</html>
