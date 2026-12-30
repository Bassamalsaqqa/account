@php($st = __('assistant_workspace.statements'))
<template x-if="phase === 'statement' && statementForm">
    <section class="aw-history aw-records" :aria-busy="!!busy"
             x-id="['statement-title']" :aria-labelledby="$id('statement-title')">
        <div class="aw-between">
            <h2 :id="$id('statement-title')" x-text="labels.statementTitle[statementForm.metric]"></h2>
            <button type="button" class="aw-link" @click="leaveStatement()" :disabled="!!busy">{{ __('assistant_workspace.back') }}</button>
        </div>
        <form class="aw-record-form" autocomplete="off" novalidate x-id="['statement-error']"
              @input="clearStatementPage()" @submit.prevent="readStatement()">
            <fieldset :disabled="!!busy">
                <div class="aw-fields">
                    @foreach (['party_code', 'currency', 'from', 'to'] as $field)
                        <label>
                            @if ($field === 'party_code')
                                <span x-text="labels.statementCode[statementForm.metric]"></span>
                            @else
                                {{ $st[$field] }}
                            @endif
                            <x-text-input required type="{{ in_array($field, ['from', 'to']) ? 'date' : 'text' }}"
                                dir="{{ $field === 'party_code' ? 'auto' : 'ltr' }}" spellcheck="false" autocorrect="off"
                                autocapitalize="{{ $field === 'currency' ? 'characters' : 'off' }}"
                                x-bind:max="$el.type === 'date' ? statementDate : null"
                                x-model="statementForm.{{ $field }}" x-ref="{{ $field }}"
                                x-bind:aria-invalid="statementProblem === '{{ $field }}' ? 'true' : null"
                                x-bind:aria-describedby="statementProblem === '{{ $field }}' ? $id('statement-error') : null" />
                        </label>
                    @endforeach
                </div>
                <p class="aw-error" role="alert" :id="$id('statement-error')" x-text="labels.statementProblem[statementProblem] || ''"></p>
                <x-primary-button type="submit">{{ $st['show'] }}</x-primary-button>
            </fieldset>
        </form>
        <template x-for="report in (statementPage ? [statementPage] : [])" :key="report.request_key">
            <div class="aw-record-details">
                <h3 tabindex="-1" x-ref="statementResult" class="flex-wrap">
                    <bdi x-text="report.party.label"></bdi>
                    <bdi x-text="report.party_code"></bdi>
                    <bdi dir="ltr" x-text="report.currency"></bdi>
                </h3>
                <div class="aw-between">
                    <span>{{ $st['from'] }} <bdi dir="ltr" x-text="report.from"></bdi> {{ $st['to'] }} <bdi dir="ltr" x-text="report.to"></bdi></span>
                    <span>{{ __('assistant_workspace.as_of') }} <time :datetime="report.as_of"><bdi x-text="shopTime(report.as_of)"></bdi></time></span>
                </div>
                <p x-show="!report.summary">{{ $st['empty'] }}</p>
                <template x-if="report.summary">
                    <div>
                        <p x-show="!report.total">{{ $st['carried'] }}</p>
                        <dl>
                            @foreach (['opening', 'debits', 'credits', 'closing'] as $key)
                                <div class="aw-between">
                                    <dt>{{ $st[$key] }}</dt>
                                    <dd><strong><bdi dir="ltr" x-text="report.summary.{{ $key }}"></bdi></strong></dd>
                                </div>
                            @endforeach
                        </dl>
                        <p x-text="labels.statementDirection[report.metric]"></p>
                    </div>
                </template>
                <p x-show="report.total && !report.rows.length">{{ $st['changed'] }}</p>
                <ol class="aw-items" x-show="report.rows.length">
                    <template x-for="(row, index) in report.rows" :key="index">
                        <li>
                            <div class="aw-between">
                                <strong x-text="labels.statementType[row.type]"></strong>
                                <bdi x-text="row.number"></bdi>
                                <bdi dir="ltr" x-text="row.date"></bdi>
                            </div>
                            <dl>
                                @foreach (['debit', 'credit', 'balance'] as $key)
                                    <div class="aw-between">
                                        <dt>{{ $st[$key] }}</dt>
                                        <dd><bdi dir="ltr" x-text="row.{{ $key }}"></bdi></dd>
                                    </div>
                                @endforeach
                            </dl>
                        </li>
                    </template>
                </ol>
                <div class="aw-between" x-show="report.total > 5 || report.page > 1">
                    <x-secondary-button @click="readStatement(-1)" x-bind:disabled="!!busy || report.page === 1">{{ $st['previous'] }}</x-secondary-button>
                    <span x-show="report.rows.length">{{ $st['page'] }} <bdi dir="ltr" x-text="report.page"></bdi>
                        {{ __('assistant_workspace.of') }} <bdi dir="ltr" x-text="Math.ceil(report.total / 5)"></bdi></span>
                    <x-secondary-button @click="readStatement(1)" x-bind:disabled="!!busy || report.page * 5 >= report.total">{{ $st['next'] }}</x-secondary-button>
                </div>
            </div>
        </template>
    </section>
</template>
