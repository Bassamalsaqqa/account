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
