@if($payingInvoiceId)
    <x-dialog-shell
        :title="__('payment_entry.sales.title')"
        title-id="modal-payment-title"
        max-width="max-w-2xl"
        padding="p-3 sm:p-6"
        close-action="closePaymentModal" save-target="save">
        <livewire:pages.sales.payment-form :invoice_id="$payingInvoiceId" :is-modal="true" :key="'modal-payment-'.$payingInvoiceId" />
    </x-dialog-shell>
@endif
