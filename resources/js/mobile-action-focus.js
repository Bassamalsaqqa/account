// Presentation only: measure the actual wrapped controls, never transaction data.
// All coordinates are layout-viewport CSS pixels, including visualViewport offsets.
export const mobileLayoutQuery = '(width < 64rem)';

export function isMobileLayout(browser) {
    return browser.matchMedia?.(mobileLayoutQuery).matches ?? browser.innerWidth < 1024;
}

export function focusScrollDelta(field, top, bottom, gap = 8) {
    if (bottom - top <= gap * 2) return 0;
    // A tall textarea may never fit above the keyboard. Keep its entry edge
    // visible instead of alternately chasing its top and bottom on resize.
    if (bottom - top < field.height + gap * 2) return field.top - top - gap;
    if (field.bottom > bottom - gap) return field.bottom - bottom + gap;
    if (field.top < top + gap) return field.top - top - gap;
    return 0;
}

export function mobileActionFocus(browser = window, page = document) {
    const root = page.documentElement;
    let frame = null;
    let stopped = false;
    const observed = new Set();
    const schedule = () => {
        if (!stopped && frame === null) frame = browser.requestAnimationFrame(update);
    };
    const observer = browser.ResizeObserver ? new browser.ResizeObserver(schedule) : null;
    const main = page.querySelector('#app-main');
    if (main) observer?.observe(main);
    const mutations = browser.MutationObserver ? new browser.MutationObserver(schedule) : null;
    if (main) mutations?.observe(main, {childList: true, subtree: true});

    function update() {
        frame = null;
        const mobile = isMobileLayout(browser);
        const viewport = browser.visualViewport;
        const viewportTop = viewport?.offsetTop ?? 0;
        const viewportBottom = viewportTop + (viewport?.height ?? browser.innerHeight);
        const inset = mobile ? Math.max(0, browser.innerHeight - viewportBottom) : 0;
        root.style.setProperty('--mobile-viewport-inset', `${inset}px`);
        // Undo a previous cramped-viewport fallback before measuring real bar sizes.
        root.classList.remove('mobile-actions-inline');
        const bars = [...page.querySelectorAll('[data-mobile-actions]')];
        for (const bar of observed) {
            if (!bars.includes(bar)) { observer?.unobserve(bar); observed.delete(bar); }
        }
        for (const bar of bars) {
            if (!observed.has(bar)) { observer?.observe(bar); observed.add(bar); }
        }
        const floating = element => {
            const style = browser.getComputedStyle(element);
            return element.getClientRects().length && ['sticky', 'fixed'].includes(style.position);
        };
        const activeBars = mobile ? bars.filter(floating) : [];
        const nav = page.querySelector('.mobile-bottom-nav');
        const navRect = mobile && nav?.getClientRects().length ? nav.getBoundingClientRect() : null;
        const navHeight = navRect?.height ?? 0;
        const barHeight = Math.max(0, ...activeBars.map(bar => bar.getBoundingClientRect().height));
        const header = page.querySelector('.app-topbar');
        const top = Math.max(viewportTop, header?.getBoundingClientRect().bottom ?? 0);
        const field = page.activeElement;
        // A price review can move a keyboard-focused sales button after Tab has finished.
        const salesButton = activeBars.length > 0 && field?.matches('button:focus-visible') &&
            field.closest('[data-preview-rate]') &&
            !field.closest('[data-mobile-actions], nav, .mobile-bottom-nav, [data-combobox-overlay]');
        const keepVisible = (salesButton || field?.matches('input, select, textarea, [contenteditable="true"]')) &&
            main?.contains(field) && !field.closest('dialog, [role="dialog"], [popover]') &&
            field.getClientRects().length;
        // At large text sizes a net amount and its deduction must fit together.
        const net = activeBars.length ? page.querySelector('.line-total .line-net') : null;
        // Keep a partial payment and its remaining balance together when the keyboard allows.
        const payment = mobile && keepVisible && !field.readOnly && (field.id === 'settlement-amount' || field.id === 'purchase-settlement-amount');
        const balance = payment ? field.closest('.trade-summary')?.querySelector('.settlement-balance > :first-child') : null;
        const paymentHeight = balance ? balance.getBoundingClientRect().bottom - field.getBoundingClientRect().top : 0;
        const requiredSpace = Math.max(60, paymentHeight + 16, (net?.getBoundingClientRect().height ?? 0) + 16,
            keepVisible ? field.getBoundingClientRect().height + 16 : 0);
        // Keep at least two thirds of the viewport clear for the purchase and balance before a tap.
        const oversizedPurchase = barHeight * 3 > viewportBottom - viewportTop &&
            activeBars.some(bar => bar.dataset?.mobileActions === 'purchase');
        const cramped = mobile && (oversizedPurchase || viewportBottom - top - navHeight - barHeight < requiredSpace);
        root.classList.toggle('mobile-actions-inline', cramped);
        const clearance = mobile ? inset + navHeight + (cramped ? 0 : barHeight) : 0;
        root.style.setProperty('--mobile-action-clearance', `${clearance}px`);

        // Dialogs and top-layer pickers have their own bounded scrolling/focus rules.
        // A keyboard-focused action can move to the end of the document on resize.
        const inlineAction = cramped && field?.matches('button:focus-visible') &&
            activeBars.some(bar => bar.dataset?.mobileActions === 'purchase' && bar.contains(field));
        if (!mobile || (!keepVisible && !inlineAction)) return;
        const rect = field.getBoundingClientRect();
        let bottom = Math.min(viewportBottom, navRect?.top ?? viewportBottom);
        if (!cramped) for (const bar of activeBars) {
            const bounds = bar.getBoundingClientRect();
            if (!bar.contains(field) && bounds.right > rect.left && bounds.left < rect.right &&
                bounds.bottom > top && bounds.top < bottom) bottom = bounds.top;
        }
        const groupBottom = balance?.getBoundingClientRect().bottom ?? rect.bottom;
        const height = groupBottom - rect.top;
        const target = groupBottom > rect.bottom && height + 16 <= bottom - top
            ? {top: rect.top, bottom: groupBottom, height} : rect;
        const delta = focusScrollDelta(target, top, bottom);
        // Instant correction also respects reduced motion and cannot race smooth scroll.
        if (delta) browser.scrollBy({top: delta, left: 0, behavior: 'instant'});
    }

    // A native focus scroll or keyboard pan can finish after focusin.
    page.addEventListener('focusin', schedule);
    page.addEventListener('livewire:navigated', schedule);
    browser.addEventListener('resize', schedule);
    browser.visualViewport?.addEventListener('resize', schedule);
    browser.visualViewport?.addEventListener('scroll', schedule);
    schedule();
    return {
        schedule,
        destroy() {
            stopped = true;
            if (frame !== null) browser.cancelAnimationFrame(frame);
            observer?.disconnect();
            mutations?.disconnect();
            page.removeEventListener('focusin', schedule);
            page.removeEventListener('livewire:navigated', schedule);
            browser.removeEventListener('resize', schedule);
            browser.visualViewport?.removeEventListener('resize', schedule);
            browser.visualViewport?.removeEventListener('scroll', schedule);
            root.classList.remove('mobile-actions-inline');
            root.style.removeProperty('--mobile-viewport-inset');
            root.style.removeProperty('--mobile-action-clearance');
        },
    };
}
