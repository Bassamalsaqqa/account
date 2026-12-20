@props(['activeSection' => 'identity', 'company' => null])

@php
    $showSections = count($sections) > 1;
    $sectionLabel = $currentSectionLabel();
@endphp

<div class="space-y-3 md:space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 border-b border-border pb-2">
        <div class="flex min-w-0 flex-wrap items-center gap-2.5">
            <h1 class="min-w-0 wrap-anywhere text-xl font-bold leading-tight text-text-primary md:text-2xl">
                {{ $showSections ? __('settings.title') : $sectionLabel }}
            </h1>
            @if ($company)
                <x-badge variant="neutral" class="min-w-0 max-w-full">
                    <bdi class="min-w-0 wrap-anywhere">{{ $company->displayName() }}</bdi>
                </x-badge>
            @endif
        </div>

        @if ($company)
            <nav class="flex min-w-0 flex-wrap items-center gap-2 text-sm font-medium text-text-secondary" aria-label="{{ __('settings.breadcrumb_settings') }}">
                <a href="{{ route('dashboard') }}" class="inline-flex min-h-11 items-center hover:text-primary hover:underline lg:pointer-fine:min-h-9">{{ __('settings.breadcrumb_dashboard') }}</a>
                @if (isset($sections['identity']) && $activeSection !== 'identity')
                    <span aria-hidden="true">/</span>
                    <a href="{{ route('settings.index') }}" class="inline-flex min-h-11 items-center hover:text-primary hover:underline lg:pointer-fine:min-h-9">{{ __('settings.breadcrumb_settings') }}</a>
                @endif
                @if ($showSections)
                    <span class="hidden md:inline" aria-hidden="true">/</span>
                    <span class="hidden min-w-0 wrap-anywhere font-bold text-primary md:inline" aria-current="page">{{ $sectionLabel }}</span>
                @endif
            </nav>
        @endif
    </div>

    <div @class(['grid grid-cols-1 items-start gap-3 md:gap-6', 'md:grid-cols-12' => $showSections])>
        @if ($showSections)
            <a class="app-skip-link" href="#settings-content">{{ __('settings.skip_to_section', ['section' => $sectionLabel]) }}</a>

            <div id="settings-navigation" tabindex="-1" role="group" aria-label="{{ __('settings.sections') }}"
                 class="min-w-0 scroll-mt-20 rounded-card focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary md:sticky md:top-20 md:col-span-4 lg:col-span-3">
                <details data-settings-menu class="group/menu rounded-card border border-border-control bg-surface md:hidden"
                         x-data @keydown.escape.stop="if ($el.open) { $el.open = false; $refs.sectionSummary.focus() }">
                    <summary x-ref="sectionSummary" class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-card px-3 py-2 text-sm font-semibold hover:bg-surface-soft active:bg-primary-50 [&::-webkit-details-marker]:hidden">
                        <x-icon name="menu" aria-hidden="true" class="size-5 shrink-0 text-primary" />
                        <span class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-2 wrap-anywhere">
                            <span class="font-bold text-primary">{{ __('settings.sections') }}</span>
                            <span class="text-text-secondary">{{ $sectionLabel }}</span>
                        </span>
                        <x-icon name="chevron-down" aria-hidden="true" class="size-5 shrink-0 group-open/menu:rotate-180" />
                    </summary>
                    <div class="border-t border-border p-2">
                        <x-settings-sections :grouped-sections="$groupedSections" :active-section="$activeSection" />
                    </div>
                </details>

                <aside class="hidden max-h-[calc(100dvh-112px)] overflow-y-auto rounded-card border border-border bg-surface p-2 shadow-panel md:block"
                       x-data="accountingSettingsNavigation" x-init="$nextTick(() => restoreScroll())"
                       @scroll.debounce.150ms="saveScroll()" @click.capture="saveScroll()">
                    <x-settings-sections :grouped-sections="$groupedSections" :active-section="$activeSection" />
                </aside>
            </div>
        @endif

        <section id="settings-content" tabindex="-1" aria-label="{{ $sectionLabel }}" wire:key="settings-pane-{{ $activeSection }}"
                 @class(['min-w-0 scroll-mt-20 space-y-5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary', 'md:col-span-8 lg:col-span-9' => $showSections])>
            {{ $slot }}

            @if ($showSections)
                <a href="#settings-navigation" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-primary hover:underline active:text-primary-hover lg:pointer-fine:min-h-9">
                    <x-icon name="arrow-up" aria-hidden="true" class="size-4.5 shrink-0" />
                    {{ __('settings.back_to_all_settings') }}
                </a>
            @endif
        </section>
    </div>
</div>
