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

function repairTradeHistory(register, missingId = null) {
    const {tradeClampedFrom, tradePage} = register.dataset;
    const url = new URL(location.href);
    const clamped = tradeClampedFrom && url.searchParams.get('page') === tradeClampedFrom;
    const staleHash = missingId && url.hash === '#' + missingId;
    if (!clamped && !staleHash) return;

    // A fresh load or popstate can still carry the requested page in Livewire's
    // history entry. Keep the URL and its Alpine value in sync without a push.
    const state = {...history.state};
    if (clamped) {
        url.searchParams.set('page', tradePage);
        if (state.alpine?.page) {
            state.alpine = {...state.alpine, page: {...state.alpine.page, value: Number(tradePage)}};
        }
    }
    if (staleHash) url.hash = '';
    try {
        history.replaceState(state, '', url);
    } catch {
        // Focus recovery still works when history writes are unavailable.
    }
}

function registerTradeHistory() {
    window.Livewire.hook('morphed', ({el}) => {
        if (!el.dataset.tradeClampedFrom) return;
        // Livewire owns normal pagination. Let its render callback write first.
        requestAnimationFrame(() => requestAnimationFrame(() => {
            if (el.isConnected) repairTradeHistory(el);
        }));
    });
}
if (window.Livewire) registerTradeHistory();
else document.addEventListener('livewire:init', registerTradeHistory, {once: true});

window.addEventListener('pageshow', event => {
    const back = event.persisted || performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
    const target = back && history.state?.rowReturn;
    const saved = typeof target?.id === 'string' && Number.isFinite(target.top);
    const id = saved ? target.id : location.hash.slice(1);
    const register = document.querySelector('[data-trade-page]');
    const tradeReturn = register && /^return-trade-[a-z0-9]+$/i.test(id);
    if (!saved && !tradeReturn && !register?.dataset.tradeClampedFrom) return;
    // Let native restoration and the report directory finish applying their filters.
    requestAnimationFrame(() => requestAnimationFrame(() => {
        if (register && !register.isConnected) return;
        const link = document.getElementById(id);
        const visible = link?.hasAttribute('data-restore-focus') && link.getClientRects().length;
        if (register) repairTradeHistory(register, tradeReturn && !visible ? id : null);
        if (tradeReturn) {
            if (document.activeElement !== document.body && document.activeElement !== link) return;
            if (!visible || !register.contains(link)) {
                const search = register.querySelector('input[type="search"]');
                if (search?.getClientRects().length && !search.disabled) search.focus();
                return;
            }
        }
        if (!visible || (!saved && !tradeReturn)) return;
        link.focus({ preventScroll: saved });
        if (saved) window.scrollTo({ top: target.top, behavior: 'instant' });
    }));
});
