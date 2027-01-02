@php($sim = $st['simulation'])
<div x-show="sharingStatement && sharingAvailable" class="space-y-3 [overflow-wrap:anywhere] tabular-nums">
    <div role="status" tabindex="-1" x-ref="sharingResult">
        <p x-show="sharingOutcome === 'unavailable'">{{ $sim['unavailable'] }}</p>
        <p x-show="sharingOutcome === 'simulated'">{{ $sim['simulated'] }}</p>
        <p x-show="sharingOutcome === 'not_simulated'">{{ $sim['not_simulated'] }}</p>
        <p x-show="!sharingOutcome && sharingPending && !sharingDamaged && !busy">{{ $sim['pending'] }}</p>
        <p x-show="!sharingOutcome && sharingDamaged">{{ $sim['damaged'] }}</p>
        <p x-show="!sharingOutcome && sharingPending && sharingCount > 1">{{ __('assistant_workspace.attempt') }} <bdi dir="ltr" x-text="sharingPosition + ' / ' + sharingCount"></bdi></p>
        <p x-show="sharingReview">{{ $sim['frozen'] }}</p>
    </div>
    <x-secondary-button x-show="sharingOutcome && sharingPending" @click="showSharingPending()" x-bind:disabled="!!busy">
        {{ __('assistant_workspace.back_to_pending') }}
    </x-secondary-button>
    <div x-show="!sharingOutcome && sharingPending && sharingCount > 1" class="flex flex-wrap gap-2">
        <x-secondary-button @click="moveSharing(-1)" x-bind:disabled="!!busy || sharingPosition <= 1">{{ __('assistant_workspace.previous_attempt') }}</x-secondary-button>
        <x-secondary-button @click="moveSharing(1)" x-bind:disabled="!!busy || sharingPosition >= sharingCount">{{ __('assistant_workspace.next_attempt') }}</x-secondary-button>
    </div>
    <x-secondary-button x-show="!sharingOutcome && sharingPending && !sharingDamaged" @click="lookupSharing()" x-bind:disabled="!!busy">
        {{ $sim['lookup'] }}
    </x-secondary-button>
    <template x-if="canReviewSharing() && !sharingReview">
        <div class="space-y-2">
            <p>{{ $sim['scope'] }}</p>
            <x-secondary-button @click="reviewSharing()" x-bind:disabled="!!busy">{{ $sim['opt_in'] }}</x-secondary-button>
        </div>
    </template>
    <template x-for="copy in (canReviewSharing() && sharingReview ? [sharingReview] : [])" :key="copy.request_key">
        <div class="aw-record-details">
            <h3 class="flex-wrap"><bdi x-text="copy.party.label"></bdi> <bdi x-text="copy.party_code"></bdi></h3>
            <p>{{ $st['from'] }} <bdi dir="ltr" x-text="copy.from"></bdi> {{ $st['to'] }} <bdi dir="ltr" x-text="copy.to"></bdi></p>
            <dl>
                <div class="aw-between">
                    <dt>{{ $sim['locale'] }}</dt>
                    <dd><bdi x-text="copy.locale === 'ar' ? 'العربية' : 'English'"></bdi></dd>
                </div>
                @foreach (['issued_at', 'expires_at', 'review_expires_at'] as $field)
                    <div class="aw-between">
                        <dt>{{ $sim[$field] }}</dt>
                        <dd><bdi x-text="shopTime(copy.{{ $field }})"></bdi></dd>
                    </div>
                @endforeach
            </dl>
            <template x-for="ledger in copy.currencies" :key="ledger.currency">
                <div>
                    <h4 class="font-semibold"><bdi dir="ltr" x-text="ledger.currency"></bdi></h4>
                    <dl>
                        @foreach (['opening', 'debits', 'credits', 'closing'] as $field)
                            <div class="aw-between">
                                <dt>{{ $st[$field] }}</dt>
                                <dd><bdi dir="ltr" x-text="ledger.{{ $field }}"></bdi></dd>
                            </div>
                        @endforeach
                    </dl>
                    <p x-show="!ledger.rows.length">{{ $st['carried'] }}</p>
                    <ol class="aw-items">
                        <template x-for="(entry, index) in ledger.rows" :key="index">
                            <li>
                                <div class="aw-between">
                                    <bdi x-text="entry.number"></bdi>
                                    <bdi dir="ltr" x-text="entry.date"></bdi>
                                </div>
                                <dl>
                                    @foreach (['debit', 'credit', 'balance'] as $field)
                                        <div class="aw-between">
                                            <dt>{{ $st[$field] }}</dt>
                                            <dd><bdi dir="ltr" x-text="entry.{{ $field }}"></bdi></dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </li>
                        </template>
                    </ol>
                </div>
            </template>
            <p>{{ $sim['channel'] }} <strong><bdi dir="ltr" x-text="copy.recipient"></bdi></strong></p>
            <x-secondary-button type="button" @click="cancelSharing()" x-bind:disabled="!!busy">{{ $sim['cancel'] }}</x-secondary-button>
            <x-primary-button type="button" @click="approveSharing()" x-bind:disabled="!!busy || cancellingShare">{{ $sim['approve'] }}</x-primary-button>
        </div>
    </template>
</div>
