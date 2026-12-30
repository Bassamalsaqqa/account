<template x-if="guidingCash">
    <form class="aw-history" @submit.prevent="reviewCash()" autocomplete="off" :aria-busy="!!busy">
        <fieldset class="min-w-0" x-ref="cashForm" :disabled="!!busy" @input="cashField = ''; error = ''"
            @paste="if (/[\r\n]/.test($event.clipboardData?.getData('text/plain'))) {
                $event.preventDefault()
                const field = $event.target.id.replace('aw-cash-', '')
                if (['amount', 'account', 'other', 'invoice'].includes(field)) {
                    cashField = field
                    cashInputs[field] = ''
                }
            }">
            <legend class="mb-2 font-semibold" x-text="labels.work[workAction].title"></legend>
            <p>{{ __('assistant_workspace.cash_guide.today') }}</p>
            <div class="aw-fields">
                @foreach (['amount', 'account', 'other', 'allocation', 'invoice'] as $field)
                    <div class="grid min-w-0 gap-1"
                        @if ($field === 'allocation') x-show="['customer.receipt', 'vendor.payment'].includes(workAction)"
                        @elseif ($field === 'invoice') x-show="cashInputs.allocation === 'invoice'" @endif>
                        <label for="aw-cash-{{ $field }}">
                            @if ($field === 'other')
                                @foreach (['customer.receipt' => 'customer', 'vendor.payment' => 'vendor', 'expense.cash' => 'category', 'account.transfer' => 'destination'] as $action => $label)
                                    <span x-show="workAction === '{{ $action }}'">{{ __('assistant_workspace.cash_guide.'.$label) }}</span>
                                @endforeach
                            @elseif ($field === 'account')
                                <span x-show="workAction === 'customer.receipt'">{{ __('assistant_workspace.cash_guide.into') }}</span>
                                <span x-show="workAction !== 'customer.receipt'">{{ __('assistant_workspace.cash_guide.from') }}</span>
                            @else
                                {{ __('assistant_workspace.cash_guide.'.$field) }}
                            @endif
                        </label>
                        @if ($field === 'allocation')
                            <x-select-input id="aw-cash-allocation" class="w-full min-w-0" x-model="cashInputs.allocation"
                                @change="cashInputs.invoice = ''" autocomplete="off"
                                x-bind:aria-invalid="cashField === 'allocation'" x-bind:aria-describedby="cashField === 'allocation' ? 'aw-cash-allocation-error' : null">
                                <option value="">{{ __('assistant_workspace.cash_guide.choose') }}</option>
                                <option value="unallocated">{{ __('assistant_workspace.unallocated') }}</option>
                                <option value="invoice">{{ __('assistant_workspace.cash_guide.one') }}</option>
                            </x-select-input>
                        @elseif ($field === 'amount')
                            <x-text-input type="text" id="aw-cash-amount" class="w-full min-w-0 tabular-nums" dir="ltr" inputmode="decimal"
                                x-model="cashInputs.amount" autocomplete="off" @focus="$el.select()"
                                x-bind:aria-invalid="cashField === 'amount'" x-bind:aria-describedby="cashField === 'amount' ? 'aw-cash-amount-error' : null" />
                        @else
                            <x-text-input type="text" id="aw-cash-{{ $field }}" class="w-full min-w-0" dir="auto" autocomplete="off"
                                autocapitalize="off" autocorrect="off" spellcheck="false" x-model="cashInputs.{{ $field }}"
                                x-bind:aria-invalid="cashField === '{{ $field }}'" x-bind:aria-describedby="cashField === '{{ $field }}' ? 'aw-cash-{{ $field }}-error' : null" />
                        @endif
                        <span id="aw-cash-{{ $field }}-error" class="aw-error" role="alert" x-show="cashField === '{{ $field }}'">
                            @if ($field === 'other')
                                <span x-show="workAction === 'account.transfer' && cashInputs.account === cashInputs.other">{{ __('assistant_workspace.cash_guide.different') }}</span>
                                <span x-show="workAction !== 'account.transfer' || cashInputs.account !== cashInputs.other">{{ __('assistant_workspace.cash_guide.label_error') }}</span>
                            @else
                                {{ __('assistant_workspace.cash_guide.'.(in_array($field, ['amount', 'allocation']) ? $field : 'label').'_error') }}
                            @endif
                        </span>
                    </div>
                @endforeach
            </div>
            <div class="aw-actions">
                <x-primary-button type="submit">{{ __('assistant_workspace.work_review') }}</x-primary-button>
                <button type="button" class="aw-link" @click="resetCash()">{{ __('assistant_workspace.cash_guide.reset') }}</button>
                <button type="button" class="aw-link" @click="cashText = true; $nextTick(() => $refs.composer.focus())">{{ __('assistant_workspace.cash_guide.write') }}</button>
                <button type="button" class="aw-link" x-show="phase === 'idle'" @click="chooseWork('')">{{ __('assistant_workspace.back') }}</button>
            </div>
        </fieldset>
    </form>
</template>
