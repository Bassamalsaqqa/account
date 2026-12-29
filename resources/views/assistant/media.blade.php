<template x-if="canAttach">
    <div class="aw-media">
        <div x-show="!media.file && !message.trim() && !media.recording && !media.loading" class="aw-media-controls">
            <input type="file" hidden x-ref="imageFile" accept="image/jpeg,image/png"
                   @change="media.select($event.target.files[0]); $event.target.value = ''" />
            <button type="button" class="aw-link" x-show="allowsMedia('vision')" @click="$refs.imageFile.click()" :disabled="!!busy">
                <x-icon name="receipt" aria-hidden="true" />
                {{ __('assistant_workspace.dynamic.photo') }}
            </button>
            <button type="button" class="aw-link" x-show="media.canRecord && allowsMedia('audio')" @click="media.record()" :disabled="!!busy">
                <x-icon name="microphone" aria-hidden="true" />
                {{ __('assistant_workspace.record') }}
            </button>
        </div>
        <div class="aw-media-controls" x-show="media.recording || media.loading || media.file">
            <span x-show="media.loading" role="status">{{ __('assistant_workspace.wait') }}</span>
            <template x-if="media.recording">
                <button type="button" class="aw-link" @click="media.stop()">
                    {{ __('assistant_workspace.stop') }}
                    <bdi dir="ltr" x-text="media.seconds + ' / 30'"></bdi>
                </button>
            </template>
            <template x-if="media.file?.type.startsWith('image/')">
                <img :src="media.url" alt="{{ __('assistant_workspace.dynamic.photo') }}" />
            </template>
            <template x-if="media.file?.type.startsWith('audio/')">
                <audio controls :src="media.url" aria-label="{{ __('assistant_workspace.dynamic.voice') }}"></audio>
            </template>
            <button type="button" class="aw-cancel" @click="media.clear()" :disabled="!!busy">{{ __('assistant_workspace.discard_media') }}</button>
        </div>
        <p class="aw-error" role="alert" x-show="media.error" x-text="labels.error[media.error]"></p>
    </div>
</template>
