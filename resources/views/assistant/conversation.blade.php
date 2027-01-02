<section class="aw-work" x-cloak :class="{ 'aw-split': isWide && !workAction, 'aw-workflow': isWide && workAction }" aria-label="{{ __('assistant_workspace.title') }}">
    <div class="aw-chat">
        <div class="aw-identity">
            <x-icon name="store" aria-hidden="true" />
            <strong><bdi>{{ $shop }}</bdi></strong>
            <bdi>{{ auth()->user()->name }}</bdi>
            <template x-if="context && !workAction && canSend">
                <button type="button" @click="context = null" class="aw-chip" :disabled="!!busy"
                        aria-label="{{ __('assistant_workspace.clear_context') }}">
                    <span x-text="labels.context[context.type]"></span>
                    <x-icon name="close" aria-hidden="true" />
                </button>
            </template>
        </div>
        @if ($workspace['workflows'] ?? false)
            @include('assistant.workflow-inputs')
        @endif
        <div class="aw-history" x-show="!guidingCash && phase !== 'statement' && busy !== 'capabilities' && !(isWide && workAction) && (!inRecords || (recovering && privacyAvailable))" role="log" aria-live="polite" aria-label="{{ __('assistant_workspace.conversation') }}">
            <div class="aw-welcome" x-show="!workAction && canSend && !lines.length">
                <h2>{{ __('assistant_workspace.welcome') }}</h2>
                <p x-show="actions.includes('sale.cash.partial')">{{ __('assistant_workspace.sale_help') }}</p>
                <p x-show="supports('ask') && profile.metrics.length">{{ __('assistant_workspace.report_help') }}</p>
                <p x-show="actions.includes('record.balance')">{{ __('assistant_workspace.balance_help') }}</p>
                <x-secondary-button x-show="actions.includes('record.balance') && context?.type === 'customer'"
                                    @click="message = labels.balance_prompt; $refs.composer.focus()" x-bind:disabled="!!busy || !!media.file">
                    {{ __('assistant_workspace.ask_balance') }}
                </x-secondary-button>
            </div>
            <div x-data="{ expanded: false }" x-id="['aw-more']"
                 x-show="phase === 'idle' && !preview && !workAction && taskMenu.shortcuts.length">
                <div class="aw-actions aw-record-choices">
                    <template x-for="task in taskMenu.shortcuts" :key="task.action">
                        @include('assistant.task-button')
                    </template>
                    <x-secondary-button x-show="taskMenu.sections.length" @click="expanded = !expanded"
                                        x-bind:aria-controls="$id('aw-more')" x-bind:aria-expanded="expanded.toString()">
                        <span x-show="!expanded">{{ __('assistant_workspace.more_tasks') }}</span>
                        <span x-show="expanded">{{ __('assistant_workspace.fewer_tasks') }}</span>
                    </x-secondary-button>
                </div>
                <div :id="$id('aw-more')" x-show="expanded && taskMenu.sections.length">
                    <template x-for="section in taskMenu.sections" :key="section.group">
                        <div>
                            <h3 class="font-semibold" x-text="labels.taskGroups[section.group]"></h3>
                            <div class="aw-actions aw-record-choices">
                                <template x-for="task in section.items" :key="task.action">
                                    @include('assistant.task-button')
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
            <template x-if="writingWork && !guidingCash">
                <div class="aw-welcome">
                    <h2 x-text="labels.work[workAction].title"></h2>
                    <x-secondary-button x-show="!message.trim()" x-bind:disabled="!!busy"
                        @click="if (cashInputs) { cashText = false; focusCash() } else resetCash()">
                        {{ __('assistant_workspace.cash_guide.fields') }}
                    </x-secondary-button>
                    <p>{{ __('assistant_workspace.statement_help') }}</p>
                    <p><bdi x-text="labels.work[workAction].example"></bdi></p>
                    <p x-show="['customer.receipt', 'vendor.payment'].includes(workAction)">{{ __('assistant_workspace.allocate_help') }}</p>
                    <button type="button" class="aw-link" x-show="phase === 'idle'" :disabled="!!busy || !!message.trim()"
                        @click="chooseWork('')">{{ __('assistant_workspace.back') }}</button>
                </div>
            </template>
            @include('assistant.profiles')
            <template x-for="(line, i) in (workAction || inRecords ? [] : lines)" :key="i">
                <div class="aw-turn">
                    <p class="aw-sent" dir="auto" x-text="line.text"></p>
                    <template x-if="line.answer?.kind === 'answer'">
                        <div class="aw-answer">
                            <strong><bdi x-text="line.answer.record.label"></bdi> <bdi dir="ltr" x-text="line.accountCode"></bdi></strong>
                            <p><span x-text="labels.direction[line.answer.direction]"></span>
                                <bdi dir="ltr" x-text="line.answer.balance + ' ' + line.answer.currency"></bdi>
                            </p>
                            <template x-if="line.payment">
                                <p><span x-text="line.payment === 'none' ? @js(__('assistant_workspace.no_payment')) : @js(__('assistant_workspace.last_payment'))"></span>
                                    <bdi dir="ltr" x-text="line.payment === 'none' ? '' : line.payment"></bdi>
                                </p>
                            </template>
                            <small>{{ __('assistant_workspace.basis') }} <bdi dir="ltr" x-text="line.answer.as_of"></bdi></small>
                        </div>
                    </template>
                    <template x-if="line.answer?.kind === 'insight'">
                        <div class="aw-answer">
                            <strong><bdi x-text="line.answer.title"></bdi></strong>
                            <p x-show="!line.answer.rows.length">{{ __('assistant_workspace.no_rows') }}</p>
                            <template x-for="(row, index) in line.answer.rows" :key="index">
                                <div class="aw-between">
                                    <bdi x-text="row.label"></bdi>
                                    <bdi :dir="row.currency || /^[+-]?[0-9]/.test(row.value) ? 'ltr' : 'auto'"
                                         x-text="row.currency ? row.value + ' ' + row.currency : row.value"></bdi>
                                </div>
                            </template>
                            <small>{{ __('assistant_workspace.as_of') }} <bdi dir="ltr" x-text="line.answer.as_of"></bdi></small>
                        </div>
                    </template>
                </div>
            </template>
            @include('assistant.media-review')
            <template x-if="phase === 'balanceChoice' && balanceOptions">
                <div class="aw-choice">
                    <h2 tabindex="-1" x-ref="balanceTitle" x-text="balanceOptions.role === 'customer' ? labels.choose_customer : labels.choose_vendor"></h2>
                    <template x-for="item in balanceOptions.items" :key="item.id">
                        <x-secondary-button type="button" @click="selectBalance(item.id, $event)" x-bind:disabled="!!busy">
                            <bdi x-text="item.label"></bdi> <bdi dir="ltr" x-text="item.code"></bdi>
                        </x-secondary-button>
                    </template>
                    <button type="button" class="aw-link" @click="clearBalance(true)">{{ __('assistant_workspace.back') }}</button>
                </div>
            </template>
            <div x-ref="latest"></div>
            <template x-if="phase === 'choice'">
                <div class="aw-choice">
                    <h2 x-text="labels.choice[card.field]"></h2>
                    <template x-for="item in card.options" :key="item.choice_ref">
                        <x-secondary-button @click="revise({kind: 'choose', choice_ref: item.choice_ref})" x-bind:disabled="!!busy">
                            <bdi class="min-w-0 break-all whitespace-normal" x-text="item.label"></bdi>
                        </x-secondary-button>
                    </template>
                    <button type="button" class="aw-cancel" @click="cancel()" :disabled="!!busy">{{ __('assistant_workspace.cancel') }}</button>
                </div>
            </template>
            <template x-if="hasReview && card.changes.length">
                <p class="aw-changes">
                    <strong>{{ __('assistant_workspace.revised') }}</strong>
                    <span x-text="card.changes.map(key => labels.change[key]).join(labels.separator)"></span>
                </p>
            </template>
        </div>
        @if ($workspace['statements'] ?? false)
            @include('assistant.statements')
        @endif
        @include('assistant.records')
        <div class="aw-feedback" x-ref="result" tabindex="-1" role="status" aria-live="polite" aria-atomic="true"
             :aria-describedby="paymentReversed ? 'aw-payment-reversed' : null">
            <span x-show="busy" x-text="stockLabel(busy) || (useTransactionLabels && labels.workProgress[busy]) || labels.progress[busy]"></span>
            <span x-show="!busy && canBrowseAttempts">
                {{ __('assistant_workspace.attempt') }} <bdi dir="ltr" x-text="attemptPosition"></bdi>
                {{ __('assistant_workspace.of') }} <bdi dir="ltr" x-text="attemptCount"></bdi>
            </span>
            <span x-show="!busy" x-text="receiptHasEffect ? '' : stockLabel(phase) || (useTransactionLabels ? labels.workState[phase] : (paymentReversed ? labels.original_sale : labels.state[phase]))"></span>
            <template x-if="!busy && absentSale">
                <span>
                    {{ __('assistant_workspace.dynamic.change.total') }} <bdi dir="ltr" x-text="absentSale.total + ' ' + absentSale.currency"></bdi>
                    · {{ __('assistant_workspace.attempted_at') }} <time :datetime="absentSale.dispatched"><bdi x-text="shopTime(absentSale.dispatched)"></bdi></time>
                </span>
            </template>
            <span x-show="notice" x-text="labels.notice[notice]"></span>
            <span x-show="feedbackError" class="aw-error" x-text="labels.error[feedbackError]"></span>
            @can('money.check.view')
                <a x-cloak x-show="feedbackError === 'cheque_guidance'" class="aw-link" data-assistant-checks
                   href="{{ route('money.checks.index') }}">{{ __('money.checks') }}</a>
            @endcan
            <span x-show="!storageReady" class="aw-error">{{ __('assistant_workspace.dynamic.error.storage') }}</span>
        </div>
        <div class="aw-recovery" x-show="!busy && (canBrowseAttempts || terminal || ['pending','stale','refresh','replace','unavailable','handoffLost'].includes(phase))">
            <x-primary-button type="button" x-show="phase === 'pending'" @click="checkStatus()" x-bind:disabled="!!busy">
                <span x-show="!useTransactionLabels">{{ __('assistant_workspace.check') }}</span>
                <span x-show="useTransactionLabels">{{ __('assistant_workspace.work_check') }}</span>
            </x-primary-button>
            <button type="button" class="aw-link" x-show="phase === 'pending' && cashInputs" @click="clearCash()" :disabled="!!busy">
                {{ __('assistant_workspace.cash_guide.reset') }}
            </button>
            <x-primary-button type="button" x-show="phase === 'handoffLost' && canSwitchToCredit()" @click="switchCredit($event)">{{ __('assistant_workspace.check') }}</x-primary-button>
            <x-primary-button type="button" x-show="canRefresh"  @click="revise({kind: 'refresh'})" x-bind:disabled="!!busy">{{ __('assistant_workspace.refresh') }}</x-primary-button>
            <button type="button" class="aw-cancel" x-show="!workAction && canCancel && !canReview && phase !== 'choice'" @click="cancel()" :disabled="!!busy">{{ __('assistant_workspace.cancel_proposal') }}</button>
            <button type="button" class="aw-cancel" x-show="workAction && canCancel && !canReview" @click="cancel()">{{ __('assistant_workspace.work_cancel') }}</button>
            <x-secondary-button type="button" x-show="canBrowseAttempts" @click="moveAttempt(-1)" x-bind:disabled="!!busy || attemptPosition === 1">
                {{ __('assistant_workspace.previous_attempt') }}
            </x-secondary-button>
            <x-secondary-button type="button" x-show="canBrowseAttempts" @click="moveAttempt(1)" x-bind:disabled="!!busy || attemptPosition === attemptCount">
                {{ __('assistant_workspace.next_attempt') }}
            </x-secondary-button>
            <x-secondary-button type="button" x-show="terminal && attemptCount" @click="newConversation()" x-bind:disabled="!!busy">
                {{ __('assistant_workspace.back_to_pending') }}
            </x-secondary-button>
            <x-secondary-button x-show="phase === 'unavailable'" @click="start()">{{ __('assistant_workspace.try') }}</x-secondary-button>
            @if ($workspace['enabled'])
                <x-secondary-button x-show="terminal && !attemptCount" @click="newConversation()">{{ __('assistant_workspace.new') }}</x-secondary-button>
            @endif
        </div>
        <form class="aw-composer" x-show="canSend && !guidingCash" @submit.prevent="sendMessage()" :aria-busy="!!busy">
            @include('assistant.media')
            <label for="aw-message" x-show="!media.file && !media.recording">
                <span x-show="!workAction">{{ __('assistant_workspace.message') }}</span>
                <span x-show="workAction">{{ __('assistant_workspace.statement') }}</span>
            </label>
            <div class="aw-compose-row" x-show="!media.recording">
                <x-textarea-input id="aw-message" rows="2" dir="auto" maxlength="4096" autocomplete="off"
                    x-ref="composer" x-model="message" x-show="!media.file" x-bind:disabled="!!busy || media.loading || !!media.file"
                    @compositionstart="composing = true" @compositionend="composing = false"
                    @keydown.enter="if (!$event.shiftKey && !$event.isComposing && !composing && $event.keyCode !== 229) { $event.preventDefault(); sendMessage() }" />
                <x-primary-button type="submit" x-bind:disabled="!!busy || media.loading || (!media.file && !message.trim())">
                    <x-icon name="arrow-up" aria-hidden="true" />
                    <span x-show="!workAction">{{ __('assistant_workspace.send') }}</span>
                    <span x-show="workAction">{{ __('assistant_workspace.work_review') }}</span>
                </x-primary-button>
            </div>
        </form>
    </div>
    @include('assistant.review')
    @include('assistant.workflow')
</section>
