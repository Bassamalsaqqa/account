@props(['id', 'label', 'minimum' => null, 'error' => null])

<label for="{{ $id }}" class="font-semibold">{{ $label }}</label>
<x-text-input :id="$id" type="password" name="password" required :minlength="$minimum" maxlength="128"
              autocomplete="current-password" :aria-invalid="$error ? 'true' : null"
              :aria-describedby="$error ? 'password-error' : null" />
<p role="alert" class="text-danger" id="password-error" @if(!$error) hidden @endif
   data-missing="{{ __('validation.required', ['attribute' => __('validation.attributes.password')]) }}"
   @if($minimum) data-short="{{ __('validation.min.string', ['attribute' => __('validation.attributes.password'), 'min' => $minimum]) }}" @endif>{{ $error }}</p>
<script @if(request()->attributes->has('document_csp_nonce')) nonce="{{ request()->attributes->get('document_csp_nonce') }}" @endif>
    (() => {
        const error = document.currentScript.previousElementSibling;
        const field = error.previousElementSibling;
        field.addEventListener('invalid', event => {
            const message = field.validity.valueMissing ? error.dataset.missing
                : field.validity.tooShort ? error.dataset.short : null;
            if (!message) return;
            event.preventDefault();
            error.textContent = message;
            error.hidden = false;
            field.setAttribute('aria-invalid', 'true');
            field.setAttribute('aria-describedby', error.id);
            field.focus();
        });
        function clearError() {
            error.hidden = true;
            error.textContent = '';
            field.removeAttribute('aria-invalid');
            field.removeAttribute('aria-describedby');
        }
        field.addEventListener('input', clearError);
        window.addEventListener('pageshow', event => {
            if (event.persisted) clearError();
        });
    })();
</script>
