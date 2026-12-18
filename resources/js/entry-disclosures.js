// Keep native disclosure state while Livewire replaces server-rendered attributes.
// Newly populated sections and errors can open it; ordinary commits retain user intent.
export function preserveEntryDisclosure({ el, toEl }) {
    if (el?.tagName !== 'DETAILS' || !el.hasAttribute('data-entry-disclosure') || !toEl) return;
    const hasErrors = Boolean(toEl.querySelector?.('[aria-invalid="true"], [role="alert"]'));
    const newlyPopulated = toEl.getAttribute('data-auto-open') === '1'
        && el.getAttribute('data-auto-open') !== '1';
    if (el.open || hasErrors || newlyPopulated) {
        toEl.setAttribute('open', '');
    } else {
        toEl.removeAttribute('open');
    }
}

let registered = false;
function registerEntryDisclosures() {
    if (registered || !window.Livewire?.hook) return;
    registered = true;
    window.Livewire.hook('morph.updating', preserveEntryDisclosure);
}

if (typeof document !== 'undefined') {
    registerEntryDisclosures();
    document.addEventListener('livewire:init', registerEntryDisclosures, { once: true });
}

// Only on entry. Livewire validation, dialogs and restored history own their focus.
export function focusCreateField(page, browser) {
    const form = page.querySelector('[data-entry-start]');
    if (!form || page.activeElement !== page.body || browser.location.hash
        || !browser.matchMedia('(min-width: 1024px) and (hover: hover) and (pointer: fine)').matches
        || browser.performance.getEntriesByType('navigation')[0]?.type === 'back_forward'
        || page.querySelector('dialog[open], [aria-invalid="true"]')
        || [...page.querySelectorAll('[aria-modal="true"]')].some(el => el.getClientRects().length)) return;

    const selectors = {
        party: 'input[role="combobox"]',
        amount: 'input[id$="-amount"]',
        name: 'input:not([type]), input[type="text"]',
    };
    const input = form.dataset.entryStart === 'first'
        ? [...form.querySelectorAll('input:not([type]), input[type="text"], input[type="search"], select')]
            .find(el => !el.matches(':disabled, [readonly]') && el.getClientRects().length)
        : form.querySelector(selectors[form.dataset.entryStart]);
    if (!input || input.disabled || input.readOnly || !input.getClientRects().length) return;

    // Initial focus must not start a remote search. Click, typing and ArrowDown still browse.
    if (input.getAttribute?.('role') !== 'combobox') return input.focus();
    input.dataset.entryFocusing = '1';
    try {
        input.focus();
    } finally {
        delete input.dataset.entryFocusing;
    }
}

if (typeof document !== 'undefined') {
    document.addEventListener('livewire:navigated', () => focusCreateField(document, window));
}

// A blur update can temporarily disable the button Tab just moved to.
// Restore only that button, and only if the user has not moved on.
export function restoreEntryButton(event) {
    const button = event.target;
    if (event.relatedTarget || button.tagName !== 'BUTTON' || !button.disabled
        || !button.closest('form[data-entry-start]')) return;
    const page = button.ownerDocument;
    const controller = new AbortController();
    const stop = () => {
        controller.abort();
        observer.disconnect();
        clearTimeout(timeout);
    };
    const observer = new page.defaultView.MutationObserver(() => {
        if (button.disabled) return;
        stop();
        if (page.activeElement === page.body && button.isConnected && button.getClientRects().length) {
            button.focus({ preventScroll: true });
        }
    });
    const timeout = setTimeout(stop, 3000);
    for (const name of ['pointerdown', 'keydown', 'focusin', 'livewire:navigating']) {
        page.addEventListener(name, stop, { capture: true, signal: controller.signal });
    }
    observer.observe(button, { attributes: true, attributeFilter: ['disabled'] });
}

if (typeof document !== 'undefined') {
    document.addEventListener('focusout', restoreEntryButton, true);
}
