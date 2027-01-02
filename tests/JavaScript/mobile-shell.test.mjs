import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mobileShell, sidebarNavigation, quickAddMenu, userMenu, dropdownMenu } from '../../resources/js/mobile-shell.js';

test('sidebar navigation restores the bottom scroll position and saves before leaving', () => {
    const stored = new Map([['accounting.sidebar.scroll', '890']]);
    const nav = sidebarNavigation({ sessionStorage: {
        getItem: key => stored.get(key), setItem: (key, value) => stored.set(key, value),
    } });
    nav.$el = { scrollTop: 0 };
    nav.restoreScroll();
    assert.equal(nav.$el.scrollTop, 890);
    nav.$el.scrollTop = 940;
    nav.saveScroll();
    assert.equal(stored.get('accounting.sidebar.scroll'), '940');
});

test('sidebar remains usable with blocked or malformed storage and in collapsed mode', () => {
    const nav = sidebarNavigation({ get sessionStorage() { throw new Error('blocked'); } });
    nav.mobileLayout = false;
    nav.sidebarCollapsed = false;
    assert.equal(nav.isGroupOpen('sales', false), true);
    nav.toggleGroup('sales', false);
    assert.equal(nav.isGroupOpen('sales', false), false);
    nav.sidebarCollapsed = true;
    assert.equal(nav.isGroupOpen('sales', false), true);
    nav.sidebarCollapsed = false;
    assert.equal(nav.isGroupOpen('sales', true), false);
    nav.toggleGroup('sales', true);
    assert.equal(nav.isGroupOpen('sales', true), true);
    const corrupt = sidebarNavigation({ sessionStorage: { getItem: () => 'broken' } });
    assert.deepEqual(corrupt.openGroups, {});
});

