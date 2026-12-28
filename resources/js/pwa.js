import { hasUnresolvedDocumentOperations } from './document-operations.js';

/**
 * Small Trader Accounting — Secure Shell-Only PWA Client Manager
 *
 * Safety Invariants:
 * 1. Safe rollback when disabled: Unregisters /sw.js and cleans owned 'sta-pwa-*' caches
 *    without touching foreign registrations or foreign caches.
 * 2. Safe controllerchange: NEVER reloads automatically on initial registration or background
 *    updates over unsaved forms. Reloads ONLY when the user explicitly clicks Update in this tab.
 * 3. Handles registration.waiting already present on load.
 * 4. Non-disruptive update notification placed at top of viewport, never obstructing bottom
 *    launchers or Save/Post action controls.
 */

export function isPwaConfigured(doc = document) {
    if (!doc) return false;
    const meta = doc.querySelector('meta[name="pwa-enabled"]');
    return meta ? meta.getAttribute('content') === 'true' : false;
}

export function isPwaEligible(win = window) {
    if (!win) return false;
    const isSecure = Boolean(win.isSecureContext);
    const hasServiceWorker = Boolean(win.navigator && 'serviceWorker' in win.navigator);
    const isConfigured = isPwaConfigured(win.document);
    return isConfigured && isSecure && hasServiceWorker;
}

/**
 * Safe rollback: if PWA is disabled in deployment config, unregister /sw.js
 * and clear owned caches without touching foreign registrations or caches.
 */
export async function rollbackPwa(win = window) {
    if (!win || !win.navigator || !('serviceWorker' in win.navigator)) {
        return;
    }

    try {
        if (typeof win.navigator.serviceWorker.getRegistrations === 'function') {
            const registrations = await win.navigator.serviceWorker.getRegistrations();
            for (const reg of registrations) {
                const scriptUrl = reg.active?.scriptURL || reg.waiting?.scriptURL || reg.installing?.scriptURL || '';
                const ownScript = new URL('/sw.js', win.location.origin).href;
                const ownScope = new URL('/', win.location.origin).href;
                if (scriptUrl === ownScript && reg.scope === ownScope) {
                    await reg.unregister();
                }
            }
        }

        if (win.caches && typeof win.caches.keys === 'function') {
            const keys = await win.caches.keys();
            for (const key of keys) {
                if (key.startsWith('sta-pwa-')) {
                    await win.caches.delete(key);
                }
            }
        }
    } catch {
        // Rollback failures should not break the host application
    }
}

// An entry form owns its retry key until the operator leaves the workflow.
// Check the queue too, including synchronous starts and failures after a modal closes.
function updateUnsafe(doc) {
    return hasUnresolvedDocumentOperations()
        || Boolean(doc.querySelector('[data-entry-form], [data-pwa-protect], input[name="request_key"]'));
}

const pendingUpdates = new WeakMap();

export function showUpdateNotification(win = window, worker = null) {
    const doc = win.document;
    if (!doc || doc.getElementById('pwa-update-bar')) return null;

    const isRtl = doc.documentElement.getAttribute('dir') === 'rtl';
    const bar = doc.createElement('div');
    bar.id = 'pwa-update-bar';
    bar.setAttribute('role', 'alert');
    bar.setAttribute('aria-live', 'polite');
    // Positioned at top of viewport, strictly avoiding bottom launcher and Save/Post buttons
    bar.className = 'fixed top-3 inset-x-3 max-w-lg mx-auto z-40 bg-text-primary text-white px-3 py-2 rounded-control flex flex-wrap items-center gap-2 text-sm font-semibold';

    const text = doc.createElement('span');
    text.className = 'min-w-0 flex-auto wrap-anywhere';
    text.textContent = isRtl
        ? 'تحديث جديد متوفر للنظام'
        : 'A new system update is available';

    const updateBtn = doc.createElement('button');
    updateBtn.type = 'button';
    updateBtn.className = 'min-h-[44px] min-w-[44px] px-3 py-1.5 bg-primary hover:bg-primary-hover text-white rounded font-bold cursor-pointer transition-colors focus-visible:outline-2 focus-visible:outline-white';
    updateBtn.textContent = isRtl ? 'تحديث الآن' : 'Update now';
    const defer = () => {
        pendingUpdates.delete(win);
        text.textContent = isRtl
            ? 'أكمل العملية وتأكد من نتيجتها، ثم غادر النموذج واختر التحديث مرة أخرى.'
            : 'Finish and verify the transaction, then leave the form and choose Update again.';
    };
    updateBtn.addEventListener('click', () => {
        if (updateUnsafe(doc)) return defer();
        if (pendingUpdates.has(win)) return;
        if (!worker || worker.state === 'activated' || typeof worker.postMessage !== 'function') {
            win.location.reload();
            return;
        }
        pendingUpdates.set(win, { defer, activated() {
            worker = null;
            if (updateUnsafe(doc)) return defer();
            win.location.reload();
        } });
        try {
            worker.postMessage({ type: 'SKIP_WAITING' });
        } catch {
            if (!pendingUpdates.delete(win)) return;
            if (updateUnsafe(doc)) return defer();
            win.location.reload();
        }
    });

    const dismissBtn = doc.createElement('button');
    dismissBtn.type = 'button';
    dismissBtn.className = 'min-h-[44px] min-w-[44px] p-2 text-white hover:underline cursor-pointer rounded focus-visible:outline-2 focus-visible:outline-white';
    dismissBtn.setAttribute('aria-label', isRtl ? 'إغلاق' : 'Close');
    dismissBtn.textContent = '✕';
    dismissBtn.addEventListener('click', () => {
        pendingUpdates.delete(win);
        bar.remove();
    });

    bar.appendChild(text);
    bar.appendChild(updateBtn);
    bar.appendChild(dismissBtn);
    doc.body.appendChild(bar);

    return bar;
}

export async function registerServiceWorker(win = window) {
    if (!isPwaEligible(win)) {
        await rollbackPwa(win);
        return null;
    }

    try {
        const registration = await win.navigator.serviceWorker.register('/sw.js', { scope: '/' });

        // Handle waiting worker already present on load
        if (registration.waiting && win.navigator.serviceWorker.controller) {
            showUpdateNotification(win, registration.waiting);
        }

        // Handle updates detected during lifecycle
        registration.addEventListener('updatefound', () => {
            const installingWorker = registration.installing;
            if (!installingWorker) return;

            installingWorker.addEventListener('statechange', () => {
                if (installingWorker.state === 'installed' && win.navigator.serviceWorker.controller) {
                    showUpdateNotification(win, installingWorker);
                }
            });
        });

        // A later save or navigation invalidates consent even if it settles before activation.
        win.addEventListener?.('document-operation-state', ({ detail }) => {
            if (detail.busy || detail.blocked || detail.recovering) pendingUpdates.get(win)?.defer();
        });
        win.document.addEventListener?.('livewire:navigating', () => pendingUpdates.delete(win));
        win.navigator.serviceWorker.addEventListener('controllerchange', () => {
            const update = pendingUpdates.get(win);
            pendingUpdates.delete(win);
            update?.activated();
        });

        return registration;
    } catch {
        return null;
    }
}

export function initPwa(win = window) {
    if (!isPwaEligible(win)) {
        rollbackPwa(win);
        return false;
    }

    registerServiceWorker(win);
    // Leave installation to the browser's native controls; no suppressed prompt or extra onboarding.
    return true;
}

// Auto-initialize when running in browser
if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initPwa(window), { once: true });
    } else {
        initPwa(window);
    }
}
