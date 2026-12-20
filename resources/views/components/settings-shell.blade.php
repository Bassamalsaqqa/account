@props(['activeSection' => 'identity', 'company' => null])

<div class="space-y-3 md:space-y-6">

    <!-- Page Header & Breadcrumbs -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-2 md:pb-4 border-b border-border">
        <div class="min-w-0">
            <!-- Breadcrumb -->
            <nav class="flex flex-wrap items-center gap-1.5 text-sm lg:text-xs text-text-secondary mb-1.5 font-medium" aria-label="{{ __('settings.breadcrumb_settings') }}">
                <a href="{{ route('dashboard') }}" class="inline-flex items-center min-h-11 lg:min-h-6 hover:text-primary transition-colors">{{ __('settings.breadcrumb_dashboard') }}</a>
                <span class="text-text-muted/60" aria-hidden="true">/</span>
                <a href="{{ route('settings.index') }}" class="text-text-secondary font-bold inline-flex items-center min-h-11 lg:min-h-6 hover:text-primary transition-colors">{{ __('settings.breadcrumb_settings') }}</a>
                @if ($activeSection !== 'identity')
                    <span class="hidden md:inline text-text-muted/60" aria-hidden="true">/</span>
                    <span class="hidden md:inline text-primary font-bold" aria-current="page">
                        {{ $currentSectionLabel() }}
                    </span>
                @endif
            </nav>

            <!-- Title & Active Company Identity -->
            <div class="flex flex-wrap items-center gap-2.5 min-w-0">
                <h1 class="text-xl md:text-2xl font-bold text-text-primary tracking-tight leading-tight min-w-0 break-words">
                    {{ __('settings.title') }}
                </h1>
                @if ($company)
                    <x-badge variant="neutral">{{ $company->displayName() }}</x-badge>
                @endif
            </div>
        </div>
    </div>

    <details data-settings-menu class="group md:hidden rounded-card border border-border bg-surface"
             x-data @keydown.escape.stop="if ($el.open) { $el.open = false; $refs.sectionSummary.focus() }">
        <summary x-ref="sectionSummary" class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-3 py-2 text-sm font-semibold text-text-secondary [&::-webkit-details-marker]:hidden">
            <x-icon name="menu" class="size-5 shrink-0" />
            <span class="sr-only">{{ __('settings.sections') }}</span>
            <span class="min-w-0 flex-1 break-words text-text-primary">{{ $currentSectionLabel() }}</span>
            <x-icon name="chevron-down" class="size-5 shrink-0 group-open:rotate-180" />
        </summary>
        <div class="border-t border-border p-2">
            <x-settings-sections :grouped-sections="$groupedSections" :active-section="$activeSection" />
        </div>
    </details>

    <!-- Master Two-Column Layout (Desktop Categorized Section Index, Active Content) -->
    <div class="grid grid-cols-1 md:grid-cols-12 gap-6 items-start">

        <!-- Left / Start Column: Categorized Settings Section Index (Desktop Sidebar) -->
        <aside class="hidden md:block md:col-span-4 lg:col-span-3 sticky top-20 max-h-[calc(100dvh-112px)] overflow-y-auto space-y-4 shrink-0"
               x-data="accountingSettingsNavigation" x-init="$nextTick(() => restoreScroll())"
               @scroll.debounce.150ms="saveScroll()" @click.capture="saveScroll()">
            <div class="bg-surface border border-border rounded-card p-3 shadow-panel">
                <div class="mb-2 px-3 py-2 text-xs font-bold text-text-muted border-b border-border/60">
                    {{ __('settings.breadcrumb_settings') }}
                </div>
                <x-settings-sections :grouped-sections="$groupedSections" :active-section="$activeSection" />
            </div>
        </aside>

        <!-- Right / End Column: Active Section Content -->
        <div class="md:col-span-8 lg:col-span-9 min-w-0 space-y-6" wire:key="settings-pane-{{ $activeSection }}">
            {{ $slot }}
        </div>

    </div>

</div>
