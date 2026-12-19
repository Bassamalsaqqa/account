@php
    $required = $definition['required'];
    $missingField = collect($required)->first(fn ($key) => blank($filters[$key] ?? null));
    $hasPeriod = in_array('period', $definition['filters'] ?? [], true);
@endphp
<details x-ref="options" wire:ignore.self class="rounded-card bg-surface border border-border"
         @if ($missing || $errors->any() || !$result) open @endif>
    <summary class="min-h-11 px-4 py-3 cursor-pointer text-sm font-bold text-primary">
        {{ $missingField ? __('reports.select_'.$missingField) : __('reports.adjust_report') }}
    </summary>
    <form wire:submit="applyFilters" class="px-4 pb-4 space-y-4" aria-label="{{ __('reports.filters') }}">
        @error('selectorSearch')<p class="text-sm text-danger" tabindex="-1" role="alert">{{ $message }}</p>@enderror
        @error('filters')<p class="text-sm text-danger font-semibold" tabindex="-1" role="alert">{{ $message }}</p>@enderror
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 items-end">
            @foreach ($required as $field)
                <div class="grid gap-1.5 min-w-0">
                    <label for="report-{{ $field }}" class="text-sm font-bold text-text-secondary">{{ __('reports.'.$field) }}</label>
                    @if (isset($options[$field]))
                        <x-report-party-selector :field="$field" :values="$options[$field]" required />
                    @else
                        <p role="status" tabindex="-1" class="text-sm text-text-secondary">{{ __('reports.restricted') }}</p>
                    @endif
                </div>
            @endforeach
            @if ($hasPeriod)
                <div class="grid gap-1.5 min-w-0">
                    <label for="report-preset" class="text-sm font-semibold text-text-secondary">{{ __('reports.preset') }}</label>
                    <x-select-input id="report-preset" wire:model.live="filters.preset" class="w-full min-w-0">
                        @foreach (\App\Application\Reporting\DTO\ReportPeriod::ALLOWED_PRESETS as $preset)
                            <option value="{{ $preset }}" @selected(($filters['preset'] ?? '') === $preset)>{{ __('reports.presets.'.$preset) }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                @if (($filters['preset'] ?? '') === 'custom')
                    @foreach (['from', 'to'] as $field)
                        <div class="grid gap-1.5 min-w-0" wire:key="report-custom-{{ $field }}">
                            <label for="report-{{ $field }}" class="text-sm font-semibold text-text-secondary">{{ __('reports.'.$field) }}</label>
                            <x-text-input id="report-{{ $field }}" type="date" wire:model="filters.{{ $field }}"
                                          value="{{ $filters[$field] ?? '' }}" class="w-full min-w-0 text-base lg:text-sm" dir="ltr"
                                          aria-invalid="{{ $errors->has('filters.'.$field) ? 'true' : 'false' }}"
                                          :aria-describedby="$errors->has('filters.'.$field) ? 'report-date-error' : null" />
                            @if ($field === 'to' && $errors->hasAny(['filters.from', 'filters.to']))
                                <p id="report-date-error" role="alert" class="text-sm text-danger">{{ __('reports.date_range_error') }}</p>
                            @endif
                        </div>
                    @endforeach
                @endif
            @endif
            @foreach (array_diff_key($options, array_flip($required)) as $field => $values)
                <div class="grid gap-1.5 min-w-0" wire:key="report-option-{{ $field }}">
                    <label for="report-{{ $field }}" class="text-sm font-semibold text-text-secondary">{{ __('reports.'.$field) }}</label>
                    @if ($field === 'currency_code')
                        <x-select-input id="report-{{ $field }}" wire:model="filters.{{ $field }}" class="w-full min-w-0">
                            <option value="">{{ __('reports.all') }}</option>
                            @foreach ($values as $option)
                                <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </x-select-input>
                    @else
                        <x-report-party-selector :field="$field" :values="$values" />
                    @endif
                </div>
            @endforeach
            @foreach ($definition['options'] as $field => $values)
                <div class="grid gap-1.5 min-w-0" wire:key="report-option-{{ $field }}">
                    <label for="report-{{ $field }}" class="text-sm font-semibold text-text-secondary">{{ __('reports.'.$field) }}</label>
                    <x-select-input id="report-{{ $field }}" wire:model="filters.{{ $field }}" class="w-full min-w-0">
                        @if (! ($definition['group'] === 'expenses' && in_array($field, ['grouping', 'status'], true)) && ! ($definition['key'] === 'sales.gross-profit' && $field === 'grouping'))
                            <option value="">{{ match (true) {
                                $field === 'sort' => __('reports.default_sort'),
                                $field === 'grouping' && in_array($definition['key'], ['sales.summary', 'sales.by-period', 'purchases.summary', 'purchases.by-period'], true) => __('reports.scope_ungrouped'),
                                default => __('reports.all'),
                            } }}</option>
                        @endif
                        @foreach ($values as $value)
                            <option value="{{ $value }}">{{ \App\Application\Reporting\Presentation\ReportScope::option($definition['key'], $field, $value) }}</option>
                        @endforeach
                    </x-select-input>
                </div>
            @endforeach
            <div class="grid gap-1.5 min-w-0">
                <label for="report-page-size" class="text-sm font-semibold text-text-secondary">{{ __('reports.page_size') }}</label>
                <x-select-input id="report-page-size" wire:model="filters.per_page" class="w-full min-w-0">
                    @foreach (\App\Support\TablePageSize::OPTIONS as $size)
                        <option value="{{ $size }}">{{ $size }}</option>
                    @endforeach
                </x-select-input>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-3 pt-3 border-t border-border">
            <x-primary-button wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5">{{ __('reports.apply') }}</x-primary-button>
            <x-secondary-button wire:click="resetFilters" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5">{{ __('reports.reset') }}</x-secondary-button>
            <span wire:loading.delay.short role="status" class="text-sm text-text-secondary">{{ __('reports.loading') }}</span>
        </div>
    </form>
</details>
