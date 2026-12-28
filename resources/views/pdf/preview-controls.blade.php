<div class="print-controls">
    <button id="document-print" type="button">{{ __('documents.print') }}</button>
    @foreach($publicLinks ?? [] as $label => $url)
        <a href="{{ $url }}">{{ __('documents.'.$label) }}</a>
    @endforeach
    <script nonce="{{ request()->attributes->get('document_csp_nonce', '') }}">document.getElementById('document-print').addEventListener('click', function () { window.print(); });</script>
</div>
