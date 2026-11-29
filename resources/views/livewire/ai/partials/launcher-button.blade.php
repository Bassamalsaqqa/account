<button id="ai-launcher-{{ $this->getId() }}" type="button" wire:click="showAssistant" wire:loading.attr="disabled" wire:target="showAssistant"
    class="ai-launcher" aria-haspopup="dialog" aria-expanded="{{ $open ? 'true' : 'false' }}" @if ($open) aria-controls="ai-dialog-{{ $this->getId() }}" @endif>
    <x-icon name="sparkles" aria-hidden="true" />
    <span>{{ __('ai_product.launcher') }}</span>
    <x-icon name="microphone" class="ai-launcher-mic" aria-hidden="true" />
</button>
