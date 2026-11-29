<div class="ai-product" x-data @ai-open-assistant.window="if (!$wire.panelMounted) $wire.showAssistant()">
    @if ($panelMounted)
        <livewire:ai.assistant-launcher :context="$context" :origin-record="$record" :open-on-mount="true" />
    @else
        @include('livewire.ai.partials.launcher-button', ['open' => false])
    @endif
</div>
