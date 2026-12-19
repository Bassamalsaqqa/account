<div class="space-y-5" x-data="{
    activeGroup: 'all',
    query: '',
    matches(report) {
        const matchesGroup = this.activeGroup === 'all' || report.group === this.activeGroup;
        const q = this.query.trim().toLocaleLowerCase();
        const matchesQuery = !q || report.title.toLocaleLowerCase().includes(q) || report.groupTitle.toLocaleLowerCase().includes(q) || report.key.toLocaleLowerCase().includes(q) || report.question.toLocaleLowerCase().includes(q);
        return matchesGroup && matchesQuery;
    }
}">
    <!-- Header -->
    <header class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-2 border-b border-border">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-text-primary">{{ __('reports.title') }}</h1>
            <p class="mt-1 text-xs sm:text-sm text-text-secondary max-w-2xl">{{ __('reports.quick_questions') }}</p>
        </div>
        <div class="flex items-center gap-2">
            <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-surface-soft border border-border text-text-secondary">
                <x-icon name="chart" class="w-3.5 h-3.5 text-primary" />
                <span>{{ array_sum(array_map('count', $groups)) }} {{ __('reports.records') }}</span>
            </span>
        </div>
    </header>

    @if ($groups !== [])
        <!-- Search & Category Filters Toolbar -->
        <div class="space-y-3">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
                <!-- Search input -->
                <div class="relative w-full md:max-w-md">
                    <x-icon name="search" class="w-4 h-4 absolute top-1/2 -translate-y-1/2 start-3 text-text-muted pointer-events-none" />
                    <input id="report-search"
                           type="search"
                           x-model="query"
                           placeholder="{{ __('dashboard.find_report_example') }}"
                           aria-label="{{ __('dashboard.find_report') }}"
                           class="w-full min-h-11 lg:min-h-10 rounded-control border border-border bg-surface ps-9 pe-4 text-sm sm:text-sm focus:border-primary focus:ring-1 focus:ring-primary shadow-2xs box-border" />
                </div>

                <!-- Reset filter action -->
                <div class="flex items-center gap-2" x-cloak x-show="activeGroup !== 'all' || query.trim()">
                    <button type="button"
                            @click="activeGroup = 'all'; query = '';"
                            class="inline-flex min-h-11 items-center gap-1 text-sm font-bold text-text-secondary hover:text-primary transition cursor-pointer">
                        <x-icon name="close" class="w-3.5 h-3.5" />
                        <span>{{ __('reports.reset') }}</span>
                    </button>
                </div>
            </div>

            <!-- Group Filter Tabs -->
            <div class="flex flex-wrap items-center gap-1.5 pb-1"
                 role="tablist"
                 aria-label="{{ __('reports.title') }}"
                 @keydown="window.handleTablistKeydown?.($event, $el)">
                <button type="button"
                        role="tab"
                        id="tab-report-group-all"
                        aria-controls="panel-report-groups"
                        :aria-selected="activeGroup === 'all' ? 'true' : 'false'"
                        :tabindex="activeGroup === 'all' ? '0' : '-1'"
                        @click="activeGroup = 'all'"
                        :class="activeGroup === 'all' ? 'bg-primary text-white shadow-xs font-extrabold' : 'bg-surface border border-border text-text-secondary hover:bg-surface-soft hover:text-text-primary font-bold'"
                        class="min-h-11 lg:min-h-9 px-3.5 rounded-control text-xs whitespace-nowrap transition cursor-pointer shrink-0 box-border">
                    {{ __('reports.all') }}
                    <span class="ms-1.5 opacity-75">({{ array_sum(array_map('count', $groups)) }})</span>
                </button>

                @foreach ($groups as $group => $reports)
                    <button type="button"
                            role="tab"
                            id="tab-report-group-{{ $group }}"
                            aria-controls="panel-report-groups"
                            :aria-selected="activeGroup === '{{ $group }}' ? 'true' : 'false'"
                            :tabindex="activeGroup === '{{ $group }}' ? '0' : '-1'"
                            @click="activeGroup = '{{ $group }}'"
                            :class="activeGroup === '{{ $group }}' ? 'bg-primary text-white shadow-xs font-extrabold' : 'bg-surface border border-border text-text-secondary hover:bg-surface-soft hover:text-text-primary font-bold'"
                            class="min-h-11 lg:min-h-9 px-3.5 rounded-control text-xs whitespace-nowrap transition cursor-pointer shrink-0 box-border">
                        {{ __('reports.groups.'.$group) }}
                        <span class="ms-1.5 opacity-75">({{ count($reports) }})</span>
                    </button>
                @endforeach
            </div>
        </div>

        @php
            $groupIcons = [
                'sales' => 'receipt',
                'customers' => 'users',
                'purchases' => 'cart',
                'vendors' => 'truck',
                'inventory' => 'box',
                'money' => 'bank',
                'expenses' => 'money',
                'payroll' => 'users',
                'profit' => 'chart',
            ];
            // Keep the existing authorized list. One destination and one tab stop per report.
            $questions = __('reports.questions');
            $directory = [];
            foreach ($groups as $group => $reports) {
                foreach ($reports as $report) {
                    $alias = str_replace('.', '_', $report['key']);
                    $directory[] = $report + [
                        'group' => $group,
                        'groupTitle' => __('reports.groups.'.$group),
                        'question' => $questions[$alias] ?? '',
                    ];
                }
            }
            $order = array_flip(array_keys($questions));
            $rank = static fn ($item) => $order[str_replace('.', '_', $item['key'])] ?? PHP_INT_MAX;
            usort($directory, static fn ($a, $b) => $rank($a) <=> $rank($b));
        @endphp

        <div id="panel-report-groups" role="tabpanel" :aria-labelledby="'tab-report-group-' + activeGroup"
             tabindex="0" class="space-y-4">
            <ul class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
                @foreach ($directory as $entry)
                    <li x-show="matches(@js($entry))" class="bg-surface rounded-lg overflow-hidden">
                        <a href="{{ route('reports.show', ['reportKey' => $entry['key']]) }}"
                           class="flex h-full min-h-12 items-center gap-3 px-4 py-3 hover:bg-surface-soft focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary">
                            <x-icon :name="$groupIcons[$entry['group']] ?? 'chart'" class="size-5 shrink-0 text-primary" />
                            <span class="flex-1 min-w-0">
                                @if($entry['question'] !== '')
                                    <span class="block text-base font-bold text-text-primary">{{ $entry['question'] }}</span>
                                    <span class="block text-sm text-text-secondary">{{ $entry['title'] }}</span>
                                @else
                                    <span class="text-sm font-semibold text-text-primary">{{ $entry['title'] }}</span>
                                @endif
                            </span>
                            <x-icon name="chevron" class="size-4 shrink-0 text-text-secondary rtl:rotate-180" />
                        </a>
                    </li>
                @endforeach
            </ul>
        <!-- No Match Found Notice -->
        <div x-cloak
             x-show="@js($directory).every(rep => !matches(rep))"
             class="rounded-xl border border-border bg-surface p-8 text-center space-y-3">
            <x-icon name="search" class="w-8 h-8 text-text-muted mx-auto opacity-50" />
            <p class="text-sm font-bold text-text-primary">{{ __('dashboard.no_report_match') }}</p>
            <button type="button"
                    @click="activeGroup = 'all'; query = '';"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-control bg-surface-soft hover:bg-surface-muted text-sm font-bold text-text-primary border border-border transition cursor-pointer">
                <span>{{ __('reports.reset') }}</span>
            </button>
        </div>
        </div>
    @else
        <div class="rounded-xl bg-surface border border-border p-8 text-center text-sm text-text-secondary">
            {{ __('reports.restricted') }}
        </div>
    @endif
</div>
