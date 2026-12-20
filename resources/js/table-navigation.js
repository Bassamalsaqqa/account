// Delegate once: works with Livewire morphs without observers or per-row listeners.
const interactive = 'a,button,input,select,textarea,label,summary,[role="button"],[role="checkbox"],[contenteditable="true"]';

function rowLink(event) {
    if (!(event.target instanceof Element) || event.target.closest(interactive)) return null;
    const row = event.target.closest('tbody tr, [data-row-surface]');
    if (!row || row.closest('[data-entry-form]')) return null;
    const links = [...row.querySelectorAll('a[data-row-link]'), ...row.querySelectorAll('a[href]:not([data-row-link])')];
    return links.find(link => {
        const url = new URL(link.href, location.href);
        return !link.hasAttribute('download') && link.target !== '_blank'
            && url.origin === location.origin && /^https?:$/.test(url.protocol)
            && url.pathname !== location.pathname && !link.closest('[data-row-navigation="off"]');
    }) || null;
}

document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || window.getSelection()?.toString()) return;
    const link = rowLink(event);
    if (!link) return;
    if (event.ctrlKey || event.metaKey || event.shiftKey) {
        window.open(link.href, '_blank', 'noopener');
    } else {
        link.click();
    }
});

// Keep a return target on this history entry only. Never retain a link URL,
// form field, search string, label or business amount.
document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element && event.target.closest('a[data-restore-focus]');
    if (!link || !link.id || link.target === '_blank' || link.hasAttribute('download')) return;
    if (new URL(link.href, location.href).origin !== location.origin) return;
    try {
        history.replaceState({ ...history.state, rowReturn: { id: link.id, top: window.scrollY } }, '');
    } catch {
        // History can be unavailable in embedded browsers.
    }
});

window.addEventListener('pageshow', event => {
    if (!event.persisted && performance.getEntriesByType('navigation')[0]?.type !== 'back_forward') return;
    const target = history.state?.rowReturn;
    if (!target || typeof target.id !== 'string' || !Number.isFinite(target.top)) return;
    // Let native restoration and the report directory finish applying their filters.
    requestAnimationFrame(() => requestAnimationFrame(() => {
        const link = document.getElementById(target.id);
        if (!link?.hasAttribute('data-restore-focus') || !link.getClientRects().length) return;
        link.focus({ preventScroll: true });
        window.scrollTo({ top: target.top, behavior: 'instant' });
    }));
});
