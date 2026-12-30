{{-- Scope progress to native navigation forms inside the containing element. --}}
<span aria-live="polite" aria-atomic="true" class="sr-only" data-progress-label="{{ __('labels.loading') }}"></span>
<script @if(request()->attributes->has('document_csp_nonce')) nonce="{{ request()->attributes->get('document_csp_nonce') }}" @endif>
    (() => {
        const status = document.currentScript.previousElementSibling;
        status.parentElement.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            const form = event.target;
            if (form.getAttribute('aria-busy') === 'true') {
                event.preventDefault();
                return;
            }

            // Keep the submitter in the native form data and leave focus in place.
            const button = event.submitter ?? form.querySelector('button[type=submit]');
            form.setAttribute('aria-busy', 'true');
            button?.setAttribute('aria-disabled', 'true');
            button?.classList.add('native-submit-pending');
            status.textContent = status.dataset.progressLabel;

            function reset() {
                window.removeEventListener('pageshow', reset);
                window.navigation?.removeEventListener('navigateerror', reset);
                form.removeAttribute('aria-busy');
                button?.removeAttribute('aria-disabled');
                button?.classList.remove('native-submit-pending');
                status.textContent = '';
                form.dispatchEvent(new CustomEvent('native-submit-restored', { bubbles: true }));
            }
            window.addEventListener('pageshow', reset);
            window.navigation?.addEventListener('navigateerror', reset);
        });
    })();
</script>
