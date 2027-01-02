<button x-show="canOpenPrivacy" class="aw-link" type="button" :disabled="!!busy" @click="openPrivacy()">{{ __('assistant_workspace.privacy') }}</button>
<template x-if="profile && !preview && (recovering || (!workAction && ['idle', 'blocked'].includes(phase)))">
    <div class="aw-profiles">
        <template x-if="canSend && supports('workspace')">
            <div>
                <button type="button" class="aw-link" @click="loadUnfinished()" :disabled="!!busy">
                    {{ __(!empty($workspace['linkedReview']) ? 'assistant_workspace.linked_review' : 'assistant_workspace.unfinished') }}
                </button>
                <template x-if="unfinished">
                    <div class="aw-answer">
                        <p x-show="!unfinished.length">{{ __('assistant_workspace.none_pending') }}</p>
                        <p x-show="unfinished.length && (message.trim() || media.file || media.recording)">
                            {{ __('assistant_workspace.finish_message') }}
                        </p>
                        <template x-for="item in unfinished" :key="item.operation_ref">
                            <div class="aw-between">
                                <div>
                                    <strong x-text="labels.pending[item.state]"></strong>
                                    <span x-text="labels.channel[item.channel]"></span>
                                    <small>{{ __('assistant_workspace.expires') }} <time :datetime="item.expires_at"><bdi x-text="shopTime(item.expires_at)"></bdi></time></small>
                                </div>
                                <x-secondary-button x-show="supports('handoff') && supports('resume') && actions.includes('sale.cash.partial')"
                                    x-bind:disabled="!canResume" @click="resumeHere(item)">
                                    {{ __('assistant_workspace.continue_here') }}
                                </x-secondary-button>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </template>
        @if ($workspace['messaging'] ?? false)
            <a class="aw-link" href="{{ route('assistant.messaging.index') }}">{{ __('assistant_workspace.whatsapp') }}</a>
        @endif
        <details x-ref="aliasPrivacy" x-show="aliasMode || supports('consent') || supports('forget')" @toggle="if (!$el.open) { confirmForget = false; clearAlias() }">
            <summary>{{ __('assistant_workspace.privacy') }}</summary>
            <template x-if="supports('consent')">
                <div>
                    <template x-for="item in profile.consent" :key="item.purpose">
                        <label class="aw-permission">
                            <input type="checkbox" role="switch" :checked="item.allowed" :disabled="!canManage || (withdrawalOnly && !item.allowed)"
                                @change="$event.target.checked = item.allowed; changeConsent(item)" />
                            <span x-text="labels.purpose[item.purpose]"></span>
                            <small x-show="previousPermission(item)">{{ __('assistant_workspace.previous_permission') }}</small>
                        </label>
                    </template>
                </div>
            </template>
            <template x-if="aliasMode">
                @include('assistant.aliases', ['mode' => 'privacy'])
            </template>
            <template x-if="supports('forget')">
                <div>
                    <button type="button" class="aw-cancel" x-show="!confirmForget" :disabled="!canManage"
                        @click="confirmForget = true; $nextTick(() => $refs.keep.focus())">{{ __('assistant_workspace.forget') }}</button>
                    <div x-show="confirmForget">
                        <p>{{ __('assistant_workspace.forget_warning') }}</p>
                        <x-secondary-button x-ref="keep" @click="confirmForget = false" x-bind:disabled="!!busy">{{ __('assistant_workspace.keep') }}</x-secondary-button>
                        <button type="button" class="aw-cancel" :disabled="!canManage" @click="forgetPrivate()">{{ __('assistant_workspace.forget_confirm') }}</button>
                    </div>
                </div>
            </template>
        </details>
    </div>
</template>
