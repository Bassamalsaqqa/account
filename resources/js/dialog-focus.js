const pendingTriggers = new WeakMap();
export function rememberDialogTrigger(trigger, doc = document) {
    const root = trigger?.closest('[wire\\:id]');
    if (root) pendingTriggers.set(root, {trigger, href: doc.location.href, at: Date.now()});
}

export function captureDialogReturnTarget(dialog, doc = document) {
    const root = dialog.closest('[wire\\:id]');
    const pending = root ? pendingTriggers.get(root) : null;
    if (root) pendingTriggers.delete(root);
    let trigger = doc.activeElement;
    // wire:loading disabled the opener before the response mounted this dialog.
    if ((trigger === doc.body || dialog.contains(trigger)) && pending?.href === doc.location.href && Date.now() - pending.at <= 60000) trigger = pending.trigger;
    if (!trigger || trigger === doc.body || dialog.contains(trigger)) return null;
    return {trigger, id: trigger.id, root, href: doc.location.href};
}

function sameDialogLocation(saved, href) {
    if (href === saved.href) return true;
    // Paying the only row on the last page can move this register back a page.
    const {tradePage, tradeClampedFrom} = saved.root?.dataset ?? {};
    if (!tradeClampedFrom || !saved.trigger.dataset?.dialogEmpty) return false;
    const before = new URL(saved.href);
    const after = new URL(href);
    if (before.searchParams.get('page') !== tradeClampedFrom || (after.searchParams.get('page') ?? '1') !== tradePage) return false;
    before.searchParams.delete('page');
    after.searchParams.delete('page');
    return before.href === after.href;
}

export function restoreDialogReturnTarget(saved, doc = document, frame = requestAnimationFrame) {
    if (!saved) return;
    // Alpine trap teardown and Livewire's morph finish before this bounded return.
    frame(() => frame(() => {
        if ((saved.root && !saved.root.isConnected) || !sameDialogLocation(saved, doc.location.href)) return;
        let trigger = saved.id ? doc.getElementById(saved.id) : saved.trigger;
        // Settling a document removes its Pay action. Return to its updated balance.
        if (!trigger && saved.trigger.dataset?.dialogFallback) {
            trigger = doc.getElementById(saved.trigger.dataset.dialogFallback);
        }
        // The last matching row can leave an outstanding-only register entirely.
        if (!trigger && saved.trigger.dataset?.dialogEmpty) {
            trigger = doc.getElementById(saved.trigger.dataset.dialogEmpty);
        }
        if (!trigger?.isConnected || (saved.root && !saved.root.contains(trigger)) ||
            trigger.disabled || trigger.getAttribute('aria-disabled') === 'true' ||
            trigger.closest('[inert]') || !trigger.getClientRects().length) return;
        if (doc.activeElement !== doc.body && doc.activeElement !== saved.trigger && doc.activeElement !== trigger) return;
        if (trigger.id === saved.trigger.dataset?.dialogEmpty) {
            trigger.focus();
        } else {
            trigger.focus({preventScroll: true});
        }
    }));
}

// Accept platform close requests (for example Android Back) without adding
// history entries to a merchant's draft. A blocked save must keep its guard.
export function watchDialogClose(dialog, dismiss, Watcher = globalThis.CloseWatcher) {
    if (!Watcher) return;
    let watcher, stopped = false;
    function listen() {
        watcher = new Watcher();
        watcher.addEventListener('close', () => {
            if (stopped || !dialog.isConnected) return;
            // A Livewire close can fail or leave the dialog mounted. Keep
            // Back inside the dialog until its actual teardown.
            try {
                dismiss();
            } finally {
                if (!stopped && dialog.isConnected) listen();
            }
        }, {once: true});
    }
    listen();
    return () => {
        stopped = true;
        watcher.destroy();
    };
}

if (typeof window !== 'undefined') {
    window.watchDialogClose = watchDialogClose;
    window.captureDialogReturnTarget = captureDialogReturnTarget;
    window.restoreDialogReturnTarget = restoreDialogReturnTarget;
    document.addEventListener('click', event => {
        const trigger = event.target.closest('button[wire\\:click], a[wire\\:click], a[data-dialog-fallback], a[wire\\:click\\.prevent]');
        if (trigger) rememberDialogTrigger(trigger);
    }, true);
    document.addEventListener('livewire:navigating', () => {
        // Detached component roots are weakly held; route identity also guards return.
        for (const root of document.querySelectorAll('[wire\\:id]')) pendingTriggers.delete(root);
    });
}
