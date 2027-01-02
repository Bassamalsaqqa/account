@php
    // Keep document-form exits as full loads: pending operation queues retain their recovery boundary.
    $softNavigationFromReadPage = request()->routeIs('dashboard', 'reports.index');
    $assistantRollout = config('assistant_platform.enabled', false) === true;
    $assistantWorkspace ??= $assistantRollout ? \App\Support\Assistant\WorkspaceContext::forRequest(request()) : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="app-request-id" content="{{ \App\Support\Diagnostics\RequestId::forRequest(request()) }}">
    <meta name="app-route-name" content="{{ \Illuminate\Support\Facades\Route::currentRouteName() ?? '' }}">
    <script>
        try {
            document.documentElement.dataset.sidebarCollapsed = localStorage.getItem('accounting.sidebar.collapsed') === 'true' ? 'true' : 'false';
        } catch { document.documentElement.dataset.sidebarCollapsed = 'false'; }
    </script>

    <title>{{ $title ?? __('app.app_name') }} — {{ __('app.app_subtitle') }}</title>

    <!-- Favicons -->
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/apple-touch-icon.png') }}">

    <!-- Open Graph & Social Cards -->
    <meta property="og:title" content="{{ $title ?? __('app.app_name') }} — {{ __('app.app_subtitle') }}">
    <meta property="og:description" content="{{ __('app.app_subtitle') }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ asset('og-image.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="{{ asset('og-image.png') }}">

    <!-- Styles & Scripts -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if ($assistantWorkspace)
        @vite('resources/js/assistant/workspace.js')
        @vite('resources/css/assistant-workspace.css')
    @endif
    @livewireStyles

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
<body class="business-app bg-canvas text-text-primary antialiased font-arabic selection:bg-primary-100 selection:text-primary min-h-screen"
      x-data="accountingMobileShell"
      @keydown.escape.window="closeMobileMenu()">

    @php
        $isRtl = app()->getLocale() === 'ar';
        $companyContext = app(\App\Support\Tenancy\CompanyContext::class);
        $activeCompany = $activeCompany ?? ($companyContext->hasCompany() ? $companyContext->company() : null);
        $companyLabel = $activeCompany?->displayName() ?? __('app.app_name');
        $englishEnabled = $englishEnabled ?? ($activeCompany ? $activeCompany->isLanguageEnabled('en') : true);
        $isSupportView = app(\App\Application\Platform\SupportViewContext::class)->active();
        $userActiveCompanies = ! $isSupportView && auth()->check()
            ? auth()->user()->activeCompanies->whereStrict('status', 'active')
            : collect();
        $canSwitchCompany = $userActiveCompanies->count() > 1;
        $companyDetail = $activeCompany && $canSwitchCompany
            ? (\App\Support\Tenancy\CompanyChoiceLabels::forCompanies($userActiveCompanies)[$activeCompany->id]['detail'] ?? null)
            : null;
    @endphp

    <!-- Mobile Drawer Overlay -->
    <div x-show="mobileMenuOpen"
         x-transition:enter="transition-opacity ease-linear duration-200"
         x-transition:enter-start="opacity-0"
         x-transition:enter-end="opacity-100"
         x-transition:leave="transition-opacity ease-linear duration-200"
         x-transition:leave-start="opacity-100"
         x-transition:leave-end="opacity-0"
         class="fixed inset-0 z-49 bg-[var(--ij-scrim)] shell:hidden"
         @click="closeMobileMenu()"
         style="display: none;"></div>

    <!-- Sidebar Navigation -->
    <aside id="app-sidebar" class="app-sidebar-shell fixed top-0 bottom-0 z-50 bg-surface flex flex-col
                  start-0 border-e border-border
                  {{ $isRtl ? 'max-shell:translate-x-full' : 'max-shell:-translate-x-full' }}"
           :class="[
               mobileMenuOpen ? 'translate-x-0!' : '',
               'w-[min(320px,88vw)]'
           ]"
           :inert="mobileLayout && !mobileMenuOpen" x-trap.inert.noscroll.noreturn="mobileLayout && mobileMenuOpen">

        <!-- Sidebar Header / Brand -->
        <div class="p-4 pb-3 border-b border-border transition-colors">
            <div class="flex items-center gap-3" :class="sidebarCollapsed ? 'shell:justify-center' : ''">
                <div class="w-[42px] h-[42px] rounded-card bg-primary text-white grid place-items-center shrink-0"
                     :title="sidebarCollapsed ? '{{ __('app.app_name') }}' : ''">
                    <x-icon name="store" class="w-6 h-6" />
                </div>
                <div class="min-w-0 flex-1" :class="sidebarCollapsed ? 'shell:hidden' : ''">
                    <div class="text-[15px] font-extrabold leading-tight truncate text-text-primary">
                        {{ __('app.app_name') }}
                    </div>
                    <div class="text-xs text-text-muted mt-0.5 truncate">
                        {{ __('app.app_subtitle') }}
                    </div>
                </div>
                <button type="button" @click="closeMobileMenu()" aria-label="{{ __('workflow.close') }}"
                        class="shell:hidden inline-flex size-11 shrink-0 items-center justify-center rounded-control text-text-primary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
                    <x-icon name="close" class="size-5" aria-hidden="true" />
                </button>
            </div>

            <div class="mt-3 rounded-control bg-surface-soft px-3 py-2 text-xs text-text-secondary"
                 :class="sidebarCollapsed ? 'shell:hidden' : ''">
                <div class="flex min-w-0 items-start gap-2">
                    <x-icon name="store" class="mt-0.5 size-4 shrink-0 text-primary" />
                    @if($activeCompany)
                        <div class="min-w-0 [overflow-wrap:anywhere]">
                            <span @class(['sr-only' => ! $canSwitchCompany])>{{ __('auth.current_company') }}</span>
                            <bdi class="line-clamp-2 font-bold text-text-primary" title="{{ $companyLabel }}">{{ $companyLabel }}</bdi>
                            @if($companyDetail)
                                <bdi dir="ltr" class="block font-mono tabular-nums">{{ $companyDetail }}</bdi>
                            @endif
                        </div>
                    @else
                        <span class="text-text-muted">{{ __('settings.no_active_company') }}</span>
                    @endif
                </div>
                @if ($canSwitchCompany)
                    <a href="{{ route('companies.select') }}" class="inline-flex min-h-9 items-center gap-1 ps-6 text-sm font-semibold text-primary hover:underline">
                        {{ __('auth.switch_company') }}
                    </a>
                @endif
            </div>
        </div>

        <!-- Sidebar Navigation Items with Group Collapse & Scroll Persistence -->
        <div id="app-sidebar-nav"
             x-data="accountingSidebarNavigation"
             x-init="$nextTick(() => restoreScroll())"
             @scroll.debounce.150ms="saveScroll()"
             @click.capture="saveScroll()"
             class="flex-1 overflow-y-auto px-3 py-3 space-y-3 text-sm"
             :class="sidebarCollapsed ? 'shell:px-2' : ''">

            <!-- Overview & Reports -->
            <div class="space-y-0.5">
                <a href="{{ route('dashboard') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('dashboard') ? 'page' : 'false' }}"
                   :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                   title="{{ __('app.nav_dashboard') }}" aria-label="{{ __('app.nav_dashboard') }}"
                   class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                          {{ request()->routeIs('dashboard') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                    <div class="flex items-center gap-2.5">
                        <x-icon name="dashboard" class="w-4.5 h-4.5 shrink-0" />
                        <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_dashboard') }}</span>
                    </div>
                </a>
                @if ($assistantWorkspace['enabled'] ?? false)
                    <a href="{{ route('assistant.workspace') }}" aria-current="{{ $assistantWorkspace['full'] ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('assistant_workspace.title') }}" aria-label="{{ __('assistant_workspace.title') }}"
                       class="flex items-center gap-2.5 min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft font-semibold transition-colors">
                        <x-icon name="message" class="w-4.5 h-4.5 shrink-0" />
                        <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('assistant_workspace.title') }}</span>
                    </a>
                @endif
                @if($activeCompany && app(\App\Application\Reporting\Presentation\ReportRegistry::class)->hasVisible($activeCompany))
                    <a href="{{ route('reports.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('reports.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('reports.title') }}" aria-label="{{ __('reports.title') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors
                              {{ request()->routeIs('reports.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="chart" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('reports.title') }}</span>
                        </div>
                    </a>
                @endif
            </div>

            <!-- Sales & Customers -->
            @php
                $navActor = auth()->user();
                $canInvoicesNav = $navActor->can('sales.invoice.view');
                $canQuotesNav = $navActor->can('sales.quote.view');
                $canReturnsNav = $navActor->can('sales.return.view');
                $canReceiptsNav = $navActor->can('money.receipt.view');
                $canCustomersNav = $navActor->can('customers.view');
                $salesActive = request()->routeIs('invoices.*', 'quotations.*', 'returns.*', 'payments.*', 'customers.*');
            @endphp
            @if($canInvoicesNav || $canQuotesNav || $canReturnsNav || $canReceiptsNav || $canCustomersNav)
            <div class="space-y-1">
                <button type="button" @click="toggleGroup('sales', {{ $salesActive ? 'true' : 'false' }})" :aria-expanded="isGroupOpen('sales', {{ $salesActive ? 'true' : 'false' }}).toString()" aria-controls="sidebar-group-sales"
                        :class="sidebarCollapsed ? 'shell:hidden' : ''"
                        class="w-full flex items-center justify-between px-3 py-1 text-sm font-semibold text-text-muted hover:text-text-primary transition-colors cursor-pointer select-none">
                    <span>{{ __('app.nav_group_sales_customers') }}</span>
                    <x-icon name="chevron-down" class="size-4.5 transition-transform motion-reduce:transition-none"
                            ::class="isGroupOpen('sales', {{ $salesActive ? 'true' : 'false' }}) ? 'rotate-180' : ''" />
                </button>
                <div id="sidebar-group-sales" x-show="isGroupOpen('sales', {{ $salesActive ? 'true' : 'false' }})"
                     class="space-y-0.5">
                    @if($canInvoicesNav)
                    <a href="{{ route('invoices.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('invoices.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_sales_invoices') }}" aria-label="{{ __('app.nav_sales_invoices') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('invoices.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="receipt" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_sales_invoices') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canQuotesNav)
                    <a href="{{ route('quotations.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('quotations.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_quotes') }}" aria-label="{{ __('app.nav_quotes') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('quotations.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="quote" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_quotes') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canReturnsNav)
                    <a href="{{ route('returns.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('returns.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_sales_returns') }}" aria-label="{{ __('app.nav_sales_returns') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('returns.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="history" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_sales_returns') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canReceiptsNav)
                    <a href="{{ route('payments.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('payments.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_customer_payments') }}" aria-label="{{ __('app.nav_customer_payments') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('payments.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="money" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_customer_payments') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canCustomersNav)
                    <a href="{{ route('customers.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('customers.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_customers') }}" aria-label="{{ __('app.nav_customers') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('customers.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="users" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_customers') }}</span>
                        </div>
                    </a>
                    @endif
                </div>
            </div>
            @endif

            <!-- Purchases & Inventory -->
            @php
                $canPurchasesNav = $navActor->can('purchasing.purchase.view');
                $canVendorsNav = $navActor->can('vendors.view');
                $canPayVendorsNav = $navActor->can('purchasing.cost.view') && $navActor->hasAnyPermission([
                    'money.vendor_payment.create', 'money.vendor_payment.allocate',
                    'money.vendor_payment.reverse', 'vendors.statement.view',
                ]);
                $canProductsNav = $navActor->can('viewAny', \App\Models\Product::class);
                $canCreatePurchaseNav = $navActor->can('purchasing.purchase.create') && $navActor->can('purchasing.cost.view');
                $purchasingActive = request()->routeIs('purchases.*', 'purchase-returns.*', 'vendor-payments.*', 'vendors.*', 'products.*', 'brands.*', 'catalogs.*', 'labels.*', 'inventory.*');
            @endphp
            @if($canPurchasesNav || $canPayVendorsNav || $canVendorsNav || $canProductsNav)
            <div class="space-y-1">
                <button type="button" @click="toggleGroup('purchasing', {{ $purchasingActive ? 'true' : 'false' }})" :aria-expanded="isGroupOpen('purchasing', {{ $purchasingActive ? 'true' : 'false' }}).toString()" aria-controls="sidebar-group-purchasing"
                        :class="sidebarCollapsed ? 'shell:hidden' : ''"
                        class="w-full flex items-center justify-between px-3 py-1 text-sm font-semibold text-text-muted hover:text-text-primary transition-colors cursor-pointer select-none">
                    <span>{{ __('app.nav_group_purchasing_inventory') }}</span>
                    <x-icon name="chevron-down" class="size-4.5 transition-transform motion-reduce:transition-none"
                            ::class="isGroupOpen('purchasing', {{ $purchasingActive ? 'true' : 'false' }}) ? 'rotate-180' : ''" />
                </button>
                <div id="sidebar-group-purchasing" x-show="isGroupOpen('purchasing', {{ $purchasingActive ? 'true' : 'false' }})"
                     class="space-y-0.5">
                    @if($canPurchasesNav)
                    <a href="{{ route('purchases.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('purchases.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_purchase_invoices') }}" aria-label="{{ __('app.nav_purchase_invoices') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('purchases.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="cart" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_purchase_invoices') }}</span>
                        </div>
                    </a>
                    <a href="{{ route('purchase-returns.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('purchase-returns.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_purchase_returns') }}" aria-label="{{ __('app.nav_purchase_returns') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('purchase-returns.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="history" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_purchase_returns') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canPayVendorsNav)
                    <a href="{{ route('vendor-payments.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('vendor-payments.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_vendor_payments') }}" aria-label="{{ __('app.nav_vendor_payments') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('vendor-payments.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="money" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_vendor_payments') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canVendorsNav)
                    <a href="{{ route('vendors.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('vendors.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_vendors') }}" aria-label="{{ __('app.nav_vendors') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('vendors.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="truck" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_vendors') }}</span>
                        </div>
                    </a>
                    @endif
                    @if($canProductsNav)
                    <a href="{{ route('products.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('products.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_products') }}" aria-label="{{ __('app.nav_products') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('products.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="box" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_products') }}</span>
                        </div>
                    </a>
                    @php
                        $canCatalogsNav = $navActor->can('catalogs.view');
                        $canLabelsNav = $navActor->can('inventory.barcode_labels.print');
                        $canBrandsNav = auth()->user()->can('inventory.product.manage');
                    @endphp
                    @if ($canCatalogsNav || $canLabelsNav || $canBrandsNav)
                        <div class="space-y-0.5" :class="sidebarCollapsed ? '' : 'ms-4 ps-2.5'">
                            @if ($canCatalogsNav)
                                <a href="{{ route('catalogs.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('catalogs.*') ? 'page' : 'false' }}"
                                   :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                                   title="{{ __('catalogs.catalogs') }}" aria-label="{{ __('catalogs.catalogs') }}"
                                   class="flex items-center justify-between min-h-11 px-3 rounded-control text-sm text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                                          {{ request()->routeIs('catalogs.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                                    <div class="flex items-center gap-2.5">
                                        <x-icon name="share" class="w-4.5 h-4.5 shrink-0" />
                                        <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('catalogs.catalogs') }}</span>
                                    </div>
                                </a>
                            @endif
                            @if ($canLabelsNav)
                                <a href="{{ route('labels.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('labels.*') ? 'page' : 'false' }}"
                                   :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                                   title="{{ __('labels.title') }}" aria-label="{{ __('labels.title') }}"
                                   class="flex items-center justify-between min-h-11 px-3 rounded-control text-sm text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                                          {{ request()->routeIs('labels.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                                    <div class="flex items-center gap-2.5">
                                        <x-icon name="barcode" class="w-4.5 h-4.5 shrink-0" />
                                        <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('labels.title') }}</span>
                                    </div>
                                </a>
                            @endif
                            @if ($canBrandsNav)
                                <a href="{{ route('brands.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('brands.*') ? 'page' : 'false' }}"
                                   :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                                   title="{{ __('inventory.brands') }}" aria-label="{{ __('inventory.brands') }}"
                                   class="flex items-center justify-between min-h-11 px-3 rounded-control text-sm text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                                          {{ request()->routeIs('brands.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                                    <div class="flex items-center gap-2.5">
                                        <x-icon name="box" class="w-4.5 h-4.5 shrink-0" />
                                        <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('inventory.brands') }}</span>
                                    </div>
                                </a>
                            @endif
                        </div>
                    @endif
                    <a href="{{ route('inventory.overview') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('inventory.*') && ! request()->routeIs('inventory.expiry') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_inventory_overview') }}" aria-label="{{ __('app.nav_inventory_overview') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('inventory.*') && ! request()->routeIs('inventory.expiry') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="store" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_inventory_overview') }}</span>
                        </div>
                    </a>
                    <a href="{{ route('inventory.expiry') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('inventory.expiry') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_expiry_center') }}" aria-label="{{ __('app.nav_expiry_center') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('inventory.expiry') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="expiry" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_expiry_center') }}</span>
                        </div>
                    </a>
                    @endif
                </div>
            </div>
            @endif

            <!-- Treasury & Banking -->
            @php
                $canMoneyNav = $navActor->hasAnyPermission(['money.cash.view', 'money.bank.view', 'money.check.view', 'money.transfer.view']);
                $treasuryActive = request()->routeIs('money.*', 'expenses.*');
            @endphp
            @if($canMoneyNav || $navActor->can('money.expense.view'))
            <div class="space-y-1">
                <button type="button" @click="toggleGroup('treasury', {{ $treasuryActive ? 'true' : 'false' }})" :aria-expanded="isGroupOpen('treasury', {{ $treasuryActive ? 'true' : 'false' }}).toString()" aria-controls="sidebar-group-treasury"
                        :class="sidebarCollapsed ? 'shell:hidden' : ''"
                        class="w-full flex items-center justify-between px-3 py-1 text-sm font-semibold text-text-muted hover:text-text-primary transition-colors cursor-pointer select-none">
                    <span>{{ __('app.nav_group_treasury_reports') }}</span>
                    <x-icon name="chevron-down" class="size-4.5 transition-transform motion-reduce:transition-none"
                            ::class="isGroupOpen('treasury', {{ $treasuryActive ? 'true' : 'false' }}) ? 'rotate-180' : ''" />
                </button>
                <div id="sidebar-group-treasury" x-show="isGroupOpen('treasury', {{ $treasuryActive ? 'true' : 'false' }})"
                     class="space-y-0.5">
                    @if($canMoneyNav)
                    @php
                        $moneyOverviewActive = request()->routeIs('money.overview', 'money.cash', 'money.bank', 'money.accounts.*', 'money.transfers.*');
                    @endphp
                    <a href="{{ route('money.overview') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ $moneyOverviewActive ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_treasury_banks') }}" aria-label="{{ __('app.nav_treasury_banks') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ $moneyOverviewActive ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="bank" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_treasury_banks') }}</span>
                        </div>
                    </a>
                    @endif
                    @can('money.check.view')
                    <a href="{{ route('money.checks.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('money.checks.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_checkbook') }}" aria-label="{{ __('app.nav_checkbook') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('money.checks.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="check" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_checkbook') }}</span>
                        </div>
                    </a>
                    @endcan
                    @can('money.expense.view')
                    <a href="{{ route('expenses.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('expenses.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_expenses') }}" aria-label="{{ __('app.nav_expenses') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('expenses.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="receipt" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_expenses') }}</span>
                        </div>
                    </a>
                    @endcan
                </div>
            </div>
            @endif

            <!-- HR & Payroll -->
            @can('employees.view')
            @php
                $hrActive = request()->routeIs('employees.*', 'payroll.*');
            @endphp
            <div class="space-y-1">
                <button type="button" @click="toggleGroup('hr', {{ $hrActive ? 'true' : 'false' }})" :aria-expanded="isGroupOpen('hr', {{ $hrActive ? 'true' : 'false' }}).toString()" aria-controls="sidebar-group-hr"
                        :class="sidebarCollapsed ? 'shell:hidden' : ''"
                        class="w-full flex items-center justify-between px-3 py-1 text-sm font-semibold text-text-muted hover:text-text-primary transition-colors cursor-pointer select-none">
                    <span>{{ __('app.nav_group_hr_payroll') }}</span>
                    <x-icon name="chevron-down" class="size-4.5 transition-transform motion-reduce:transition-none"
                            ::class="isGroupOpen('hr', {{ $hrActive ? 'true' : 'false' }}) ? 'rotate-180' : ''" />
                </button>
                <div id="sidebar-group-hr" x-show="isGroupOpen('hr', {{ $hrActive ? 'true' : 'false' }})"
                     class="space-y-0.5">
                    <a href="{{ route('employees.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('employees.*', 'payroll.*') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_employees') }}" aria-label="{{ __('app.nav_employees') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-text-primary font-semibold transition-colors
                              {{ request()->routeIs('employees.*', 'payroll.*') ? 'bg-primary-50 text-primary font-bold' : '' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="users" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_employees') }}</span>
                        </div>
                    </a>
                </div>
            </div>
            @endcan

            <!-- System -->
            @php
                $canSettingsNav = $activeCompany && $navActor->can('view', $activeCompany);
                $canPlatformNav = \App\Models\PlatformOperatorGrant::query()->where('user_id', auth()->id())->where('active', true)->whereJsonContains('permissions', 'company.read')->exists();
                $systemActive = request()->routeIs('settings.*', 'profile', 'platform.*');
            @endphp
            @if($canSettingsNav || $canPlatformNav)
            <div class="space-y-1 pt-1">
                <button type="button" @click="toggleGroup('system', {{ $systemActive ? 'true' : 'false' }})" :aria-expanded="isGroupOpen('system', {{ $systemActive ? 'true' : 'false' }}).toString()" aria-controls="sidebar-group-system"
                        :class="sidebarCollapsed ? 'shell:hidden' : ''"
                        class="w-full flex items-center justify-between px-3 py-1 text-sm font-semibold text-text-muted hover:text-text-primary transition-colors cursor-pointer select-none">
                    <span>{{ __('app.nav_group_system') }}</span>
                    <x-icon name="chevron-down" class="size-4.5 transition-transform motion-reduce:transition-none"
                            ::class="isGroupOpen('system', {{ $systemActive ? 'true' : 'false' }}) ? 'rotate-180' : ''" />
                </button>
                <div id="sidebar-group-system" x-show="isGroupOpen('system', {{ $systemActive ? 'true' : 'false' }})"
                     class="space-y-0.5">
                    @if($canPlatformNav)
                        <a href="{{ route('platform.index') }}" aria-current="{{ request()->routeIs('platform.*') ? 'page' : 'false' }}"
                           :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                           title="{{ __('platform.title') }}" aria-label="{{ __('platform.title') }}"
                           class="flex min-h-11 items-center gap-2.5 px-3 rounded-control text-text-secondary hover:bg-surface-soft hover:text-primary font-semibold transition-colors">
                            <x-icon name="shield" class="w-4.5 h-4.5 shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('platform.title') }}</span>
                        </a>
                    @endif
                    @if($canSettingsNav)
                    <a href="{{ route('settings.index') }}" @if($softNavigationFromReadPage) wire:navigate @endif aria-current="{{ request()->routeIs('settings.*', 'profile') ? 'page' : 'false' }}"
                       :class="sidebarCollapsed ? 'shell:justify-center shell:px-0' : ''"
                       title="{{ __('app.nav_settings') }}" aria-label="{{ __('app.nav_settings') }}"
                       class="flex items-center justify-between min-h-11 px-3 rounded-control font-semibold transition-colors
                              {{ request()->routeIs('settings.*', 'profile') ? 'bg-primary-50 text-primary font-bold' : 'text-text-secondary hover:bg-surface-soft hover:text-text-primary' }}">
                        <div class="flex items-center gap-2.5">
                            <x-icon name="settings" class="w-4.5 h-4.5 text-primary shrink-0" />
                            <span :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('app.nav_settings') }}</span>
                        </div>
                    </a>
                    @endif
                </div>
            </div>
            @endif
        </div>

        <div class="p-3 px-4 border-t border-border text-xs text-text-muted bg-surface-soft/40 flex items-center justify-between gap-2"
             :class="sidebarCollapsed ? 'shell:flex-col shell:px-1' : ''">
            <button type="button"
                    data-report-problem-trigger
                    @click="if (mobileMenuOpen) { mobileMenuOpen = false; }"
                    :class="sidebarCollapsed ? 'shell:justify-center shell:px-0 shell:w-9' : ''"
                    title="{{ __('diagnostics.help_title') }}"
                    aria-label="{{ __('diagnostics.help_title') }}"
                    class="inline-flex min-h-11 items-center gap-2 rounded-control px-2 text-xs font-semibold text-text-secondary hover:bg-surface hover:text-text-primary transition-colors cursor-pointer min-w-0">
                <x-icon name="help" class="w-4 h-4 shrink-0" />
                <span class="truncate" :class="sidebarCollapsed ? 'shell:hidden' : ''">{{ __('diagnostics.help_title') }}</span>
            </button>
            <button @click="toggleSidebarCollapse"
                    type="button"
                    class="hidden shell:flex items-center justify-center w-7 h-7 rounded hover:bg-surface text-text-secondary hover:text-text-primary transition-colors cursor-pointer"
                    :title="sidebarCollapsed ? '{{ __('app.expand_sidebar') }}' : '{{ __('app.collapse_sidebar') }}'"
                    aria-label="{{ __('app.toggle_sidebar') }}">
                <x-icon name="chevron" class="w-4 h-4 transition-transform duration-200"
                        ::class="sidebarCollapsed ? '{{ $isRtl ? 'rotate-180' : '' }}' : '{{ $isRtl ? '' : 'rotate-180' }}'" />
            </button>
        </div>
    </aside>

    <!-- Top Bar -->
    <header class="app-topbar fixed top-0 z-30 h-[var(--app-header)] bg-surface border-b border-border flex items-center justify-between px-4 sm:px-6 gap-4">

        <!-- Left / Start Area (Mobile button + Search) -->
        <div class="flex items-center gap-3 flex-1 min-w-0">
            <button @click="toggleMobileMenu($event.currentTarget)" :aria-expanded="mobileMenuOpen.toString()" aria-controls="app-sidebar" aria-label="{{ __('app.open_navigation') }}"
                    type="button"
                    class="shell:hidden w-[44px] h-[44px] shrink-0 rounded-control flex items-center justify-center text-text-secondary hover:bg-surface-soft">
                <x-icon name="menu" class="w-5 h-5" />
            </button>

            <!-- Desktop Collapse Toggle -->
            <button @click="toggleSidebarCollapse"
                    type="button"
                    class="hidden shell:flex w-10 h-10 rounded-control items-center justify-center text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer shrink-0"
                    :aria-expanded="(!sidebarCollapsed).toString()"
                    :title="sidebarCollapsed ? '{{ __('app.expand_sidebar') }}' : '{{ __('app.collapse_sidebar') }}'"
                    aria-label="{{ __('app.toggle_sidebar') }}">
                <x-icon name="menu" class="w-4.5 h-4.5" />
            </button>

            <a href="{{ route('dashboard') }}" @if($softNavigationFromReadPage) wire:navigate @endif title="{{ $companyLabel }}"
               class="app-company flex min-w-0 flex-col items-start justify-center text-sm font-bold text-text-primary hover:text-primary">
                @if($activeCompany)
                    <span class="sr-only">{{ __('auth.current_company') }}</span>
                @endif
                <bdi class="max-w-full truncate">{{ $companyLabel }}</bdi>
                @if($companyDetail)
                    <bdi dir="ltr" class="max-w-full font-mono text-xs font-medium leading-tight text-text-secondary tabular-nums [overflow-wrap:anywhere]">{{ $companyDetail }}</bdi>
                @endif
            </a>
        </div>

        <!-- Right / End Area (Actions + User Profile) -->
        <div class="flex items-center gap-2 sm:gap-3 shrink-0">

            @if($isSupportView)
                <span class="rounded-control border border-primary/20 bg-primary-50 px-3 py-2 text-xs font-bold text-primary">{{ __('support.title') }}</span>
            @endif

            @php
                $quickActions = [];
                if ($navActor->can('sales.invoice.create')) {
                    $quickActions[] = ['invoices.create', 'plus', __('dashboard.new_sale')];
                }
                if ($canCreatePurchaseNav) {
                    $quickActions[] = ['purchases.create', 'cart', __('dashboard.new_purchase')];
                }
                if ($navActor->can('money.receipt.create')) {
                    $quickActions[] = ['payments.create', 'money', __('app.receive_money')];
                }
                if ($navActor->can('money.vendor_payment.create') && $navActor->can('purchasing.cost.view')) {
                    $quickActions[] = ['vendor-payments.create', 'truck', __('app.pay_supplier')];
                }
                if ($navActor->can('money.expense.manage')) {
                    $quickActions[] = ['expenses.create', 'receipt', __('expenses.expense')];
                }
            @endphp
            @if ($quickActions)
                <details class="relative app-quick-add"
                         x-data="accountingQuickAdd"
                         x-ref="quickAdd"
                         @toggle.self="syncSheet()"
                         @resize.window="syncSheet()"
                         @click.outside="close(false)"
                         @focusin.outside="close(false)"
                         @keydown="handleKeydown($event)">
                    <summary x-ref="trigger" aria-label="{{ __('app.quick_add') }}" class="app-quick-add-trigger">
                        <x-icon name="plus" class="w-4 h-4" aria-hidden="true" />
                        <span class="hidden sm:inline">{{ __('app.quick_add') }}</span>
                    </summary>
                    <div class="app-quick-add-panel" @click.self="close()">
                        <div class="app-quick-actions" x-trap.inert.noscroll.noreturn="sheet"
                             :role="sheet ? 'dialog' : 'group'" :aria-modal="sheet ? 'true' : null"
                             aria-label="{{ __('app.quick_add') }}">
                            <div class="app-quick-heading">
                                <h2>{{ __('app.create') }}</h2>
                                <button type="button" aria-label="{{ __('workflow.close') }}" @click="close()">
                                    <x-icon name="close" class="size-5" aria-hidden="true" />
                                </button>
                            </div>
                            @foreach ($quickActions as [$destination, $symbol, $label])
                                <a href="{{ route($destination) }}" @click="close(false)">
                                    <x-icon :name="$symbol" class="size-5 shrink-0" aria-hidden="true" />
                                    {{ $label }}
                                </a>
                            @endforeach
                        </div>
                    </div>
                </details>
            @endif

            @if ($assistantWorkspace && ! $assistantWorkspace['full'])
                <button type="button" class="aw-trigger" aria-haspopup="dialog" @click="$dispatch('ai-open-assistant')"
                        title="{{ __('assistant_workspace.open') }}" aria-label="{{ __('assistant_workspace.open') }}">
                    <x-icon name="message" aria-hidden="true" />
                    <span>{{ __('assistant_workspace.short') }}</span>
                </button>
            @endif

            <livewire:global-search />

            @if (! $isSupportView)
            <!-- Language Switcher -->
            @if ($isRtl)
                @if ($englishEnabled)
                    <form method="POST" action="{{ route('locale.switch') }}" class="app-locale-switch inline">
                        @csrf
                        <input type="hidden" name="locale" value="en">
                        <button type="submit"
                           class="min-h-11 px-2.5 rounded-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary flex items-center gap-1.5 transition-colors cursor-pointer"
                           title="{{ __('app.switch_language') }}">
                            <x-icon name="globe" class="w-4 h-4 text-text-muted" />
                            <span class="font-bold">EN</span>
                        </button>
                    </form>
                @endif
            @else
                <form method="POST" action="{{ route('locale.switch') }}" class="app-locale-switch inline">
                    @csrf
                    <input type="hidden" name="locale" value="ar">
                    <button type="submit"
                       class="min-h-11 px-2.5 rounded-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft hover:text-text-primary flex items-center gap-1.5 transition-colors cursor-pointer"
                       title="{{ __('app.switch_language') }}">
                        <x-icon name="globe" class="w-4 h-4 text-text-muted" />
                        <span class="font-bold">عربي</span>
                    </button>
                </form>
            @endif

            <!-- User Menu Dropdown -->
            <div class="relative" x-data="accountingUserMenu" @click.outside="close(false)"
                 @focusin.outside="close(false)"
                 @keydown="handleKeydown($event)">
                <button @click="toggle()"
                        x-ref="userMenuTrigger" :aria-expanded="openUserMenu.toString()"
                        aria-controls="account-options" aria-label="{{ __('app.account_menu', ['name' => auth()->user()->name ?? __('app.user_default_name')]) }}"
                        type="button"
                        class="flex items-center justify-center gap-2.5 py-1 px-1 sm:px-2 rounded-control hover:bg-surface-soft transition-colors text-right">
                    <div class="w-[34px] h-[34px] rounded-full bg-surface-soft text-text-primary font-extrabold text-xs grid place-items-center shrink-0">
                        {{ mb_substr(auth()->user()->name ?? 'AM', 0, 2) }}
                    </div>
                    <div class="hidden md:block shell:hidden xl:block text-start leading-tight max-w-[160px]">
                        <div class="text-xs font-extrabold text-text-primary truncate">
                            {{ auth()->user()->name ?? __('app.user_default_name') }}
                        </div>
                        <div class="text-xs text-text-muted truncate" dir="ltr" title="{{ auth()->user()->email }}">
                            {{ auth()->user()->email }}
                        </div>
                    </div>
                </button>

                <!-- Dropdown panel -->
                <div id="account-options" x-show="openUserMenu" :inert="!openUserMenu"
                     x-transition:enter="transition ease-out duration-100"
                     x-transition:enter-start="transform opacity-0 scale-95"
                     x-transition:enter-end="transform opacity-100 scale-100"
                     x-transition:leave="transition ease-in duration-75"
                     x-transition:leave-start="transform opacity-100 scale-100"
                     x-transition:leave-end="transform opacity-0 scale-95"
                     class="absolute end-0 mt-2 w-48 max-w-[calc(100vw-16px)] rounded-card bg-surface border border-border-control py-1 text-sm z-50"
                     style="display: none;"
                     @click="close(false)">
                    <a href="{{ route('profile') }}" class="flex items-center px-4 py-2 hover:bg-surface-soft text-text-secondary hover:text-text-primary">
                        {{ __('app.profile') }}
                    </a>
                    <button type="button"
                            data-report-problem-trigger
                            class="w-full text-start px-4 py-2 hover:bg-surface-soft text-text-secondary hover:text-text-primary cursor-pointer">
                        {{ __('diagnostics.help_title') }}
                    </button>
                    <div class="border-t border-border my-1"></div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="w-full text-start px-4 py-2 hover:bg-danger-bg text-danger font-semibold">
                            {{ __('app.logout') }}
                        </button>
                    </form>
                </div>
            </div>
            @endif
        </div>
    </header>

    <!-- Main Content Wrapper -->
    <div class="app-content-shell min-h-screen pt-[var(--app-header)]">
        <a href="#app-main" class="app-skip-link">{{ __('app.skip_content') }}</a>
        <main id="app-main" tabindex="-1"
              @if(request()->routeIs('invoices.create', 'purchases.create', 'quotations.create', 'products.create',
                  'inventory.adjustments.create', 'inventory.opening-stock.create', 'inventory.transfers.create',
                  'accounting.opening-balances.trade', 'employees.create', 'payroll.advances.create',
                  'payroll.salary-entries.create', 'payroll.salary-payments.create', 'money.transfers.create'))
                  data-entry-start="first"
              @endif
              class="max-w-[1536px] mx-auto p-3 sm:p-5 shell:p-6">
            @include('platform.subscriptions.tenant-notice')
            @if($isSupportView)
                @include('platform.support-banner')
            @endif
            @unless ($assistantWorkspace['full'] ?? false)
                {{ $slot }}
            @endunless
            @if ($assistantWorkspace)
                @include('assistant.entry', ['workspace' => $assistantWorkspace])
            @elseif (! $assistantRollout)
                @php($assistantContext = request()->routeIs('invoices.create') ? 'sales' : (request()->routeIs('purchases.create') ? 'purchase' : 'auto'))
                @if (app(\App\Application\AI\AiGovernance::class)->canPresentLauncher($activeCompany, auth()->user(), $assistantContext))
                    @if ((request()->routeIs('settings.ai') || (request()->routeIs('settings.index') && request()->query('section') === 'ai')) && request()->boolean('open_assistant'))
                        <livewire:ai.assistant-launcher :context="$assistantContext" :open-on-mount="true" />
                    @else
                        <livewire:ai.assistant-entry :context="$assistantContext" />
                    @endif
                @endif
            @endif
        </main>
    </div>

    @include('layouts.mobile-navigation', [
        'mobileSales' => $canInvoicesNav,
        'mobileProducts' => $canProductsNav,
        'mobileMoney' => $canMoneyNav,
        'mobilePurchase' => $canCreatePurchaseNav,
    ])

    <x-problem-reporter />

    @livewireScripts
</body>
</html>