test('mobileShell: defaults to false when localStorage is empty', () => {
    const fakeStorage = new Map();
    const fakeBrowser = {
        innerWidth: 1200,
        localStorage: {
            getItem: (k) => fakeStorage.get(k) ?? null,
            setItem: (k, v) => fakeStorage.set(k, String(v)),
        },
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const fakeDoc = {
        documentElement: { classList: { toggle: () => {}, remove: () => {} } },
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const shell = mobileShell(fakeBrowser, fakeDoc);
    assert.equal(shell.sidebarCollapsed, false);
    assert.equal(shell.mobileLayout, false);
});

test('the drawer follows the CSS breakpoint when the default browser font changes without a resize', () => {
    let changed;
    const media = {
        matches: true,
        addEventListener(type, listener) { if (type === 'change') changed = listener; },
        removeEventListener(type, listener) { if (type === 'change' && listener === changed) changed = null; },
    };
    const browser = {
        innerWidth: 1024, innerHeight: 768,
        matchMedia(query) { assert.ok(['(width < 68.1875rem)', '(width < 64rem)'].includes(query)); return media; },
        addEventListener() {}, removeEventListener() {}, requestAnimationFrame: () => 0, cancelAnimationFrame() {},
    };
    const page = {
        documentElement: { classList: { toggle() {}, remove() {} }, style: { removeProperty() {} } },
        addEventListener() {}, removeEventListener() {}, querySelector: () => null,
    };
    const shell = mobileShell(browser, page);
    shell.init();
    assert.equal(shell.mobileLayout, true);
    shell.mobileMenuOpen = true;
    media.matches = false;
    changed();
    assert.equal(shell.mobileLayout, false);
    assert.equal(shell.mobileMenuOpen, false);
    shell.destroy();
    assert.equal(changed, null);
});

test('mobileShell: loads sidebarCollapsed true from localStorage', () => {
    const fakeStorage = new Map([['accounting.sidebar.collapsed', 'true']]);
    const fakeBrowser = {
        innerWidth: 1200,
        localStorage: {
            getItem: (k) => fakeStorage.get(k) ?? null,
            setItem: (k, v) => fakeStorage.set(k, String(v)),
        },
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const fakeDoc = {
        documentElement: { classList: { toggle: () => {}, remove: () => {} } },
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const shell = mobileShell(fakeBrowser, fakeDoc);
    assert.equal(shell.sidebarCollapsed, true);
});

test('mobileShell: toggleSidebarCollapse toggles and persists state', () => {
    const fakeStorage = new Map();
    const fakeBrowser = {
        innerWidth: 1200,
        localStorage: {
            getItem: (k) => fakeStorage.get(k) ?? null,
            setItem: (k, v) => fakeStorage.set(k, String(v)),
        },
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const fakeDoc = {
        documentElement: { classList: { toggle: () => {}, remove: () => {} } },
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const shell = mobileShell(fakeBrowser, fakeDoc);
    assert.equal(shell.sidebarCollapsed, false);

    shell.toggleSidebarCollapse();
    assert.equal(shell.sidebarCollapsed, true);
    assert.equal(fakeStorage.get('accounting.sidebar.collapsed'), 'true');

    shell.toggleSidebarCollapse();
    assert.equal(shell.sidebarCollapsed, false);
    assert.equal(fakeStorage.get('accounting.sidebar.collapsed'), 'false');
});

test('mobileShell: gracefully handles corrupted localStorage JSON or storage errors', () => {
    const throwingBrowser = {
        innerWidth: 1200,
        localStorage: {
            getItem: () => '{invalid json}',
            setItem: () => { throw new Error('QuotaExceeded'); },
        },
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    const fakeDoc = {
        documentElement: { classList: { toggle: () => {}, remove: () => {} } },
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    const shell = mobileShell(throwingBrowser, fakeDoc);
    assert.equal(shell.sidebarCollapsed, false);
    assert.doesNotThrow(() => shell.toggleSidebarCollapse());
    assert.equal(shell.sidebarCollapsed, true);
});

test('mobileShell: closes mobile drawer on livewire:navigating and cleans up listener on destroy', () => {
    let navigatingListener = null;
    const fakeBrowser = {
        innerWidth: 390,
        innerHeight: 844,
        localStorage: { getItem: () => null, setItem: () => {} },
        addEventListener: () => {},
        removeEventListener: () => {},
        requestAnimationFrame: () => 0,
        cancelAnimationFrame: () => {},
    };
    const fakeDoc = {
        documentElement: {
            setAttribute: () => {},
            classList: { toggle: () => {}, remove: () => {} },
            style: { setProperty: () => {}, removeProperty: () => {} },
        },
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: (ev, fn) => { if (ev === 'livewire:navigating') navigatingListener = fn; },
        removeEventListener: (ev, fn) => { if (ev === 'livewire:navigating' && navigatingListener === fn) navigatingListener = null; },
    };

    const shell = mobileShell(fakeBrowser, fakeDoc);
    shell.init();
    shell.mobileMenuOpen = true;
    assert.equal(typeof navigatingListener, 'function');

    navigatingListener();
    assert.equal(shell.mobileMenuOpen, false);

    shell.destroy();
    assert.equal(navigatingListener, null);
});

test('quickAddMenu: opens, closes with focus return, dismisses on escape and navigation, and cleans up listeners', () => {
    let navigatingListener = null;
    let popstateListener = null;
    const insideMenu = {};
    const fakeDoc = {
        body: {},
        activeElement: insideMenu,
        addEventListener: (event, handler) => {
            if (event === 'livewire:navigating') navigatingListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'livewire:navigating' && navigatingListener === handler) navigatingListener = null;
        },
    };
    const fakeBrowser = {
        matchMedia: () => ({ matches: true }),
        addEventListener: (event, handler) => {
            if (event === 'popstate') popstateListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'popstate' && popstateListener === handler) popstateListener = null;
        },
    };

    let focused = false;
    const triggerEl = { focus: () => { focused = true; } };
    let hasOpenAttr = true;
    const detailsEl = {
        contains: element => element === insideMenu,
        hasAttribute: (attr) => attr === 'open' && hasOpenAttr,
        removeAttribute: (attr) => { if (attr === 'open') hasOpenAttr = false; },
        setAttribute: (attr) => { if (attr === 'open') hasOpenAttr = true; },
    };

    const menu = quickAddMenu(fakeBrowser, fakeDoc);
    menu.$el = detailsEl;
    menu.$refs = { trigger: triggerEl };
    let releaseTrap;
    menu.$nextTick = callback => { releaseTrap = callback; };

    let cleanupCallback = null;
    menu.$cleanup = (fn) => { cleanupCallback = fn; };
    menu.init();

    assert.equal(typeof navigatingListener, 'function');
    assert.equal(typeof popstateListener, 'function');
    assert.equal(menu.isOpen(), true);

    menu.syncSheet();
    assert.equal(menu.sheet, true);

    // Escape closes and returns focus
    let prevented = false;
    let stopped = false;
    menu.handleKeydown({ key: 'Escape', preventDefault: () => { prevented = true; }, stopPropagation: () => { stopped = true; } });
    assert.equal(menu.isOpen(), false);
    assert.equal(menu.sheet, false);
    assert.equal(focused, false);
    releaseTrap();
    menu.syncSheet();
    assert.equal(menu.sheet, false);
    assert.equal(prevented, true);
    assert.equal(stopped, true);
    assert.equal(focused, true);

    // Wait for the trap to release, then respect focus if the user has already moved elsewhere.
    for (const target of [fakeDoc.body, {}]) {
        hasOpenAttr = true;
        focused = false;
        menu.syncSheet();
        menu.close();
        fakeDoc.activeElement = target;
        releaseTrap();
        assert.equal(focused, target === fakeDoc.body);
    }

    // Reopen and test navigation dismissal (does not steal focus)
    hasOpenAttr = true;
    focused = false;
    assert.equal(menu.isOpen(), true);
    navigatingListener();
    assert.equal(menu.isOpen(), false);
    assert.equal(focused, false);

    // Teardown via cleanup callback cleans up
    cleanupCallback();
    assert.equal(navigatingListener, null);
    assert.equal(popstateListener, null);
});

test('userMenu: toggles, closes with focus return, dismisses on escape and navigation, and cleans up listeners', () => {
    let navigatingListener = null;
    let popstateListener = null;
    const fakeDoc = {
        addEventListener: (event, handler) => {
            if (event === 'livewire:navigating') navigatingListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'livewire:navigating' && navigatingListener === handler) navigatingListener = null;
        },
    };
    const fakeBrowser = {
        addEventListener: (event, handler) => {
            if (event === 'popstate') popstateListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'popstate' && popstateListener === handler) popstateListener = null;
        },
    };

    let focused = false;
    const triggerEl = { focus: () => { focused = true; } };

    const menu = userMenu(fakeBrowser, fakeDoc);
    menu.$refs = { userMenuTrigger: triggerEl };
    menu.init();

    assert.equal(menu.openUserMenu, false);
    menu.toggle();
    assert.equal(menu.openUserMenu, true);

    // Escape closes and returns focus
    let prevented = false;
    let stopped = false;
    menu.handleKeydown({ key: 'Escape', preventDefault: () => { prevented = true; }, stopPropagation: () => { stopped = true; } });
    assert.equal(menu.openUserMenu, false);
    assert.equal(prevented, true);
    assert.equal(stopped, true);
    assert.equal(focused, true);

    // Reopen and test popstate navigation dismissal
    menu.toggle();
    focused = false;
    assert.equal(menu.openUserMenu, true);
    popstateListener();
    assert.equal(menu.openUserMenu, false);
    assert.equal(focused, false);

    menu.destroy();
    assert.equal(navigatingListener, null);
    assert.equal(popstateListener, null);
});

test('dropdownMenu: toggles, closes with focus return, dismisses on escape and navigation, and cleans up listeners', () => {
    let navigatingListener = null;
    let popstateListener = null;
    const fakeDoc = {
        addEventListener: (event, handler) => {
            if (event === 'livewire:navigating') navigatingListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'livewire:navigating' && navigatingListener === handler) navigatingListener = null;
        },
    };
    const fakeBrowser = {
        addEventListener: (event, handler) => {
            if (event === 'popstate') popstateListener = handler;
        },
        removeEventListener: (event, handler) => {
            if (event === 'popstate' && popstateListener === handler) popstateListener = null;
        },
    };

    let buttonFocused = false;
    const buttonEl = { focus: () => { buttonFocused = true; } };
    const triggerEl = { querySelector: (sel) => sel.includes('button') ? buttonEl : null };

    const dropdown = dropdownMenu(fakeBrowser, fakeDoc);
    dropdown.$refs = { trigger: triggerEl };
    dropdown.init();

    assert.equal(dropdown.open, false);
    dropdown.toggle();
    assert.equal(dropdown.open, true);

    // Escape closes and returns focus
    dropdown.handleKeydown({ key: 'Escape', preventDefault: () => {}, stopPropagation: () => {} });
    assert.equal(dropdown.open, false);
    assert.equal(buttonFocused, true);

    // Navigation closes
    dropdown.toggle();
    buttonFocused = false;
    navigatingListener();
    assert.equal(dropdown.open, false);
    assert.equal(buttonFocused, false);

    dropdown.destroy();
    assert.equal(navigatingListener, null);
    assert.equal(popstateListener, null);
});

test('quick add keeps Escape reachable when the mobile close control disappears', () => {
    const body = {};
    const page = { body, activeElement: body };
    const menu = quickAddMenu({matchMedia: () => ({matches: false})}, page);
    let open = true;
    const trigger = {focus() { page.activeElement = this; }};
    menu.$el = {hasAttribute: () => open, removeAttribute: () => { open = false; }};
    menu.$refs = {trigger};
    menu.$nextTick = fn => fn();
    menu.sheet = true;
    menu.syncSheet();
    assert.equal(page.activeElement, trigger);
    menu.handleKeydown({key: 'Escape', preventDefault() {}, stopPropagation() {}});
    assert.equal(open, false);

    const action = {};
    page.activeElement = action;
    menu.sheet = open = true;
    menu.syncSheet();
    assert.equal(page.activeElement, action);
});

test('drawer returns to the actual opener after the trap is removed, without stealing focus', () => {
    const body = {};
    const page = {body, activeElement: body};
    const shell = mobileShell({innerWidth: 390}, page);
    let settle;
    shell.$nextTick = fn => { settle = fn; };
    const opener = { isConnected: true, getClientRects: () => [{}], focus() { page.activeElement = this; } };
    shell.toggleMobileMenu(opener);
    assert.ok(shell.mobileMenuOpen);
    shell.closeMobileMenu();
    assert.equal(shell.mobileMenuOpen, false);
    settle();
    assert.equal(page.activeElement, opener);
    shell.toggleMobileMenu(opener);
    shell.closeMobileMenu();
    const other = {};
    page.activeElement = other;
    settle();
    assert.equal(page.activeElement, other);

    const header = {focus() { page.activeElement = this; }};
    page.querySelector = selector => selector === 'header [aria-controls="app-sidebar"]' ? header : null;
    page.activeElement = body;
    shell.toggleMobileMenu(opener);
    // The bottom bar disappears at 1024px, before the persistent sidebar appears.
    opener.getClientRects = () => [];
    shell.closeMobileMenu();
    settle();
    assert.equal(page.activeElement, header);
});
