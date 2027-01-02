<template x-if="isPayrollReversal()">
    <div class="aw-record-details">
        <p x-show="!recordParent">{{ $p['original_hint'] }}</p>
        <p x-show="recordParent">{{ $p['reason_only'] }}</p>
        <div class="aw-fields">
            <label>{{ $p['original_number'] }}
                <x-assistant.record-input field="number" required dir="ltr" autocapitalize="off" autocorrect="off" spellcheck="false" x-bind:readonly="recordParent" />
            </label>
            <label>{{ $p['reason'] }}
                <x-assistant.record-input field="reason" required dir="auto" autocapitalize="off" autocorrect="off" spellcheck="false" />
            </label>
        </div>
    </div>
</template>
<template x-if="isPayroll() && !isPayrollReversal()">
    <div class="aw-record-details">
        <p x-text="labels.payrollEffect[recordAction]"></p>
        <p x-show="recordParent">{{ $p['locked'] }}</p>
        <template x-if="advanceName && !recordParent && recordAction === 'employee.advance'">
            <div class="grid gap-2">
                <p>{{ $p['advance_for'] }} <bdi x-text="advanceName"></bdi>. {{ $p['advance_hint'] }}</p>
                @if (($workspace['staffReports'] ?? false) === true)
                    <template x-if="canSearchAdvance()">
                        <div>
                            <x-secondary-button type="button" @click="searchAdvance()">{{ $p['find_employee'] }}</x-secondary-button>
                            @include('assistant.staff-results', ['st' => [
                                'choose_employee' => __('assistant_workspace.statements.choose_employee'),
                                'no_matches' => $p['advance_no_matches'],
                                'more_matches' => $p['advance_more_matches'],
                            ]])
                        </div>
                    </template>
                @endif
            </div>
        </template>
        <div class="aw-fields">
            <label>{{ $r['staff_code'] }}
                <x-assistant.record-input field="employee_code" required dir="auto" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
            </label>
            <template x-if="recordAction !== 'salary.entry'">
                <label>{{ $p['account'] }}
                    <x-assistant.record-input field="account" required dir="auto" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
                </label>
            </template>
            <template x-if="recordAction === 'salary.payment'">
                <label>{{ $p['salary_number'] }}
                    <x-assistant.record-input field="salary_number" required dir="ltr" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
                </label>
            </template>
            <template x-if="recordAction !== 'salary.entry'">
                <label>{{ $p['cash'] }} <bdi dir="ltr">ILS</bdi>
                    <x-assistant.record-input field="amount" required dir="ltr" inputmode="decimal" class="tabular-nums" />
                </label>
            </template>
        </div>
        <template x-if="recordAction === 'salary.entry'">
            <div class="aw-record-details">
                <div class="aw-fields">
                    @foreach (['period_start', 'period_end'] as $key)
                        <label>{{ $p[$key] }}
                            <x-assistant.record-input :field="$key" required type="date" dir="ltr" min="1000-01-01" x-bind:max="recordDate" />
                        </label>
                    @endforeach
                    @foreach (['base_salary', 'bonus', 'deduction'] as $key)
                        <label>{{ $p[$key] }} <bdi dir="ltr">ILS</bdi>
                            <x-assistant.record-input :field="$key" required dir="ltr" inputmode="decimal" class="tabular-nums" />
                        </label>
                    @endforeach
                </div>
                <label class="flex min-h-11 items-center gap-2">
                    <x-checkbox role="switch" x-bind:checked="recordForm.advance_number !== null" x-bind:disabled="recordParent"
                           @change="recordForm.advance_number = recordForm.advance_amount = $event.target.checked ? '' : null;
                                    clearRecordProblem('advance_number'); clearRecordProblem('advance_amount')" />
                    {{ $p['apply'] }}
                </label>
                <template x-if="recordForm.advance_number !== null">
                    <div class="aw-fields">
                        <label>{{ $p['advance_number'] }}
                            <x-assistant.record-input field="advance_number" required dir="ltr" autocapitalize="off" spellcheck="false" x-bind:readonly="recordParent" />
                        </label>
                        <label>{{ $p['advance_amount'] }} <bdi dir="ltr">ILS</bdi>
                            <x-assistant.record-input field="advance_amount" required dir="ltr" inputmode="decimal" class="tabular-nums" />
                        </label>
                    </div>
                </template>
            </div>
        </template>
    </div>
</template>
