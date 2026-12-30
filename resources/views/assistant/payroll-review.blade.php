<template x-if="review.payroll_version">
    <div>
        <div class="aw-between">{{ $p['date'] }} <bdi dir="ltr" x-text="review.terms.date"></bdi></div>
        <div class="aw-between">{{ $p['employee'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.employee.label"></bdi></div>
        <div class="aw-between">{{ $r['staff_code'] }} <bdi class="whitespace-pre-wrap break-all" x-text="review.terms.employee.code"></bdi></div>
        <template x-if="review.terms.account">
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
    </div>
</template>
