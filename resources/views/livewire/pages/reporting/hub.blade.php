<div class="space-y-4">
    <x-page-heading :title="__('reports.title')">
        @if ($directory && $dates)
            <x-slot:description>
                {{ __('reports.scope_period') }}
                <bdi dir="ltr" class="font-mono tabular-nums">{{ implode(' – ', array_unique($dates)) }}</bdi>
            </x-slot:description>
        @endif
    </x-page-heading>

    @if ($directory && $errors->has('dates'))
        <p role="alert" class="text-sm font-semibold text-danger">{{ $errors->first('dates') }}</p>
        <a class="touch-action inline-flex items-center font-semibold text-primary hover:underline" href="{{ route('reports.index') }}">
            {{ __('reports.use_default_dates') }}
        </a>
    @elseif ($directory)
        @php
            $icons = [
                'sales' => 'receipt', 'customers' => 'users', 'purchases' => 'cart', 'vendors' => 'truck',
                'inventory' => 'box', 'money' => 'bank', 'expenses' => 'money', 'payroll' => 'users', 'profit' => 'chart',
            ];
            $searchAliases = [
                'inventory.low-stock' => 'stock_search',
                'money.receipts' => 'receipts_search',
            ];
            if (app()->isLocale('ar')) {
                $searchAliases['customers.balances'] = 'customer_balances_search';
                $searchAliases['vendors.balances'] = 'vendor_balances_search';
            }
        @endphp
        <div class="space-y-3" x-data="{
            count: {{ count($directory) }},
            filtered: false,
            fold(text) {
                return text.toLocaleLowerCase().replace(/[\u0640\u064b-\u065f\u0670]/gu, '')
                    .replace(/[أإآٱ]/gu, 'ا').replace(/ة/gu, 'ه').replace(/ى/gu, 'ي')
                    .replace(/[؟?،,]/gu, ' ').trim()
            },
            filter() {
                const query = this.fold(this.$refs.query.value).replace(/^(?:قديش|اديش)(?=\s|$)/u, 'كم')
                const group = this.$refs.group
                const terms = query.split(/\s+/u)
                let found = 0
                for (const item of this.$refs.list.children) {
                    if (!item.dataset.report) {
                        item.hidden = Boolean(query || group.value)
                        continue
                    }
                    const matches = !group.value || group.value === item.dataset.group
                    const category = group.options.namedItem('report-group-' + item.dataset.group).text.replace(/\s+\(\d+\)$/u, '')
                    const text = this.fold(item.textContent + ' ' + item.dataset.report + ' ' + category + ' ' + (item.dataset.aliases || ''))
                    item.hidden = !matches || !terms.every(term => text.includes(term))
                    if (!item.hidden) found++
                }
                this.count = found
                this.filtered = Boolean(query || group.value)
            },
            clear() {
                this.$refs.query.value = ''
                this.$refs.group.value = ''
                this.filter()
                this.$refs.query.focus()
            }
        }" x-init="$nextTick(() => filter())" @pageshow.window="filter()">
            <div class="grid gap-x-3 gap-y-2 sm:grid-cols-[minmax(0,1fr)_minmax(11rem,16rem)]">
                <div class="relative">
                    <x-icon name="search" class="pointer-events-none absolute start-3 top-1/2 size-5 -translate-y-1/2 text-text-secondary" aria-hidden="true" />
                    <input id="report-search" x-ref="query" type="search" @input="filter()"
                           placeholder="{{ __('dashboard.find_report_example') }}" aria-label="{{ __('dashboard.find_report') }}"
                           aria-controls="report-list"
                           class="w-full min-h-11 lg:min-h-9.5 rounded-control border border-border-control bg-surface ps-10 pe-3 text-base lg:text-sm" />
                </div>
                <div class="flex min-w-0 items-center gap-3">
                    <x-select-input id="report-group" x-ref="group" @change="filter()" aria-controls="report-list"
                                    :aria-label="__('reports.choose_group')" class="min-w-0 flex-1 cursor-pointer">
                        <option value="">{{ __('reports.all_groups') }}</option>
                        @foreach ($groups as $group => $count)
                            <option id="report-group-{{ $group }}" value="{{ $group }}">{{ __('reports.groups.'.$group) }} ({{ $count }})</option>
                        @endforeach
                    </x-select-input>
                    <span role="status" class="whitespace-nowrap text-sm text-text-secondary">
                        <bdi dir="ltr" class="tabular-nums font-semibold" x-text="count">{{ count($directory) }}</bdi>
                        {{ __('reports.report_count') }}
                    </span>
                </div>
            </div>
            <button type="button" x-cloak x-show="filtered" @click="clear()"
                    class="inline-flex min-h-11 lg:min-h-9 items-center gap-1 rounded-control px-2 text-sm font-semibold text-primary hover:underline">
                <x-icon name="close" class="size-4" aria-hidden="true" />
                {{ __('reports.reset') }}
            </button>
            <p x-cloak x-show="count === 0" role="status" class="py-6 text-center text-text-secondary">
                {{ __('dashboard.no_report_match') }}
            </p>
            <ul x-ref="list" id="report-list" x-show="count > 0"
                class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-px overflow-hidden rounded-card border border-border bg-border">
                @foreach ($directory as $key => $report)
                    @php($section = in_array($key, $common, true) ? 'common' : $report['group'])
                    @if ($loop->first || $section !== $lastSection)
                        <li role="presentation" class="col-span-full bg-canvas px-4 py-2">
                            <h2 class="text-base font-bold text-text-primary">{{ $section === 'common' ? __('reports.quick_questions') : __('reports.groups.'.$section) }}</h2>
                        </li>
                    @endif
                    @php($lastSection = $section)
                    <li data-report="{{ $key }}" data-group="{{ $report['group'] }}"
                        @if (isset($searchAliases[$key])) data-aliases="{{ __('reports.'.$searchAliases[$key]) }}" @endif
                        class="min-w-0 bg-surface">
                        <a id="return-report-{{ $key }}" data-restore-focus href="{{ $report['url'] }}"
                           class="flex h-full min-h-12 items-center gap-3 px-4 py-2 lg:py-1.5 hover:bg-surface-soft focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary">
                            @if ($section === 'common')
                                <x-icon :name="$icons[$report['group']] ?? 'chart'" class="size-5 shrink-0 text-primary" aria-hidden="true" />
                            @endif
                            <span class="min-w-0 flex-1 wrap-anywhere">
                                <span class="block text-base font-bold leading-snug text-text-primary">{{ $report['question'] }}</span>
                                <span class="mt-0.5 block text-sm text-text-secondary">
                                    {{ $report['title'] }}
                                    @if ($dates && $report['basis'] !== 'period')
                                        · {{ $report['basis'] === 'current' ? __('reports.scope_now') : __('reports.at_period_end') }}
                                    @endif
                                </span>
                            </span>
                            <span aria-hidden="true" class="size-2 shrink-0 -rotate-45 border-b-2 border-e-2 border-text-secondary rtl:rotate-45"></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @else
        <p class="rounded-card border border-border bg-surface p-6 text-center text-text-secondary" role="status">
            {{ __('reports.restricted') }}
        </p>
    @endif
</div>
