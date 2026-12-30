{{-- Scope progress to native navigation forms inside the containing element. --}}
<span aria-live="polite" aria-atomic="true" class="sr-only" data-progress-label="{{ __('labels.loading') }}"></span>
<script @if(request()->attributes->has('document_csp_nonce')) nonce="{{ request()->attributes->get('document_csp_nonce') }}" @endif>
    (() => {
        const announcement = document.currentScript.previousElementSibling;
        announcement.parentElement.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            const form = event.target;
            if (form.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            // A modal drawer makes announcements outside the dialog inert.
            const status = form.closest('dialog')?.querySelector('[data-submit-announcement]') ?? announcement;
            // Keep the submitter in the native form data and leave focus in place.
            const button = event.submitter ?? form.querySelector('button[type=submit]');
            form.setAttribute('aria-busy', 'true');
            button?.setAttribute('aria-disabled', 'true');
            button?.classList.add('native-submit-pending');
            status.textContent = announcement.dataset.progressLabel;

            function onLeave(event) {
                // A cancelled unsaved-edits prompt leaves this same page active,
                // including in browsers that do not emit navigateerror.
                if (event.defaultPrevented) reset();
            }
            function reset() {
                window.removeEventListener('beforeunload', onLeave);
                window.removeEventListener('pageshow', reset);
                window.navigation?.removeEventListener('navigateerror', reset);
                form.removeAttribute('aria-busy');
                button?.removeAttribute('aria-disabled');
                button?.classList.remove('native-submit-pending');
                status.textContent = '';
                form.dispatchEvent(new CustomEvent('native-submit-restored', { bubbles: true }));
            }
            window.addEventListener('beforeunload', onLeave);
            window.addEventListener('pageshow', reset);
            window.navigation?.addEventListener('navigateerror', reset);
        });
    })();
</script>
