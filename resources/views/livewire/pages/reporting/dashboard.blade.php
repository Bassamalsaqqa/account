<div class="merchant-home flex min-w-0 flex-col gap-5">
    @if (session()->has('success'))
        <p role="status" class="text-sm font-semibold text-success">{{ session('success') }}</p>
    @endif
    @php
        $canSell = auth()->user()->can('sales.invoice.create');
        $canBuy = auth()->user()->can('purchasing.purchase.create') && auth()->user()->can('purchasing.cost.view');
    @endphp
    @php($canViewReports = !empty($data['activity']) || !empty($data['accounts_url']) || !empty($data['checks']) ||
        app(\App\Application\Reporting\Presentation\ReportRegistry::class)->hasVisible(app(\App\Support\Tenancy\CompanyContext::class)->company()))
    <x-page-heading :title="__('dashboard.home')" />

    @if ($data === null || $data['activity'] !== [])
        <section class="flex min-w-0 flex-col gap-2" aria-labelledby="home-activity" x-data
                 x-init="
                     $watch('$wire.preset', value => {
                         if (value !== 'custom') $nextTick(() => { if (document.activeElement === document.body) $refs.preset?.focus() })
                     })
                     $watch('$wire.editingDates', open => {
                         if (!open && ($refs.dates?.contains(document.activeElement) || document.activeElement === document.body)) {
                             $nextTick(() => $refs.toggle?.focus())
                         }
                     })
                 ">
            <div class="flex flex-wrap items-center justify-between gap-2 md:grid md:grid-cols-[minmax(0,1fr)_auto_auto] md:gap-y-0">
                <div class="flex flex-wrap items-center gap-x-3">
                    <h2 id="home-activity" class="text-lg font-bold">{{ __('dashboard.shop_activity') }}</h2>
                    @if ($preset !== 'today')
                        <button type="button" wire:click="choosePeriod('today')" wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod"
                                class="touch-action text-sm font-semibold text-primary hover:underline">{{ __('dashboard.today') }}</button>
                    @endif
                </div>
                <x-select-input id="home-preset" x-ref="preset" class="max-w-full cursor-pointer font-semibold md:row-span-2"
                                :aria-label="__('reports.preset')" wire:change="choosePeriod($event.target.value)"
                                wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod"
                                :aria-invalid="$errors->has('preset') ? 'true' : null"
                                :aria-describedby="$errors->has('preset') ? 'home-period-error' : null">
                    @unless (in_array($preset, $quickPeriods, true))
                        <option value="" disabled selected>
                            {{ in_array($preset, \App\Application\Reporting\DTO\ReportPeriod::ALLOWED_PRESETS, true) ? __('reports.presets.'.$preset) : __('reports.preset') }}
                        </option>
                    @endunless
                    @foreach ($quickPeriods as $choice)
                        <option value="{{ $choice }}" @selected($preset === $choice)>{{ __('dashboard.'.$choice) }}</option>
                    @endforeach
                </x-select-input>
                @if ($data !== null)
                    <button type="button" x-ref="toggle" @click="$wire.editingDates = !$wire.editingDates"
                            :aria-expanded="$wire.editingDates.toString()" aria-controls="home-dates" aria-haspopup="dialog"
                            wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod"
                            class="home-range inline-flex max-w-full cursor-pointer items-center gap-2 rounded-control px-3 font-semibold md:row-span-2">
                        <x-icon name="calendar" class="size-4 shrink-0 text-primary" aria-hidden="true" />
                        <span class="sr-only">{{ __('dashboard.custom_dates') }}</span>
                        <bdi dir="ltr" class="font-mono tabular-nums" aria-live="polite">
                            <span class="whitespace-nowrap">{{ $data['period']['start_date'] }}</span>
                            @if ($data['period']['start_date'] !== $data['period']['end_date'])
                                <wbr> – <span class="whitespace-nowrap">{{ $data['period']['end_date'] }}</span>
                            @endif
                        </bdi>
                        <x-icon name="chevron-down" class="size-4 shrink-0" aria-hidden="true" ::class="{ 'rotate-180': $wire.editingDates }" />
                    </button>
                    <span class="text-sm text-text-secondary md:col-start-1 md:row-start-2">{{ __('dashboard.activity_scope') }}</span>
                @endif
            </div>
            @error('preset')
                <x-form-attention id="home-period-error" />
            @enderror

            <div id="home-dates" x-ref="dates" x-cloak x-show="$wire.editingDates" x-trap.inert.noscroll="$wire.editingDates"
                 @keydown.escape.stop="if ($refs.toggle) $wire.editingDates = false"
                 @click.self="if ($refs.toggle) $wire.editingDates = false"
                 class="dialog-shell fixed inset-0 z-[80] flex items-center justify-center"
                 role="dialog" aria-modal="true" aria-labelledby="home-period-title">
                <div class="max-h-[90dvh] w-full max-w-xl space-y-4 overflow-y-auto overscroll-contain bg-surface">
                    <div class="flex items-center justify-between gap-2">
                        <h2 id="home-period-title" class="text-lg font-bold">{{ __('reports.preset') }}</h2>
                        @if ($data !== null)
                            <button type="button" @click="$wire.editingDates = false" aria-label="{{ __('workflow.close') }}"
                                    class="grid size-11 shrink-0 cursor-pointer place-items-center">
                                <x-icon name="close" class="size-5" aria-hidden="true" />
                            </button>
                        @endif
                    </div>
                    <div class="grid gap-1">
                        @foreach ($quickPeriods as $choice)
                            <button type="button" wire:click="choosePeriod('{{ $choice }}')"
                                    wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod"
                                    aria-pressed="{{ $preset === $choice ? 'true' : 'false' }}"
                                    class="flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-control px-3 text-start font-semibold hover:bg-surface-soft">
                                {{ __('dashboard.'.$choice) }}
                                <x-icon :name="$preset === $choice ? 'check-circle' : 'chevron'"
                                        :class="$preset === $choice ? 'size-5' : 'size-5 ltr:rotate-180'" aria-hidden="true" />
                            </button>
                        @endforeach
                    </div>
                    <h3 class="text-sm font-semibold">{{ __('dashboard.custom_dates') }}</h3>
                    <form wire:submit="applyPeriod"
                          class="grid min-w-0 grid-cols-1 items-end gap-3 sm:grid-cols-[1fr_1fr_auto]"
                          aria-label="{{ __('dashboard.custom_dates') }}">
                        @foreach (['from', 'to'] as $field)
                            <div class="min-w-0">
                                <x-input-label for="home-{{ $field }}" :value="__('dashboard.'.$field.'_date')" class="mb-1" />
                                <x-text-input id="home-{{ $field }}" type="date" dir="ltr" wire:model="{{ $field }}"
                                              class="box-border w-full min-w-0 font-mono tabular-nums"
                                              wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod"
                                              :aria-invalid="$errors->has($field) ? 'true' : null"
                                              :aria-describedby="$errors->has($field) ? 'home-dates-error' : null" />
                            </div>
                        @endforeach
                        <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="choosePeriod,applyPeriod">
                            {{ __('dashboard.apply') }}
                        </x-secondary-button>
                        @if ($errors->hasAny(['from', 'to']))
                            <x-form-attention id="home-dates-error" class="col-span-full" />
                        @endif
                    </form>
                </div>
            </div>
            @if ($data !== null)
                <p wire:dirty wire:target="from,to"
                   role="status" class="text-sm font-semibold text-warning">{{ __('dashboard.dates_edited') }}</p>
            @endif
            <p wire:loading wire:target="choosePeriod,applyPeriod" role="status" class="text-sm text-text-secondary">{{ __('dashboard.updating') }}</p>

            @include('livewire.pages.reporting.home-actions')

            @if ($data !== null)
                <div class="home-totals" wire:loading.attr="inert" wire:target="choosePeriod,applyPeriod">
                    @foreach ($data['activity'] as $key => $metric)
                        <a href="{{ $metric['url'] }}" wire:navigate
                           class="home-total {{ $key === 'sales.summary' ? 'home-total-sales' : 'home-total-purchases' }}">
                            <div class="home-total-label">
                                <span>{{ __('dashboard.'.($key === 'sales.summary' ? 'sales_total' : 'purchases_total')) }}</span>
                                <x-icon name="arrow-right" class="size-4 shrink-0 rtl:rotate-180" aria-hidden="true" />
                            </div>
                            <p class="home-total-value">
                                <bdi dir="ltr" class="tabular-nums">{{ $metric['display'] }} <span class="home-currency">{{ $metric['currency'] }}</span></bdi>
                            </p>
                        </a>
                    @endforeach
                    <div class="home-report-links">
                        @if ($data['receipts_url'])
                            <a data-home-receipts href="{{ $data['receipts_url'] }}" wire:navigate
                               class="touch-action inline-flex items-center gap-2 font-semibold text-primary hover:underline">
                                {{ __('reports.questions.money_receipts') }}
                                <x-icon name="arrow-right" class="size-4 rtl:rotate-180" aria-hidden="true" />
                            </a>
                        @endif
                        <a data-home-reports href="{{ route('reports.index', ['from' => $data['period']['start_date'], 'to' => $data['period']['end_date']]) }}" wire:navigate
                           class="touch-action inline-flex items-center gap-2 font-semibold text-primary hover:underline">
                            {{ __('reports.title') }}
                        </a>
                    </div>
                </div>
            @endif
        </section>
    @else
        @include('livewire.pages.reporting.home-actions')
    @endif

    <div class="home-ledger">
        @if (!empty($data['recent']))
            <section aria-labelledby="recent-invoices" data-home-recent wire:loading.attr="inert" wire:target="choosePeriod,applyPeriod">
                <h2 id="recent-invoices" class="mb-2 text-lg font-bold">
                    {{ __($data['activity'] ? 'dashboard.recent_in_period' : 'dashboard.today_invoices') }}
                </h2>
                <ul class="divide-y divide-border rounded-card bg-surface">
                    @foreach ($data['recent'] as $row)
                        <li>
                            <a id="recent-{{ $row['public_id'] }}" data-restore-focus href="{{ route('invoices.show', $row['public_id']) }}"
                               class="grid grid-cols-[minmax(0,1fr)_fit-content(48%)] wrap-anywhere items-center gap-x-3 gap-y-0.5 px-3 py-2 hover:bg-surface-soft focus-visible:outline-2 focus-visible:outline-primary">
                                <span class="min-w-0 wrap-anywhere font-semibold">{{ $row['party'] ?? __('sales.statement_type_invoice') }}</span>
                                <bdi dir="ltr" class="text-end font-mono font-bold tabular-nums">{{ $row['amount'] }} {{ $row['currency'] }}</bdi>
                                <span class="flex flex-wrap gap-x-2 text-sm text-text-secondary">
                                    @if ($row['number'])<bdi dir="ltr" class="wrap-anywhere">{{ $row['number'] }}</bdi>@endif
                                    <bdi dir="ltr" class="tabular-nums">{{ $row['day'] }}</bdi>
                                </span>
                                <span class="text-end text-sm text-text-secondary">{{ __('sales.'.$row['status']) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($data !== null && ($data['accounts_url'] || $data['checks'] !== null))
            <section class="flex min-w-0 flex-col gap-2" aria-labelledby="home-balances">
                <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                    <div class="flex flex-wrap items-baseline gap-x-3">
                        <h2 id="home-balances" class="text-lg font-bold">{{ __('dashboard.money_now') }}</h2>
                        <span class="text-sm text-text-secondary">{{ __('dashboard.as_of') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $data['today'] }}</bdi></span>
                    </div>
                    @if ($data['accounts_url'])
                        <a href="{{ $data['accounts_url'] }}" wire:navigate class="home-action home-action-secondary">
                            <x-icon name="bank" aria-hidden="true" />
                            <span>{{ __('dashboard.all_accounts') }}</span>
                            <x-icon name="arrow-right" class="rtl:rotate-180" aria-hidden="true" />
                        </a>
                    @endif
                </div>
                <div class="home-wallets">
                    @foreach ($data['accounts'] as $account)
                        <a href="{{ $data['accounts_url'] }}" wire:navigate class="home-wallet home-wallet-{{ $account['type'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <bdi class="home-wallet-label">{{ $account['name'] }}</bdi>
                                <span class="home-wallet-type">{{ __('dashboard.account_'.$account['type']) }}</span>
                            </div>
                            <div class="home-wallet-value">
                                @if ($account['display'] !== null)
                                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $account['display'] }} <span class="home-currency">{{ $account['currency'] }}</span></bdi>
                                @else
                                    <span class="text-sm font-normal text-text-secondary">{{ __('money.unavailable') }} <bdi dir="ltr">{{ $account['currency'] }}</bdi></span>
                                @endif
                            </div>
                        </a>
                    @endforeach
                    @if ($data['accounts_url'] && $data['accounts'] === [])
                        <p class="text-sm text-text-secondary">{{ __('dashboard.no_balances') }}</p>
                    @endif
                    @if ($data['checks'] !== null)
                        <a href="{{ $data['checks']['url'] }}" wire:navigate class="home-wallet home-wallet-checks">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="home-wallet-label">{{ __('dashboard.checks_held') }}</span>
                                <x-icon name="check" class="size-5 shrink-0 text-checks" aria-hidden="true" />
                            </div>
                            <div class="home-wallet-value">
                                @forelse ($data['checks']['amounts'] as $amount)
                                    <bdi dir="ltr" class="font-mono tabular-nums">{{ $amount['display'] }} <span class="home-currency">{{ $amount['currency'] }}</span></bdi>
                                @empty
                                    <span class="text-sm font-normal text-text-secondary">{{ __('dashboard.no_checks') }}</span>
                                @endforelse
                            </div>
                        </a>
                    @endif
                </div>
            </section>
        @elseif ($data !== null && $data['activity'] === [])
            <p role="status" class="rounded-card bg-surface p-4 text-sm text-text-secondary">{{ __('dashboard.restricted_notice') }}</p>
        @endif

        @php($reportsInMenu = $canViewReports && empty($data['activity']))
        @if ($reportsInMenu || auth()->user()->canAny(['sales.invoice.view', 'sales.quote.view', 'purchasing.purchase.view', 'money.expense.view', 'inventory.stock.view', 'inventory.product.manage']))
            <nav aria-labelledby="home-shortcuts" class="flex min-w-0 flex-col gap-2">
                <h2 id="home-shortcuts" class="text-lg font-bold">{{ __('dashboard.quick_navigation') }}</h2>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] gap-1 rounded-card bg-surface p-1">
                    @can('sales.invoice.view')
                        <a href="{{ route('invoices.index') }}" wire:navigate class="home-shortcut">
                            <x-icon name="receipt" aria-hidden="true" />
                            <span>{{ __('app.nav_sales_invoices') }}</span>
                        </a>
                    @endcan
                    @can('sales.quote.view')
                        <a href="{{ route('quotations.index') }}" wire:navigate class="home-shortcut">
                            <x-icon name="quote" aria-hidden="true" />
                            <span>{{ __('app.nav_quotes') }}</span>
                        </a>
                    @endcan
                    @can('purchasing.purchase.view')
                        <a href="{{ route('purchases.index') }}" wire:navigate class="home-shortcut">
                            <x-icon name="cart" aria-hidden="true" />
                            <span>{{ __('app.nav_purchase_invoices') }}</span>
                        </a>
                    @endcan
                    @can('money.expense.view')
                        <a href="{{ route('expenses.index') }}" wire:navigate class="home-shortcut">
                            <x-icon name="money" aria-hidden="true" />
                            <span>{{ __('app.nav_expenses') }}</span>
                        </a>
                    @endcan
                    @canany(['inventory.stock.view', 'inventory.product.manage'])
                        <a href="{{ route('inventory.expiry') }}" wire:navigate class="home-shortcut">
                            <x-icon name="expiry" aria-hidden="true" />
                            <span>{{ __('app.nav_expiry_center') }}</span>
                        </a>
                    @endcanany
                    @if ($reportsInMenu)
                        <a href="{{ route('reports.index') }}" wire:navigate class="home-shortcut">
                            <x-icon name="chart" aria-hidden="true" />
                            <span>{{ __('reports.title') }}</span>
                        </a>
                    @endif
                </div>
            </nav>
        @endif
    </div>
</div>
