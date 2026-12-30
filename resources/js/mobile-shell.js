import { mobileActionFocus } from './mobile-action-focus.js';

// Viewport geometry affects presentation only; transaction values stay on Livewire.
export function mobileShell(browser = window, page = document) {
    let viewportChanged;
    let focusChanged;
    let navigating;
    let actionFocus;
    let menuOpener;
    const layout = browser.matchMedia?.('(width < 68.1875rem)');
    const isMobileLayout = () => layout?.matches ?? browser.innerWidth < 1091;
    return {
        mobileMenuOpen: false,
        mobileLayout: isMobileLayout(),
        sidebarCollapsed: (() => {
            try {
                return browser.localStorage?.getItem('accounting.sidebar.collapsed') === 'true';
            } catch {
                return false;
            }
        })(),
        toggleMobileMenu(trigger) {
            if (this.mobileMenuOpen) return this.closeMobileMenu();
            menuOpener = trigger;
            this.mobileMenuOpen = true;
        },
        closeMobileMenu() {
            if (!this.mobileMenuOpen) return;
            this.mobileMenuOpen = false;
            const trigger = menuOpener;
            menuOpener = null;
            this.$nextTick(() => {
                if (this.mobileMenuOpen || !this.mobileLayout) return;
                if (page.activeElement === page.body || page.activeElement?.closest?.('#app-sidebar')) {
                    const opener = trigger?.isConnected && trigger.getClientRects().length
                        ? trigger
                        : page.querySelector('header [aria-controls="app-sidebar"]');
                    opener?.focus({preventScroll: true});
                }
            });
        },
        toggleSidebarCollapse() {
            this.sidebarCollapsed = !this.sidebarCollapsed;
            page.documentElement.setAttribute?.('data-sidebar-collapsed', String(this.sidebarCollapsed));
            try {
                browser.localStorage?.setItem('accounting.sidebar.collapsed', JSON.stringify(this.sidebarCollapsed));
            } catch {}
        },
        init() {
            page.documentElement.setAttribute?.('data-sidebar-collapsed', String(this.sidebarCollapsed));
            actionFocus = mobileActionFocus(browser, page);
            viewportChanged = () => {
                this.mobileLayout = isMobileLayout();
                const editing = page.activeElement?.matches('input, textarea, select, [contenteditable="true"]');
                const viewport = browser.visualViewport;
                const keyboard = this.mobileLayout && editing && viewport && browser.innerHeight - viewport.height > 150;
                page.documentElement.classList.toggle('mobile-keyboard-open', Boolean(keyboard));
                if (!this.mobileLayout) this.mobileMenuOpen = false;
                actionFocus.schedule();
            };
            focusChanged = () => browser.requestAnimationFrame(viewportChanged);
            navigating = () => {
                this.mobileMenuOpen = false;
            };
            browser.addEventListener('resize', viewportChanged);
            layout?.addEventListener('change', viewportChanged);
            browser.visualViewport?.addEventListener('resize', viewportChanged);
            page.addEventListener('focusin', focusChanged);
            page.addEventListener('focusout', focusChanged);
            page.addEventListener('livewire:navigating', navigating);
            viewportChanged();
        },
        destroy() {
            browser.removeEventListener('resize', viewportChanged);
            layout?.removeEventListener('change', viewportChanged);
            browser.visualViewport?.removeEventListener('resize', viewportChanged);
            page.removeEventListener('focusin', focusChanged);
            page.removeEventListener('focusout', focusChanged);
            page.removeEventListener('livewire:navigating', navigating);
            page.documentElement.classList.remove('mobile-keyboard-open');
            actionFocus?.destroy();
        },
    };
}

export function navigationScrollMemory(key, browser = window) {
    return {
        restoreScroll() {
            try {
                const saved = Number(browser.sessionStorage?.getItem(key) ?? '0');
                if (this.$el && Number.isFinite(saved) && saved >= 0) this.$el.scrollTop = saved;
            } catch {}
        },
        saveScroll() {
            try {
                if (this.$el) browser.sessionStorage?.setItem(key, String(this.$el.scrollTop));
            } catch {}
        },
    };
}

export function sidebarNavigation(browser = window) {
    const read = (key, fallback) => {
        try { return browser.sessionStorage?.getItem(key) ?? fallback; }
        catch { return fallback; }
    };
    const write = (key, value) => {
        try { browser.sessionStorage?.setItem(key, value); } catch {}
    };
    let openGroups = {};
    try {
        const parsed = JSON.parse(read('accounting.sidebar.open', '{}'));
        if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) openGroups = parsed;
    } catch {}
    return {
        ...navigationScrollMemory('accounting.sidebar.scroll', browser),
        openGroups,
        isGroupOpen(key, isRouteActive) {
            if (!this.mobileLayout && this.sidebarCollapsed) return true;
            return typeof this.openGroups[key] === 'boolean' ? this.openGroups[key] : true;
        },
        toggleGroup(key, isRouteActive) {
            this.openGroups[key] = !this.isGroupOpen(key, isRouteActive);
            write('accounting.sidebar.open', JSON.stringify(this.openGroups));
        },
    };
}

