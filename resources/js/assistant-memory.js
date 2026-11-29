// Only random temporary capability tokens/pathnames enter tab storage, never form fields or audio.
const key = 'accounting-assistant-form';
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
let active;
let pendingNavigation;
let pendingLeavePrompt;
const load = () => {
    try {
        const value = JSON.parse(sessionStorage.getItem(key) || 'null');
        return value && uuid.test(value.token) && ['/invoices/create', '/purchases/create'].includes(value.path) ? value : null;
    } catch { return null; }
};
const forget = () => {
    const previous = active;
    active = null;
    try { sessionStorage.removeItem(key); } catch { /* tab storage may be unavailable */ }
    if (!previous) return;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!csrf) return; // Server TTL remains fail closed if delivery is unavailable.
    const data = new FormData();
    data.append('token', previous.token); data.append('_token', csrf);
    if (navigator.sendBeacon?.('/assistant/memory/discard', data)) return;
    fetch('/assistant/memory/discard', { method: 'POST', credentials: 'same-origin', body: data, keepalive: true }).catch(() => {});
};
const sameForm = (target) => {
    const url = new URL(target, window.location.href);
    return url.origin === window.location.origin && url.pathname === active?.path && url.searchParams.get('assistant') === active?.token;
};
const start = () => {
    pendingNavigation = null;
    pendingLeavePrompt = null;
    active = load();
    if (active && !sameForm(window.location.href)) forget();
    const url = new URL(window.location.href);
    const token = url.searchParams.get('assistant');
    if (['/invoices/create', '/purchases/create'].includes(url.pathname) && uuid.test(token || '')) {
        active = { token, path: url.pathname };
        try { sessionStorage.setItem(key, JSON.stringify(active)); } catch { /* encrypted server TTL still applies */ }
    }
};
window.navigation?.addEventListener('navigate', (event) => {
    pendingNavigation = null;
    const target = new URL(event.destination.url, window.location.href);
    // The same-origin locale POST redirects back to this form; it is not a new workspace.
    if (target.origin === window.location.origin && target.pathname === '/locale'
        && ['ar', 'en'].includes(event.formData?.get('locale'))) return;
    if (active && !sameForm(target)) pendingNavigation = event;
});
// Without the Navigation API, retain only the navigation event until pagehide.
// This observes committed departure without discarding on a canceled click/submit.
if (!window.navigation?.addEventListener) {
    document.addEventListener('click', event => {
        const link = event.target?.closest?.('a[href]');
        if (!active || !link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
            || link.hasAttribute('download') || (link.target && !['_self', '_top', '_parent'].includes(link.target))) return;
        const target = new URL(link.href, window.location.href);
        if (!['http:', 'https:'].includes(target.protocol)) return;
        pendingLeavePrompt = null;
        pendingNavigation = sameForm(target) ? null : event;
    }, true);
    document.addEventListener('submit', event => {
        if (!active) return;
        const form = event.target;
        const action = event.submitter?.hasAttribute?.('formaction') ? event.submitter.formAction : form.action;
        const target = new URL(action || window.location.href, window.location.href);
        const method = String((event.submitter?.hasAttribute?.('formmethod') ? event.submitter.formMethod : form.method) || 'get').toLowerCase();
        const locale = event.submitter?.name === 'locale' ? event.submitter.value : form.querySelector?.('[name="locale"]')?.value;
        pendingLeavePrompt = null;
        pendingNavigation = sameForm(target) || (target.origin === window.location.origin && target.pathname === '/locale'
            && method === 'post' && ['ar', 'en'].includes(locale)) ? null : event;
    }, true);
    window.addEventListener('beforeunload', event => {
        // A browser leave prompt cannot reveal its choice. Never let a canceled
        // departure's intent discard this form during a later same-form reload.
        if (pendingLeavePrompt?.defaultPrevented || pendingLeavePrompt?.returnValue) pendingNavigation = null;
        pendingLeavePrompt = event;
    });
}
window.addEventListener('pagehide', () => {
    const event = pendingNavigation;
    pendingNavigation = null;
    // An intent can be canceled by another listener or a browser leave prompt.
    if (event && !event.defaultPrevented && !event.signal?.aborted
        && !pendingLeavePrompt?.defaultPrevented && !pendingLeavePrompt?.returnValue) forget();
});
// Also covers committed Livewire navigation and browsers without the Navigation API.
document.addEventListener('livewire:navigated', start);
start();
// A closed/crashed/offline tab cannot guarantee beacon delivery; fixed encrypted-state TTL is the final boundary.
