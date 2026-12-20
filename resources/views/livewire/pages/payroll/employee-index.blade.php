<div class="min-w-0 space-y-3">
    <x-page-heading :title="__('payroll.employees')">
        @if ($canManage)
            <a href="{{ route('employees.create') }}" class="touch-action bg-primary text-sm font-semibold text-white hover:bg-primary-hover">
                {{ __('payroll.create_employee') }}
            </a>
        @endif
    </x-page-heading>

    <x-refinement-filters>
        <x-slot:search>
            <x-text-input aria-label="{{ __('payroll.search_employees') }}" id="employee-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('payroll.search_employees') }}" class="w-full min-w-0 text-base lg:text-sm" />
        </x-slot:search>
        <x-slot:statuses>
            <button type="button" wire:click="$set('status', '')" wire:loading.attr="disabled" wire:target="status" aria-pressed="{{ $status === '' ? 'true' : 'false' }}" class="touch-action shrink-0 border text-sm font-semibold {{ $status === '' ? 'border-primary bg-primary text-white' : 'border-border-control bg-surface text-text-secondary' }}">{{ __('expenses.all_statuses') }}</button>
            <button type="button" wire:click="$set('status', 'active')" wire:loading.attr="disabled" wire:target="status" aria-pressed="{{ $status === 'active' ? 'true' : 'false' }}" class="touch-action shrink-0 border text-sm font-semibold {{ $status === 'active' ? 'border-primary bg-primary text-white' : 'border-border-control bg-surface text-text-secondary' }}">{{ __('payroll.active') }}</button>
            <button type="button" wire:click="$set('status', 'inactive')" wire:loading.attr="disabled" wire:target="status" aria-pressed="{{ $status === 'inactive' ? 'true' : 'false' }}" class="touch-action shrink-0 border text-sm font-semibold {{ $status === 'inactive' ? 'border-primary bg-primary text-white' : 'border-border-control bg-surface text-text-secondary' }}">{{ __('payroll.inactive') }}</button>
        </x-slot:statuses>
    </x-refinement-filters>

    <!-- Table -->
    <div wire:loading.class="opacity-70" class="rounded-card border border-border bg-surface overflow-hidden">
        <div class="overflow-x-auto">
            <table class="data-table data-table--responsive merchant-table w-full text-sm text-start">
                <thead class="bg-surface-soft border-b border-border text-xs uppercase text-text-muted">
                    <tr>
                        <th class="px-4 py-3 text-start">{{ __('payroll.code') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('payroll.name') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('payroll.job_title') }}</th>
                        <th class="px-4 py-3 text-start">{{ __('payroll.phone') }}</th>
                        @if($canSalary)
                            <th class="px-4 py-3 text-start">{{ __('payroll.salary') }}</th>
                        @endif
                        <th class="px-4 py-3 text-start">{{ __('payroll.status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($employees as $emp)
                        <tr wire:key="employee-row-{{ $emp->id }}" data-row-surface x-data="{ expanded: false }" :data-expanded="expanded ? 'true' : 'false'" class="hover:bg-surface-soft/60 transition-colors">
                            <td class="td-secondary px-4 py-3 font-semibold text-text-secondary" data-label="{{ __('payroll.code') }}">
                                <bdi dir="ltr" class="font-mono tabular-nums">{{ $emp->code }}</bdi>
                            </td>
                            <td class="td-primary px-4 py-3 font-medium text-text-primary lg:max-w-xs lg:truncate">
                                <a href="{{ route('employees.show', $emp->public_id) }}" data-row-link id="employee-{{ $emp->public_id }}" title="{{ $emp->name }}" class="touch-action font-semibold hover:text-primary hover:underline wrap-anywhere">
                                    {{ $emp->name }}
                                </a>
                                <div class="lg:hidden font-normal text-xs text-text-secondary truncate mt-0.5">
                                    <bdi dir="ltr">{{ $emp->code }}</bdi>@if($emp->job_title) &middot; {{ $emp->job_title }}@endif
                                </div>
                            </td>
                            <td class="td-secondary px-4 py-3 text-text-secondary lg:max-w-xs lg:truncate" title="{{ $emp->job_title }}" data-label="{{ __('payroll.job_title') }}">
                                {{ $emp->job_title ?: '-' }}
                            </td>
                            <td class="td-secondary px-4 py-3 text-text-secondary" data-label="{{ __('payroll.phone') }}" dir="ltr">
                                {{ $emp->phone ?: '-' }}
                            </td>
                            @if($canSalary)
                                <td class="td-secondary px-4 py-3 whitespace-nowrap font-medium" data-label="{{ __('payroll.salary') }}" dir="ltr">
                                    @if($emp->default_salary !== null)
                                        <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($emp->default_salary) }} {{ $emp->salary_currency_code }}</bdi>
                                    @else
                                        -
                                    @endif
                                </td>
                            @endif
                            <td class="td-end px-4 py-3 whitespace-nowrap">
                                <div class="inline-flex items-center gap-2">
                                    @if($emp->active)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-success-bg text-success">
                                            {{ __('payroll.active') }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-surface-soft text-text-secondary">
                                            {{ __('payroll.inactive') }}
                                        </span>
                                    @endif
                                    <x-row-details-toggle />
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canSalary ? 6 : 5 }}" class="px-4 py-8 text-center text-text-muted">
                                @if (filled($search) || filled($status))
                                    {{ __('payroll.no_match') }}
                                    <a class="touch-action text-primary underline" href="{{ route('employees.index') }}">{{ __('expenses.reset') }}</a>
                                @else
                                    {{ __('payroll.empty_employees') }}
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($employees->count() > 0 || $employees->currentPage() > 1)
            <div class="p-4 border-t border-border">
                <x-table-pagination :paginator="$employees" />
            </div>
        @endif
    </div>
</div>
