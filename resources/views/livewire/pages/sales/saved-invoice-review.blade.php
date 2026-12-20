<section class="space-y-4">
    <h1 class="text-2xl font-bold">{{ __('sales.invoice_summary') }}</h1>
    @if ($previewError)<p role="alert" class="text-danger">{{ $previewError }}</p>@endif
    <x-form-attention />
    @if ($showPreview && $previewData)
        <x-sales-command-preview :preview="$previewData" :invoice="$invoice" :currency="$invoice->currency_code"
                                  confirm-action="confirmPost" cancel-action="cancelPreview" cancel-return-id="saved-invoice-link" />
    @else
        <p role="status">{{ __('sales.saved_for_review') }}</p>
    @endif
    <a id="saved-invoice-link" class="touch-action font-semibold text-primary underline" href="{{ route('invoices.show', $invoice->public_id) }}">
        {{ __('workflow.open') }} · {{ __('sales.draft') }}
    </a>
</section>
