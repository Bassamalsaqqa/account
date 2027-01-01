<template x-if="preview">
    <div class="aw-answer">
        <template x-if="preview.kind === 'transcript'">
            <div class="aw-answer">
                <label for="aw-transcript">{{ __('assistant_workspace.transcript') }}</label>
                <strong x-show="preview.uncertain">{{ __('assistant_workspace.uncertain') }}</strong>
                <x-textarea-input id="aw-transcript" x-ref="transcript" x-model="transcript" dir="auto" rows="4" maxlength="4096"
                    autocomplete="off" x-bind:disabled="!!busy" @compositionstart="composing = true" @compositionend="composing = false" />
                <x-primary-button type="button" @click="acceptTranscript()" x-bind:disabled="!!busy || !transcript.trim()">
                    {{ __('assistant_workspace.accept_text') }}
                </x-primary-button>
            </div>
        </template>
        <template x-if="preview.kind === 'invoice_document'">
            <div class="aw-answer" tabindex="-1" x-ref="documentReview">
                <strong>{{ __('assistant_workspace.document_warning') }}</strong>
                <div class="aw-between">{{ __('assistant_workspace.supplier') }} <bdi x-text="invoiceField(preview.supplier)"></bdi></div>
                <div class="aw-between">{{ __('assistant_workspace.number') }} <bdi dir="ltr" x-text="invoiceField(preview.number)"></bdi></div>
                <div class="aw-between">{{ __('assistant_workspace.page') }} <bdi dir="ltr" x-text="preview.page"></bdi></div>
                <template x-for="ref in canCopyInvoice() ? [preview.review_ref] : []" :key="ref">
                    <x-secondary-button type="button" @click="copyInvoice($event, ref)">
                        {{ __('assistant_workspace.copy_invoice') }}
                    </x-secondary-button>
                </template>
            </div>
        </template>
        <button type="button" class="aw-link" @click="dismissMedia()" :disabled="!!busy">{{ __('assistant_workspace.dismiss') }}</button>
    </div>
</template>
