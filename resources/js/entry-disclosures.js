// Keep native disclosure state while Livewire replaces server-rendered attributes.
// Server errors/populated fields can open a disclosure; ordinary commits retain a user's open state.
export function preserveEntryDisclosure({ el, toEl }) {
    if (el?.tagName !== 'DETAILS' || !el.hasAttribute('data-entry-disclosure') || !toEl) return;
    if (el.open || toEl.getAttribute('data-auto-open') === '1') {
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
