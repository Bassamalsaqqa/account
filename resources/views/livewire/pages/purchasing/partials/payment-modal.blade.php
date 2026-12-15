@if($payingPurchaseId)
    <x-dialog-shell
        :title="__('purchasing.new_vendor_payment')"
        title-id="modal-vendor-payment-title"
        max-width="max-w-2xl"
        close-action="closePaymentModal" save-target="save">
        <livewire:pages.purchasing.payment-form :purchase_id="$payingPurchaseId" :is-modal="true" :key="'modal-vendor-payment-'.$payingPurchaseId" />
    </x-dialog-shell>
@endif
