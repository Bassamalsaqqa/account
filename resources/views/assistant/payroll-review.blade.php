<template x-if="review.payroll_version || review.payroll_reversal_version">
    <div>
        <div class="aw-between">{{ $p['date'] }} <bdi dir="ltr" x-text="review.terms.date"></bdi></div>
        <div class="aw-between">{{ $p['employee'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.employee.label"></bdi></div>
        <div class="aw-between">{{ $r['staff_code'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.employee.code"></bdi></div>
        <template x-if="review.payroll_reversal_version">
            <div>
                <div class="aw-between">{{ $p['original_number'] }} <bdi dir="ltr" class="whitespace-pre-wrap break-all" x-text="review.terms.source.number"></bdi></div>
                <div class="aw-between">{{ $p['original_date'] }} <bdi dir="ltr" x-text="review.terms.source.date"></bdi></div>
                <template x-if="review.terms.account">
                    <div class="aw-between">{{ $p['account'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.account.label"></bdi></div>
                </template>
                <template x-if="review.terms.period">
                    <div>
                        @foreach (['start', 'end'] as $key)
                            <div class="aw-between">{{ $p['period_'.$key] }} <bdi dir="ltr" x-text="review.terms.period.{{ $key }}"></bdi></div>
                        @endforeach
                        <div class="aw-between">{{ $p['earned'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.period.earned + ' ILS'"></bdi></div>
                        <p x-show="!review.terms.allocation">{{ $p['no_offset'] }}</p>
                    </div>
                </template>
                <div class="aw-total">
                    <span x-show="review.terms.period">{{ $p['original_net'] }}</span>
                    <span x-show="!review.terms.period">{{ $p['original_cash'] }}</span>
                    <bdi dir="ltr" class="tabular-nums" x-text="review.terms.amount + ' ILS'"></bdi>
                </div>
                <template x-if="review.terms.allocation">
                    <div>
                        <div class="aw-between">
                            <span x-show="review.terms.period">{{ $p['advance_number'] }}</span>
                            <span x-show="!review.terms.period">{{ $p['salary_number'] }}</span>
                            <bdi dir="ltr" class="whitespace-pre-wrap break-all" x-text="review.terms.allocation.number"></bdi>
                        </div>
                        <div class="aw-between">
                            <span x-show="review.terms.period">{{ $p['restore_advance'] }}</span>
                            <span x-show="!review.terms.period">{{ $p['restore_salary'] }}</span>
                            <bdi dir="ltr" class="tabular-nums" x-text="review.terms.allocation.amount + ' ILS'"></bdi>
                        </div>
                    </div>
                </template>
                <div class="aw-between">{{ $p['reason'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.form.reason"></bdi></div>
            </div>
        </template>
        <template x-if="review.payroll_version && review.terms.account">
            <div>
                <div class="aw-between">{{ $p['account'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.account.label"></bdi></div>
                <div class="aw-total">{{ $p['cash'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.form.amount + ' ILS'"></bdi></div>
            </div>
        </template>
        <template x-if="review.action === 'salary.entry'">
            <div>
                @foreach (['period_start', 'period_end'] as $key)
                    <div class="aw-between">{{ $p[$key] }} <bdi dir="ltr" x-text="review.terms.form.{{ $key }}"></bdi></div>
                @endforeach
                @foreach (['base_salary', 'bonus', 'deduction'] as $key)
                    <div class="aw-between">{{ $p[$key] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.form.{{ $key }} + ' ILS'"></bdi></div>
                @endforeach
                <div class="aw-between">{{ $p['earned'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.earned + ' ILS'"></bdi></div>
                <p x-show="!review.terms.advance">{{ $p['no_offset'] }}</p>
            </div>
        </template>
        @foreach (['advance', 'salary'] as $source)
            <template x-if="review.terms.{{ $source }}">
                <div>
                    <div class="aw-between">{{ $p[$source.'_number'] }}
                        <bdi dir="ltr" class="whitespace-pre-wrap break-all" x-text="review.terms.{{ $source }}.number"></bdi>
                    </div>
                    <div class="aw-between">{{ $p[$source.'_before'] }}
                        <bdi dir="ltr" class="tabular-nums" x-text="review.terms.{{ $source }}.outstanding + ' ILS'"></bdi>
                    </div>
                    @if ($source === 'advance')
                        <div class="aw-between">{{ $p['advance_amount'] }}
                            <bdi dir="ltr" class="tabular-nums" x-text="review.terms.form.advance_amount + ' ILS'"></bdi>
                        </div>
                    @endif
                    <div class="aw-between">{{ $p[$source.'_after'] }}
                        <bdi dir="ltr" class="tabular-nums" x-text="review.terms.{{ $source }}.remaining + ' ILS'"></bdi>
                    </div>
                </div>
            </template>
        @endforeach
        <template x-if="review.action === 'salary.entry'">
            <div class="aw-total">{{ $p['net'] }} <bdi dir="ltr" class="tabular-nums" x-text="review.terms.net + ' ILS'"></bdi></div>
        </template>
        <p x-text="labels.payrollEffect[review.action]"></p>
        <p x-show="review.payroll_reversal_version"><strong>{{ $p['irreversible'] }}</strong></p>
    </div>
</template>
