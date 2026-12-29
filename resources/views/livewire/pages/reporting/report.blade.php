<div class="space-y-3" x-data="{
        get changed() { return JSON.stringify($wire.filters) !== JSON.stringify($wire.appliedFilters) },
        showAnswer() {
            this.$refs.options.open = false
            this.$refs.options.querySelector('summary').focus()
        },
        showRequiredInput() {
            const panel = this.$refs.options
            panel.open = true
            const field = panel.querySelector('[aria-invalid=true], :required:invalid')
                || panel.querySelector('[role=alert][tabindex], [role=status][tabindex]')
                || panel.querySelector('summary')
            field.focus()
        }
    }" @report-applied.window="$nextTick(() => showAnswer())"
       @report-needs-input.window="$nextTick(() => showRequiredInput())"
       @report-page-changed.window="$nextTick(() => $refs.rows?.focus())">
    <header class="space-y-1">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <a data-report-directory href="{{ route('reports.index', $directoryDates ?? []) }}" wire:loading.attr="inert"
               class="touch-action inline-flex items-center gap-2 text-sm font-semibold text-primary hover:underline">
                <x-icon name="arrow-right" class="size-4 rotate-180 rtl:rotate-0" aria-hidden="true" />
                {{ __('reports.title') }}
            </a>
            @if ($result)
                {{-- A hidden Alpine link can keep its old href during a morph. Replace it when the applied scope changes. --}}
                <a data-report-export wire:key="report-export-{{ md5($exportUrl) }}" href="{{ $exportUrl }}"
                   x-show="!changed" x-cloak wire:loading.attr="inert"
                   class="touch-action inline-flex items-center gap-2 rounded-control border border-border-control bg-surface px-3 text-sm font-semibold text-text-primary hover:bg-surface-soft">
                    <x-icon name="file" class="size-4 text-primary" aria-hidden="true" />
                    {{ __('reports.export') }}
                </a>
            @endif
        </div>
        <h1 class="text-xl lg:text-2xl font-bold tracking-tight text-text-primary">{{ $question ?? $title }}</h1>
        @isset ($question)
            <p class="text-sm text-text-secondary">{{ $title }}</p>
        @endisset
    </header>

    @include('livewire.pages.reporting.filters')

    @if (!$errors->any())
        <p wire:key="report-prompt-{{ ($pending ?? false) ? 'pending' : 'current' }}"
           @if (!($pending ?? false)) x-show="changed" x-cloak @endif role="status"
           class="text-sm font-semibold text-text-secondary">{{ __('reports.apply_prompt') }}</p>
    @endif

    @if ($result)
        @php
            $period = $result->filters['period'] ?? null;
            $cutoff = $result->meta['as_of_date'] ?? null;
            $current = $definition['current'] && !$cutoff;
            $bothDates = in_array($result->reportType, ['payroll.summary', 'payroll.statement', 'payroll.salary-history'], true);
            $page = $result->pagination;
            $note = match ($result->reportType) {
                'sales.summary' => 'sales_note',
                'inventory.movement' => empty($result->filters['product_id']) ? 'movement_quantity_note' : null,
                'customers.statement', 'vendors.statement' => 'statement_note',
                'money.checks' => 'checks_note',
                'payroll.summary' => 'payroll_note',
                'expenses.summary' => ($result->filters['grouping'] ?? '') === 'type' ? 'expense_types_note' : null,
                default => null,
            };
        @endphp
        <div x-show="!changed" class="space-y-3" wire:key="report-result-{{ md5(serialize($result->filters)) }}">
            <dl data-report-scope aria-label="{{ __('reports.scope_applied') }}"
                class="flex flex-wrap items-baseline gap-x-5 gap-y-1.5 text-sm text-text-secondary wrap-anywhere">
                @if ($current)
                    <div><dt class="sr-only">{{ __('reports.scope_period') }}</dt><dd class="font-semibold text-text-primary">{{ __('reports.scope_now') }}</dd></div>
                @elseif ($period && (!$cutoff || $bothDates))
                    <div>
                        <dt class="inline">{{ __('reports.scope_period') }}</dt>
                        <dd class="inline font-semibold text-text-primary">
                            <bdi dir="ltr" class="tabular-nums">{{ $period['start_date'] }}@if ($period['start_date'] !== $period['end_date']) — {{ $period['end_date'] }}@endif</bdi>
                        </dd>
                    </div>
                @endif
                @if ($cutoff)
                    <div>
                        <dt class="inline">{{ $bothDates ? __('reports.scope_cutoff') : __('reports.as_of') }}</dt>
                        <dd class="inline font-semibold text-text-primary"><bdi dir="ltr" class="tabular-nums">{{ $cutoff }}</bdi></dd>
                    </div>
                @endif
                @foreach ($scope ?? [] as $field => $label)
                    <div class="min-w-0">
                        <dt class="inline">{{ $field }}</dt>
                        <dd class="inline font-semibold text-text-primary"><bdi>{{ $label }}</bdi></dd>
                    </div>
                @endforeach
                <div>
                    <dt class="inline">{{ __('reports.scope_base') }}</dt>
                    <dd class="inline font-semibold text-text-primary"><bdi dir="ltr">{{ $company->base_currency_code }}</bdi></dd>
                </div>
            </dl>
            @if ($totals)
                @include('livewire.pages.reporting.summary')
            @endif
            @if ($note)
                <p class="text-sm text-text-secondary">{{ __('reports.'.$note) }}
                    @if ($result->reportType === 'payroll.summary' && !empty($result->filters['status']))
                        {{ __('reports.payroll_status_note') }}
                    @endif
                </p>
            @endif
            @isset ($receiptsUrl)
                <div class="flex flex-wrap items-center gap-x-3">
                    <a data-report-receipts href="{{ $receiptsUrl }}" wire:loading.attr="inert"
                       class="touch-action inline-flex items-center gap-2 font-semibold text-primary hover:underline">
                        {{ __('reports.same_period_receipts') }}
                        <x-icon name="arrow-right" class="size-4 shrink-0 rtl:rotate-180" aria-hidden="true" />
                    </a>
                    @if (!empty($result->filters['warehouse_id']))
                        <span class="text-sm text-text-secondary">{{ __('reports.receipts_all_warehouses') }}</span>
                    @endif
                </div>
            @endisset
            <section x-ref="rows" tabindex="-1" aria-label="{{ __('reports.scope_rows') }}"
                     class="rounded-card bg-surface overflow-hidden scroll-mt-24">
                @if ($result->rows === [])
                    <div class="p-5 text-center text-base text-text-secondary">
                        @if (($page['total'] ?? 0) > 0)
                            <p>{{ __('reports.scope_empty_page') }}</p>
                            <x-secondary-button class="mt-3 min-h-11" wire:click="goToPage(1)" wire:loading.attr="disabled">{{ __('reports.first_page') }}</x-secondary-button>
                        @else
                            {{ __('reports.scope_no_records') }}
                        @endif
                    </div>
                @else
                    @include('livewire.pages.reporting.table')
                    @if ($page && $page['last_page'] > 1)
                        <footer class="border-t border-border px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-sm">
                            <span class="text-text-secondary">
                                {{ __('reports.page') }} {{ $page['current_page'] }} {{ __('reports.of') }} {{ $page['last_page'] }} ·
                                {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayQuantity($page['total']) }} {{ __('reports.records') }}
                            </span>
                            <div class="flex flex-wrap gap-2">
                                <x-secondary-button class="min-h-11 lg:min-h-9.5" wire:click="goToPage({{ max(1, $page['current_page'] - 1) }})"
                                    wire:loading.attr="disabled" :disabled="$page['current_page'] <= 1">{{ __('reports.previous') }}</x-secondary-button>
                                <x-secondary-button class="min-h-11 lg:min-h-9.5" wire:click="goToPage({{ $page['current_page'] + 1 }})"
                                    wire:loading.attr="disabled" :disabled="$page['current_page'] >= $page['last_page']">{{ __('reports.next') }}</x-secondary-button>
                            </div>
                        </footer>
                    @endif
                @endif
            </section>
        </div>
    @endif
</div>
