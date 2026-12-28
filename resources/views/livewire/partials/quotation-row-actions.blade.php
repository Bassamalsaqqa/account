@if (($quote->isDraft() && $canEdit) || $canPrint)
    <div class="row-action-group justify-end" role="group" aria-label="{{ __('sales.actions') }} · {{ $name }} {{ $quote->quotation_number }}">
        @if ($quote->isDraft() && $canEdit)
            <x-row-action id="edit-quotation-{{ $quote->public_id }}" data-restore-focus :href="route('quotations.edit', $quote->public_id)"
                          :label="__('workflow.edit')" icon="edit" tone="primary" />
        @endif
        @if ($canPrint)
            <x-row-action :href="route('pdf.quotation', ['publicId' => $quote->public_id, 'locale' => app()->getLocale()])"
                          :label="__('refinement_lists.pdf')" icon="pdf" :new-tab="true" />
        @endif
    </div>
@endif
