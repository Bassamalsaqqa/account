@php($shortcut = __('assistant_workspace.shortcut'))
<form class="aw-record-form my-3" autocomplete="off" novalidate @submit.prevent="aliasAction('{{ $mode === 'remember' ? 'remember' : 'lookup' }}')">
    <fieldset :disabled="!!busy">
        <label class="block">
            <span>{{ $shortcut[$mode] }}</span>
            <x-text-input class="block w-full mt-1" dir="auto" autocorrect="off" spellcheck="false"
                autocapitalize="off" x-model="aliasInput" x-ref="aliasInput" @input="clearAlias(false)"
                x-bind:aria-invalid="aliasStatus === 'invalid' ? 'true' : null" />
        </label>
        <x-secondary-button type="submit" class="mt-2">{{ $shortcut[$mode === 'remember' ? 'save' : 'find'] }}</x-secondary-button>
        <div role="status">
            @foreach (['specify', 'invalid', 'changed', 'missing', 'saved', 'forgotten'] as $status)
                <p x-show="aliasStatus === '{{ $status }}'">{{ $shortcut[$status] }}</p>
            @endforeach
        </div>
        @if ($mode === 'privacy')
            <template x-if="aliasResult?.revision">
                <button class="aw-cancel min-h-11" type="button" @click="aliasAction('forget')" :disabled="!canManage">
                    {{ $shortcut['forget'] }} <bdi x-text="aliasResult.nickname"></bdi>
                </button>
            </template>
        @elseif ($mode === 'search')
            <template x-if="aliasResult?.match">
                <div class="aw-answer [overflow-wrap:anywhere]" aria-live="polite">
                    <x-secondary-button @click="aliasAction('select')">
                        <span class="block min-w-0">
                            {{ $shortcut['choose'] }}
                            <bdi class="block" x-text="aliasResult.match.party.label"></bdi>
                            <bdi class="block tabular-nums" dir="ltr" x-text="aliasResult.match.party_code"></bdi>
                        </span>
                    </x-secondary-button>
                    <small>
                        <span x-text="labels.channel[aliasResult.match.source]"></span>
                        <bdi x-text="shopTime(aliasResult.match.confirmed_at)"></bdi>
                        {{ __('assistant_workspace.expires') }}
                        <bdi x-text="shopTime(aliasResult.match.expires_at)"></bdi>
                    </small>
                </div>
            </template>
        @endif
    </fieldset>
</form>
