<template x-for="work in (workAction && isWide && card && busy !== 'capabilities' ? [card] : [])"
          :key="work.review_ref ?? work.document.id">
    <section class="aw-record" :aria-busy="!!busy" aria-labelledby="aw-work-title">
        <header class="aw-total">
            <div>
                <h2 id="aw-work-title" x-text="labels.work[work.action].title"></h2>
                <bdi>{{ $shop }}</bdi>
            </div>
            <bdi dir="ltr" x-text="work.terms.amount + ' ' + work.terms.currency"></bdi>
        </header>
        <div class="aw-details" tabindex="0" aria-labelledby="aw-work-title">
            <div class="aw-party">
                <bdi dir="ltr" x-text="work.terms.date"></bdi>
                <span class="aw-waiting" x-show="canReview">{{ __('assistant_workspace.proposal') }}</span>
            </div>
            <dl>
                <div class="aw-row aw-between">
                    <dt x-text="labels.work[work.action].account"></dt>
                    <dd><strong><bdi x-text="work.terms.account.label"></bdi></strong></dd>
                </div>
                <div class="aw-row aw-between">
                    <dt x-text="labels.work[work.action].party"></dt>
                    <dd><strong><bdi x-text="work.terms.counterparty.label"></bdi></strong></dd>
                </div>
                <div class="aw-row aw-between">
                    <dt>{{ __('assistant_workspace.description') }}</dt>
                    <dd><bdi x-text="work.terms.description"></bdi></dd>
                </div>
                <template x-for="allocation in work.terms.allocations" :key="allocation.id">
                    <div class="aw-row">
                        <dt>{{ __('assistant_workspace.number') }} <bdi dir="ltr" x-text="allocation.label"></bdi></dt>
                        <dd class="aw-between">{{ __('assistant_workspace.outstanding') }}
                            <bdi dir="ltr" x-text="allocation.outstanding + ' ' + work.terms.currency"></bdi>
                        </dd>
                        <dd class="aw-between">{{ __('assistant_workspace.allocated') }}
                            <bdi dir="ltr" x-text="allocation.amount + ' ' + work.terms.currency"></bdi>
                        </dd>
                    </div>
                </template>
                <template x-if="work.terms.unallocated !== null">
                    <div class="aw-row aw-between">
                        <dt>{{ __('assistant_workspace.unallocated') }}</dt>
                        <dd><bdi dir="ltr" x-text="work.terms.unallocated + ' ' + work.terms.currency"></bdi></dd>
                    </div>
                </template>
            </dl>
            <p class="aw-row" x-show="canReview">{{ __('assistant_workspace.expires') }} <time :datetime="work.expires_at"><bdi x-text="shopTime(work.expires_at)"></bdi></time></p>
            <template x-if="work.document">
                <div class="aw-receipt">
                    <strong x-show="documentStatus === 'reversed'" role="status">{{ __('assistant_workspace.later_reversed') }}</strong>
                    <h3>{{ __('assistant_workspace.document') }} <bdi dir="ltr" x-text="work.document.number"></bdi></h3>
                    <time :datetime="work.posted_at"><bdi x-text="shopTime(work.posted_at)"></bdi></time>
                </div>
            </template>
        </div>
        <footer class="aw-actions" x-show="canReview">
            <x-primary-button type="button" @click="approve(work.review_ref)" @keydown.enter.prevent="void 0"
                @keyup.enter.prevent="void 0" x-bind:disabled="!ready">
                <span x-text="phase === 'retry' ? labels.workRetry : labels.work[work.action].approve"></span>
            </x-primary-button>
            <button type="button" class="aw-link" @click="editWork()" :disabled="!!busy">{{ __('assistant_workspace.work_edit') }}</button>
            <button type="button" class="aw-cancel" x-show="canCancel" @click="cancel()" :disabled="!!busy">{{ __('assistant_workspace.work_cancel') }}</button>
        </footer>
    </section>
</template>
