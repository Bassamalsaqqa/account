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