export function quickAddMenu(browser = window, page = document) {
    let onNav;
    return {
        sheet: false,
        syncSheet() {
            const wasSheet = this.sheet;
            this.sheet = this.isOpen() && browser.matchMedia('(max-width: 720px)').matches;
            if (wasSheet && !this.sheet && this.isOpen()) {
                // Desktop hides the sheet close button. Keep Escape reachable
                // when that change drops focus back onto the page.
                this.$nextTick(() => {
                    if (!this.sheet && this.isOpen() && page.activeElement === page.body) {
                        this.$refs.trigger?.focus({preventScroll: true});
                    }
                });
            }
        },
        init() {
            onNav = () => this.close(false);
            page.addEventListener('livewire:navigating', onNav);
            browser.addEventListener('popstate', onNav);
            if (typeof this.$cleanup === 'function') {
                this.$cleanup(() => this.destroy());
            }
        },
        destroy() {
            if (onNav) {
                page.removeEventListener('livewire:navigating', onNav);
                browser.removeEventListener('popstate', onNav);
            }
        },
        isOpen() {
            return this.$el ? this.$el.hasAttribute('open') : false;
        },
        close(returnFocus = true) {
            if (!this.isOpen()) return;
            const wasSheet = this.sheet;
            this.sheet = false;
            this.$el.removeAttribute('open');
            if (!returnFocus) return;
            if (!wasSheet) {
                this.$refs.trigger?.focus();
                return;
            }
            // Alpine must release the sheet's focus trap before the trigger can receive focus.
            this.$nextTick(() => {
                if (!this.isOpen() && (page.activeElement === page.body || this.$el.contains(page.activeElement))) {
                    this.$refs.trigger?.focus({preventScroll: true});
                }
            });
        },
        handleKeydown(event) {
            if (event.key === 'Escape' && this.isOpen()) {
                event.preventDefault();
                event.stopPropagation();
                this.close(true);
            }
        },
    };
}

export function userMenu(browser = window, page = document) {
    let onNav;
    return {
        openUserMenu: false,
        init() {
            onNav = () => this.close(false);
            page.addEventListener('livewire:navigating', onNav);
            browser.addEventListener('popstate', onNav);
            if (typeof this.$cleanup === 'function') {
                this.$cleanup(() => this.destroy());
            }
        },
        destroy() {
            if (onNav) {
                page.removeEventListener('livewire:navigating', onNav);
                browser.removeEventListener('popstate', onNav);
            }
        },
        toggle() {
            this.openUserMenu = !this.openUserMenu;
        },
        close(returnFocus = true) {
            if (this.openUserMenu) {
                this.openUserMenu = false;
                if (returnFocus) {
                    this.$refs.userMenuTrigger?.focus?.();
                }
            }
        },
        handleKeydown(event) {
            if (event.key === 'Escape' && this.openUserMenu) {
                event.preventDefault();
                event.stopPropagation();
                this.close(true);
            }
        },
    };
}

export function dropdownMenu(browser = window, page = document) {
    let onNav;
    return {
        open: false,
        init() {
            onNav = () => this.close(false);
            page.addEventListener('livewire:navigating', onNav);
            browser.addEventListener('popstate', onNav);
            if (typeof this.$cleanup === 'function') {
                this.$cleanup(() => this.destroy());
            }
        },
        destroy() {
            if (onNav) {
                page.removeEventListener('livewire:navigating', onNav);
                browser.removeEventListener('popstate', onNav);
            }
        },
        toggle() {
            this.open = !this.open;
        },
        close(returnFocus = true) {
            if (this.open) {
                this.open = false;
                if (returnFocus) {
                    const focusable = this.$refs.trigger?.querySelector?.('button, a, [tabindex]') || this.$refs.trigger;
                    focusable?.focus?.();
                }
            }
        },
        handleKeydown(event) {
            if (event.key === 'Escape' && this.open) {
                event.preventDefault();
                event.stopPropagation();
                this.close(true);
            }
        },
    };
}

if (typeof window !== 'undefined') {
    const register = () => {
        window.Alpine.data('accountingMobileShell', mobileShell);
        window.Alpine.data('accountingSidebarNavigation', sidebarNavigation);
        window.Alpine.data('accountingSettingsNavigation', () => navigationScrollMemory('accounting.settings.scroll'));
        window.Alpine.data('accountingQuickAdd', quickAddMenu);
        window.Alpine.data('accountingUserMenu', userMenu);
        window.Alpine.data('accountingDropdown', dropdownMenu);
    };
    if (window.Alpine) register();
    else document.addEventListener('alpine:init', register, { once: true });
}
