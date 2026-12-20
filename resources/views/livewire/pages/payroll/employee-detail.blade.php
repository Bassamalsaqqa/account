<div class="mx-auto max-w-5xl space-y-3 wrap-anywhere">
    <header class="flex flex-wrap items-center justify-between gap-2">
        <div class="min-w-0">
            <h1 class="text-xl font-bold">{{ $employee->name }}</h1>
            <div class="flex flex-wrap items-center gap-2 text-sm text-text-secondary">
                <bdi dir="ltr" class="font-mono tabular-nums">{{ $employee->code }}</bdi>
                @if ($employee->trashed())
                    <x-badge variant="neutral">{{ __('payroll.archived') }}</x-badge>
                @elseif ($employee->active)
                    <x-badge variant="success">{{ __('payroll.active') }}</x-badge>
                @else
                    <x-badge variant="neutral">{{ __('payroll.inactive') }}</x-badge>
                @endif
            </div>
        </div>
        <a href="{{ route('employees.index') }}#employee-{{ $employee->public_id }}" class="touch-action bg-surface text-sm text-text-secondary"
           x-data x-init="if (document.referrer) { const source = new URL(document.referrer); if (source.origin === location.origin && source.pathname === $el.pathname) $el.search = source.search }">
            <x-icon name="arrow-right" class="size-4 ltr:rotate-180" /> {{ __('payroll.employees') }}
        </a>
    </header>
    <div class="flex flex-wrap items-center gap-2">
        @if($detail['has_manage'] && ! $employee->trashed())
            <a href="{{ route('employees.edit', $employee->public_id) }}" class="touch-action inline-flex items-center rounded-control border border-border bg-surface px-3 py-2 text-sm font-semibold text-text-secondary hover:bg-surface-soft">
                {{ __('payroll.edit_employee') }}
            </a>
        @endif
        @if($canManageAdvances && $employee->active && ! $employee->trashed())
            <a href="{{ route('payroll.advances.create', ['employee' => $employee->public_id]) }}" class="touch-action inline-flex items-center rounded-control border border-border bg-surface px-3 py-2 text-sm font-semibold text-text-secondary hover:bg-surface-soft">
                {{ __('payroll.create_advance') }}
            </a>
        @endif
        @if($canPostSalary && $employee->active && ! $employee->trashed())
            <a href="{{ route('payroll.salary-entries.create', ['employee' => $employee->public_id]) }}" class="touch-action inline-flex items-center rounded-control border border-border-control bg-surface px-3 py-2 text-sm font-semibold text-primary hover:bg-surface-soft">
                {{ __('payroll.create_salary_entry') }}
            </a>
        @endif
        @if($canPaySalary && $detail['has_salary_view'])
            <a href="{{ route('payroll.salary-payments.create', ['employee' => $employee->public_id]) }}" class="touch-action inline-flex items-center rounded-control bg-primary px-3 py-2 text-sm font-semibold text-white hover:bg-primary-hover">
                {{ __('payroll.create_salary_payment') }}
            </a>
        @endif
    </div>

    @if(session()->has('success'))
        <div role="status" class="text-sm font-semibold text-success">
            {{ session('success') }}
        </div>
    @endif

    <!-- Tabs Header -->
    <div class="border-b border-border">
        <div role="tablist"
             aria-label="{{ __('payroll.employee') }}"
             @keydown="window.handleTablistKeydown?.($event, $el)"
             class="flex flex-wrap gap-x-4 gap-y-1">
            <button type="button"
                    role="tab"
                    id="tab-employee-overview"
                    aria-controls="panel-employee"
                    aria-selected="{{ $tab === 'overview' ? 'true' : 'false' }}"
                    tabindex="{{ $tab === 'overview' ? '0' : '-1' }}"
                    wire:click="$set('tab', 'overview')"
                    class="min-h-11 min-w-11 py-2 text-sm font-semibold border-b-2 cursor-pointer {{ $tab === 'overview' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-secondary' }}">
                {{ __('payroll.identity') }}
            </button>
            @if($detail['has_advance_manage'] || $detail['has_salary_view'])
                <button type="button"
                        role="tab"
                        id="tab-employee-advances"
                        aria-controls="panel-employee"
                        aria-selected="{{ $tab === 'advances' ? 'true' : 'false' }}"
                        tabindex="{{ $tab === 'advances' ? '0' : '-1' }}"
                        wire:click="$set('tab', 'advances')"
                        class="min-h-11 min-w-11 py-2 text-sm font-semibold border-b-2 cursor-pointer {{ $tab === 'advances' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-secondary' }}">
                    {{ __('payroll.advances') }} ({{ $advanceCount }})
                </button>
            @endif
            @if($detail['has_salary_view'])
                <button type="button"
                        role="tab"
                        id="tab-employee-salaries"
                        aria-controls="panel-employee"
                        aria-selected="{{ $tab === 'salaries' ? 'true' : 'false' }}"
                        tabindex="{{ $tab === 'salaries' ? '0' : '-1' }}"
                        wire:click="$set('tab', 'salaries')"
                        class="min-h-11 min-w-11 py-2 text-sm font-semibold border-b-2 cursor-pointer {{ $tab === 'salaries' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-secondary' }}">
                    {{ __('payroll.salary_entries') }} ({{ $salaryCount }})
                </button>
                <button type="button"
                        role="tab"
                        id="tab-employee-statement"
                        aria-controls="panel-employee"
                        aria-selected="{{ $tab === 'statement' ? 'true' : 'false' }}"
                        tabindex="{{ $tab === 'statement' ? '0' : '-1' }}"
                        wire:click="$set('tab', 'statement')"
                        class="min-h-11 min-w-11 py-2 text-sm font-semibold border-b-2 cursor-pointer {{ $tab === 'statement' ? 'border-primary text-primary' : 'border-transparent text-text-muted hover:text-text-secondary' }}">
                    {{ __('payroll.statement') }}
                </button>
            @endif
        </div>
    </div>

    <div role="tabpanel"
         id="panel-employee"
         aria-labelledby="tab-employee-{{ $tab }}"
         tabindex="0"
         wire:key="employee-panel-{{ $tab }}"
         wire:loading.class="opacity-70">
    @if ($tab === 'overview')
        <dl class="grid gap-3 rounded-card border border-border bg-surface p-4 text-sm sm:grid-cols-2">
            @if ($detail['has_salary_view'])
                <div>
                    <dt class="text-text-secondary">{{ __('payroll.salary') }}</dt>
                    <dd><bdi class="text-xl font-bold tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($employee->default_salary) }} {{ $employee->salary_currency_code }}</bdi></dd>
                </div>
            @endif
            <div>
                <dt class="text-text-secondary">{{ __('payroll.phone') }}</dt>
                <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ $employee->phone ?: '—' }}</bdi></dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('payroll.job_title') }}</dt>
                <dd>{{ $employee->job_title ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-text-secondary">{{ __('payroll.hire_date') }}</dt>
                <dd><bdi dir="ltr" class="font-mono tabular-nums">{{ $employee->hire_date?->toDateString() ?? '—' }}</bdi></dd>
            </div>
            @if (filled($employee->notes))
                <div class="col-span-full">
                    <dt class="text-text-secondary">{{ __('payroll.notes') }}</dt>
                    <dd class="whitespace-pre-line">{{ $employee->notes }}</dd>
                </div>
            @endif
        </dl>
    @endif

    <!-- Tab 2: Advances -->
    @if($tab === 'advances' && ($detail['has_advance_manage'] || $detail['has_salary_view']))
        <div class="rounded-card border border-border bg-surface overflow-hidden">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                    <thead class="bg-surface-soft border-b border-border text-sm uppercase text-text-muted">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ __('payroll.advance_number') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.advance_date') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.payment_method') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.original_amount') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.remaining_amount') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.status') }}</th>
                            @if($canManageAdvances || $canViewChecks)
                                <th class="px-4 py-3 text-end">{{ __('payroll.actions') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse($advancePositions as $pos)
                            @php($adv = $pos['advance'])
                            <tr wire:key="edet-adv-{{ $adv->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60">
                                <td class="td-primary px-4 py-3 font-semibold">
                                    <div class="flex items-center gap-2">
                                        <bdi dir="ltr" class="font-mono tabular-nums">{{ $adv->advance_number }}</bdi>
                                        <span class="lg:hidden inline-flex px-2 py-0.5 rounded text-xs font-semibold shrink-0 {{ $adv->status === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                            {{ __('expenses.'.$adv->status) }}
                                        </span>
                                    </div>
                                    <div class="lg:hidden font-normal text-xs text-text-secondary mt-0.5">
                                        <bdi dir="ltr">{{ $adv->advance_date->toDateString() }}</bdi> &middot; {{ __('payroll.'.$adv->payment_method) }}
                                    </div>
                                </td>
                                <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('payroll.advance_date') }}" dir="ltr">{{ $adv->advance_date->toDateString() }}</td>
                                <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('payroll.payment_method') }}">{{ __('payroll.'.$adv->payment_method) }}</td>
                                <td class="td-secondary px-4 py-3 font-medium" data-label="{{ __('payroll.original_amount') }}" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($pos['original_amount']) }} {{ $pos['currency_code'] }}</td>
                                <td class="td-end px-4 py-3 font-bold {{ $pos['is_available'] ? 'text-success' : 'text-text-muted' }}">
                                    <div class="flex flex-wrap items-center justify-end gap-1">
                                        <div>
                                            <p class="text-xs font-normal text-text-secondary lg:hidden">{{ __('payroll.remaining_amount') }}</p>
                                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($pos['remaining_amount']) }} {{ $pos['currency_code'] }}</bdi>
                                        </div>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                                <td class="td-secondary px-4 py-3" data-label="{{ __('payroll.status') }}">
                                    <span class="inline-flex px-2 py-0.5 rounded text-sm font-semibold {{ $adv->status === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                        {{ __('expenses.'.$adv->status) }}
                                    </span>
                                </td>
                                @if($canManageAdvances || $canViewChecks)
                                    <td class="table-actions px-4 py-3 text-end">
                                        @if($canManageAdvances && $adv->status === 'posted' && $pos['is_available'] && $adv->payment_method !== 'check')
                                            <button type="button" wire:click="openReversalReview('advance', {{ $adv->id }})" aria-haspopup="dialog" id="review-advance-{{ $adv->id }}" class="touch-action text-sm text-danger hover:bg-surface-soft" wire:loading.attr="disabled" wire:target="openReversalReview">
                                                {{ __('payroll.reverse_advance') }}
                                            </button>
                                        @elseif($canViewChecks && $adv->payment_method === 'check' && $adv->check)
                                            <a href="{{ route('money.checks.show', $adv->check->public_id) }}" class="touch-action text-sm font-semibold text-primary hover:underline">
                                                {{ __('payroll.check') }}
                                            </a>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $canManageAdvances || $canViewChecks ? 7 : 6 }}" class="px-4 py-8 text-center text-text-muted">
                                    {{ __('payroll.empty_advances') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
                <div class="p-4"><x-table-pagination :paginator="$advancePositions" /></div>
        </div>
    @endif

    <!-- Tab 3: Salary Entries -->
    @if($tab === 'salaries' && $detail['has_salary_view'])
        <div class="rounded-card border border-border bg-surface overflow-hidden">
            <div class="overflow-x-auto">
                <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                    <thead class="bg-surface-soft border-b border-border text-sm uppercase text-text-muted">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ __('payroll.entry_number') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.recognition_date') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.period') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.earned_salary') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.advances_applied') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.net_payable') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.remaining_payable') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('payroll.status') }}</th>
                            @if($canReverseSalary)
                                <th class="px-4 py-3 text-end">{{ __('payroll.reverse_action') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse($salaryPositions as $pos)
                            @php($ent = $pos['entry'])
                            <tr wire:key="edet-sal-{{ $ent->id }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60">
                                <td class="td-primary px-4 py-3 font-semibold">
                                    <div class="flex items-center gap-2">
                                        <bdi dir="ltr" class="font-mono tabular-nums">{{ $ent->salary_number }}</bdi>
                                        <span class="lg:hidden inline-flex px-2 py-0.5 rounded text-xs font-semibold shrink-0 {{ $ent->status === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                            {{ __('expenses.'.$ent->status) }}
                                        </span>
                                    </div>
                                    <div class="lg:hidden font-normal text-xs text-text-secondary mt-0.5" dir="ltr">
                                        {{ $ent->period_start->toDateString() }} &ndash; {{ $ent->period_end->toDateString() }}
                                    </div>
                                </td>
                                <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('payroll.recognition_date') }}" dir="ltr">{{ $ent->recognition_date->toDateString() }}</td>
                                <td class="td-secondary px-4 py-3 text-text-secondary text-sm" data-label="{{ __('payroll.period') }}" dir="ltr">
                                    {{ $ent->period_start->toDateString() }} – {{ $ent->period_end->toDateString() }}
                                </td>
                                <td class="td-secondary px-4 py-3 font-medium" data-label="{{ __('payroll.earned_salary') }}" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($ent->earned_salary) }} {{ $ent->currency_code }}</td>
                                <td class="td-secondary px-4 py-3 text-warning font-medium" data-label="{{ __('payroll.advances_applied') }}" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($ent->advance_applied) }} {{ $ent->currency_code }}</td>
                                <td class="td-secondary px-4 py-3 font-bold" data-label="{{ __('payroll.net_payable') }}" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($pos['net_payable']) }} {{ $pos['currency_code'] }}</td>
                                <td class="td-end px-4 py-3 font-bold {{ $pos['is_unpaid'] ? 'text-primary' : 'text-success' }}">
                                    <div class="flex flex-wrap items-center justify-end gap-1">
                                        <div>
                                            <p class="text-xs font-normal text-text-secondary lg:hidden">{{ __('payroll.remaining_payable') }}</p>
                                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($pos['remaining_payable']) }} {{ $pos['currency_code'] }}</bdi>
                                        </div>
                                        <x-row-details-toggle />
                                    </div>
                                </td>
                                <td class="td-secondary px-4 py-3" data-label="{{ __('payroll.status') }}">
                                    <span class="inline-flex px-2 py-0.5 rounded text-sm font-semibold {{ $ent->status === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                        {{ __('expenses.'.$ent->status) }}
                                    </span>
                                </td>
                                @if($canReverseSalary)
                                    <td class="table-actions px-4 py-3 text-end">
                                        @if($ent->status === 'posted')
                                            <button type="button" wire:click="openReversalReview('salary', {{ $ent->id }})" aria-haspopup="dialog" id="review-salary-{{ $ent->id }}" class="touch-action text-sm text-danger hover:bg-surface-soft" wire:loading.attr="disabled" wire:target="openReversalReview">
                                                {{ __('payroll.reverse_salary_entry') }}
                                            </button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $canReverseSalary ? 9 : 8 }}" class="px-4 py-8 text-center text-text-muted">
                                    {{ __('payroll.empty_entries') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
                <div class="p-4"><x-table-pagination :paginator="$salaryPositions" /></div>
        </div>
    @endif

    <!-- Tab 4: Statement -->
    @if($tab === 'statement' && $detail['has_salary_view'])
        <div class="space-y-3">
            <!-- Balances by Currency -->
            <div class="grid gap-4 sm:grid-cols-2 md:grid-cols-3">
                @foreach($statement['balances_by_currency'] as $curr => $bal)
                    <div class="rounded-card border border-border bg-surface p-4 space-y-2">
                        <div class="flex justify-between items-center">
                            <span class="font-bold text-base text-primary"><bdi dir="ltr">{{ $curr }}</bdi></span>
                            <span class="text-sm text-text-muted uppercase">{{ __('payroll.balances') }}</span>
                        </div>
                        <div class="border-t border-border pt-2 space-y-1 text-sm">
                            <div class="flex flex-wrap justify-between gap-2">
                                <span class="text-text-secondary">{{ __('payroll.outstanding_advance') }}:</span>
                                <span class="font-semibold text-warning tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($bal['outstanding_advance']) }}</span>
                            </div>
                            <div class="flex flex-wrap justify-between gap-2">
                                <span class="text-text-secondary">{{ __('payroll.outstanding_payable') }}:</span>
                                <span class="font-semibold text-primary tabular-nums" dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($bal['outstanding_payable']) }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <!-- Statement Table -->
            <div class="rounded-card border border-border bg-surface overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                        <thead class="bg-surface-soft border-b border-border text-sm uppercase text-text-muted">
                            <tr>
                                <th class="px-4 py-3 text-start">{{ __('payroll.statement_date') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('payroll.statement_type') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('payroll.statement_ref') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('payroll.statement_details') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('payroll.amount') }}</th>
                                <th class="px-4 py-3 text-start">{{ __('payroll.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse($statementEvents as $evt)
                                <tr wire:key="edet-stmt-{{ $evt['type'] }}-{{ $evt['id'] }}" x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60">
                                    <td class="td-secondary px-4 py-3 whitespace-nowrap text-text-secondary" data-label="{{ __('payroll.statement_date') }}" dir="ltr">{{ $evt['date'] }}</td>
                                    <td class="td-secondary px-4 py-3 font-semibold" data-label="{{ __('payroll.statement_type') }}">
                                        @if($evt['type'] === 'advance')
                                            <span class="text-warning">{{ __('payroll.advance') }}</span>
                                        @elseif($evt['type'] === 'salary_entry')
                                            <span class="text-primary">{{ __('payroll.salary_entry') }}</span>
                                        @else
                                            <span class="text-success">{{ __('payroll.salary_payment') }}</span>
                                        @endif
                                    </td>
                                    <td class="td-primary px-4 py-3 font-medium">
                                        <div class="flex items-center gap-2">
                                            <bdi dir="ltr" class="font-mono font-semibold truncate">{{ $evt['number'] }}</bdi>
                                            <span class="lg:hidden inline-flex px-2 py-0.5 rounded text-xs font-semibold shrink-0 {{ $evt['status'] === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                                {{ __('expenses.'.$evt['status']) }}
                                            </span>
                                        </div>
                                        <div class="lg:hidden font-normal text-xs text-text-secondary mt-0.5">
                                            <bdi dir="ltr" class="font-mono">{{ $evt['date'] }}</bdi> &middot; {{ __('payroll.'.$evt['type']) }}
                                        </div>
                                    </td>
                                    <td class="td-secondary px-4 py-3 text-text-secondary text-sm" data-label="{{ __('payroll.statement_details') }}">
                                        @if($evt['type'] === 'salary_entry')
                                            <bdi dir="ltr" class="tabular-nums">{{ str_replace(' to ', ' – ', $evt['period']) }}</bdi>
                                            {{ __('payroll.advance_settlement') }} <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($evt['advance_applied']) }} {{ $evt['currency_code'] }}</bdi>
                                        @elseif(isset($evt['method']))
                                            {{ __('payroll.'.$evt['method']) }}
                                        @endif
                                    </td>
                                    <td class="td-end px-4 py-3 font-bold">
                                        <div class="flex flex-wrap items-center justify-end gap-1">
                                            <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($evt['type'] === 'salary_entry' ? $evt['net_payable'] : ($evt['amount'] ?? '')) }} {{ $evt['currency_code'] }}</bdi>
                                            <x-row-details-toggle />
                                        </div>
                                    </td>
                                    <td class="table-actions px-4 py-3">
                                        <span class="inline-flex px-2 py-0.5 rounded text-sm font-semibold {{ $evt['status'] === 'posted' ? 'bg-success-bg text-success' : 'bg-danger-bg text-danger' }}">
                                            {{ __('expenses.'.$evt['status']) }}
                                        </span>
                                        @if(isset($evt['check']))
                                            <a href="{{ route('money.checks.show', $evt['check']['public_id']) }}" class="touch-action inline-flex items-center gap-1 text-sm font-semibold text-primary hover:underline">
                                                {{ __('payroll.check') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $evt['check']['number'] }}</bdi>
                                                · {{ __('money.'.$evt['check']['status']) }}
                                            </a>
                                        @endif
                                        @if($evt['type']==='salary_payment' && $evt['status']==='posted' && $canReverseSalary && $evt['method']!=='check')
                                            <button wire:click="openReversalReview('salary_payment', {{ $evt['id'] }})" type="button" aria-haspopup="dialog" id="review-payment-{{ $evt['id'] }}" wire:loading.attr="disabled" wire:target="openReversalReview" class="touch-action text-sm text-danger hover:bg-surface-soft">{{ __('payroll.reverse_payment') }}</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-text-muted">
                                        {{ __('payroll.empty_movements') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="p-4"><x-table-pagination :paginator="$statementEvents" /></div>
            </div>
        </div>
    @endif
    </div>
    <x-standalone-reversal-review />
</div>
