<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Reporting;

use App\Application\Reporting\DTO\ReportFilters;
use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\Exceptions\ReportingException;
use App\Application\Reporting\Presentation\ReportDateNavigation;
use App\Application\Reporting\Presentation\ReportFilterOptions;
use App\Application\Reporting\Presentation\ReportPresentationPolicy;
use App\Application\Reporting\Presentation\ReportPresenter;
use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Presentation\ReportScope;
use App\Application\Reporting\Presentation\ReportSourceNavigation;
use App\Application\Reporting\Security\ReportingGuard;
use App\Support\TablePageSize;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
final class ReportView extends Component
{
    #[Locked]
    public string $reportKey;

    /** @var array<string,mixed> */
    #[Url(as: 'filters', keep: true)]
    #[Locked]
    public array $appliedFilters = [];

    /** @var array{from:string,to:string}|null */
    #[Locked]
    public ?array $directoryDates = null;

    /** @var array<string,mixed> */
    public array $filters = [];

    private bool $applying = false;

    private bool $paging = false;

    /** @var array<string,string> */
    public array $selectorSearch = [];

    public function mount(string $reportKey): void
    {
        $this->reportKey = $reportKey;
        $definition = app(ReportRegistry::class)->definition($reportKey);
        $this->filters = array_replace($definition['defaults'], $this->appliedFilters);
        $this->filters['per_page'] = TablePageSize::resolve($this->filters['per_page'] ?? 50);
        $this->normalizePeriodState();
        $this->appliedFilters = $this->filters;
        $this->directoryDates = ReportDateNavigation::resume(
            $definition, $this->appliedFilters, request()->query('directory'), app(CompanyContext::class)->company()->timezone,
        );
    }

    public function updatedFiltersPreset(mixed $value): void
    {
        if ($value !== 'custom') {
            unset($this->filters['from'], $this->filters['to'], $this->filters['start_date'], $this->filters['end_date']);
        }
    }

    public function applyFilters(): void
    {
        $this->applying = true;
        $this->resetErrorBag();
        $this->filters['per_page'] = TablePageSize::resolve($this->filters['per_page'] ?? 50);
        $this->normalizePeriodState();
        $this->filters['page'] = 1;
    }

    public function resetFilters(): void
    {
        $this->applying = true;
        $this->resetErrorBag();
        $this->selectorSearch = [];
        $definition = app(ReportRegistry::class)->definition($this->reportKey);
        $this->filters = $definition['defaults'];
        $this->filters['per_page'] = TablePageSize::resolve($this->filters['per_page'] ?? 50);
        $this->normalizePeriodState();
    }

    private function normalizePeriodState(): void
    {
        foreach ($this->filters as $key => $value) {
            if ($key !== 'period' && $value !== null && ! is_string($value) && ! is_int($value)) {
                unset($this->filters[$key]);
                $this->addError('filters', __('reports.error'));
            }
        }
        if ($this->getErrorBag()->has('filters')) {
            return;
        }

        if (isset($this->filters['period'])) {
            $periodRaw = $this->filters['period'];
            $company = app(ReportingGuard::class)->company(app(CompanyContext::class)->company());
            $period = null;

            $hasExplicitDates = false;
            if ($periodRaw instanceof ReportPeriod) {
                $period = $periodRaw;
                $hasExplicitDates = true;
            } elseif (is_array($periodRaw)) {
                $hasExplicitDates = isset($periodRaw['start_date'])
                    || isset($periodRaw['from'])
                    || isset($periodRaw['end_date'])
                    || isset($periodRaw['to']);

                try {
                    $validated = ReportFilters::fromArray($company, ['period' => $periodRaw]);
                    $period = $validated->period;
                } catch (InvalidArgumentException|ReportingException|ModelNotFoundException $exception) {
                    $this->addError('filters', __('reports.error'));

                    return;
                }
            } else {
                $this->addError('filters', __('reports.error'));

                return;
            }

            unset($this->filters['period'], $this->filters['start_date'], $this->filters['end_date']);

            if ($hasExplicitDates) {
                $this->filters['preset'] = ReportPeriod::PRESET_CUSTOM;
                $this->filters['from'] = $period->startDate;
                $this->filters['to'] = $period->endDate;
            } else {
                $this->filters['preset'] = $period->preset;
                unset($this->filters['from'], $this->filters['to']);
            }
        }

        if (isset($this->filters['start_date']) || isset($this->filters['end_date'])) {
            $this->filters['from'] ??= $this->filters['start_date'] ?? '';
            $this->filters['to'] ??= $this->filters['end_date'] ?? '';
            unset($this->filters['start_date'], $this->filters['end_date']);
        }
        if ((isset($this->filters['from']) || isset($this->filters['to'])) && empty($this->filters['preset'])) {
            $this->filters['preset'] = ReportPeriod::PRESET_CUSTOM;
        }
        $definition = app(ReportRegistry::class)->definition($this->reportKey);
        if (in_array('period', $definition['filters'], true) && empty($this->filters['preset'])) {
            $this->filters['preset'] = $definition['current'] ? ReportPeriod::PRESET_TODAY : ReportPeriod::PRESET_THIS_MONTH;
        }
        foreach ($definition['defaults'] as $field => $default) {
            if (array_key_exists($field, $this->filters) && $this->filters[$field] === null) {
                $this->filters[$field] = '';
            }
        }
        if ($definition['group'] === 'expenses' && ($this->filters['status'] ?? '') === '') {
            $this->filters['status'] = 'operating';
        }
        if (isset($definition['options']['grouping']) && ($this->filters['grouping'] ?? '') === '') {
            if ($definition['group'] === 'expenses') {
                $this->filters['grouping'] = 'category';
            } elseif ($this->reportKey === 'sales.gross-profit') {
                $this->filters['grouping'] = 'by_invoice';
            }
        }

        $preset = $this->filters['preset'] ?? null;
        if ($preset !== null && $preset !== '' && $preset !== 'custom') {
            unset($this->filters['from'], $this->filters['to'], $this->filters['start_date'], $this->filters['end_date']);
        }
    }

    public function goToPage(int $page): void
    {
        if ($this->filters !== $this->appliedFilters) {
            return;
        }
        try {
            ReportFilters::assertSafePage($page, ReportFilters::positiveInteger($this->filters['per_page'] ?? 50, 'per_page'));
        } catch (ReportingException|InvalidArgumentException) {
            $this->addError('filters', __('reports.error'));

            return;
        }
        $this->filters['page'] = $page;
        $this->paging = true;
    }

    public function render(): View
    {
        $this->normalizePeriodState();
        $registry = app(ReportRegistry::class);
        $guard = app(ReportingGuard::class);
        $company = $guard->company(app(CompanyContext::class)->company());
        $actor = auth()->user();
        $authority = $guard->permissionNames($actor);
        abort_unless($registry->allows($company, $this->reportKey), 403);
        $definition = app(ReportPresentationPolicy::class)->definition($company, $registry->definition($this->reportKey));
        if ($definition['group'] === 'expenses' && ($this->filters['status'] ?? null) === 'landed_cost') {
            $guard->authorize($company, $actor, 'purchasing.cost.view');
        }
        $pending = ! $this->applying && ! $this->paging && $this->filters !== $this->appliedFilters;
        $this->resetValidation(['filters.from', 'filters.to', 'selectorSearch']);
        if (! $pending && ($this->filters['preset'] ?? '') === 'custom') {
            $validator = validator($this->filters, [
                'from' => ['required', 'date_format:Y-m-d'],
                'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ]);
            foreach ($validator->errors()->messages() as $field => $messages) {
                $this->addError('filters.'.$field, __('reports.date_range_error'));
            }
        }
        $result = null;
        $columns = [];
        $totals = [];
        $missing = false;
        $sourceLinks = [];
        foreach ($definition['required'] as $field) {
            if (! isset($this->filters[$field]) || $this->filters[$field] === '') {
                $missing = true;
            }
        }
        if (! $pending && ! $missing && ! $this->getErrorBag()->hasAny(['filters', 'filters.from', 'filters.to'])) {
            try {
                $result = $registry->execute($company, $this->reportKey, $this->filters);
                $sourceLinks = app(ReportSourceNavigation::class)->forRows($company, $this->reportKey, $result);
                $columns = app(ReportPresenter::class)->columns($definition['columns'], $result);
                $totals = app(ReportPresenter::class)->screenTotals($result, (string) $company->base_currency_code);
            } catch (InvalidArgumentException|ReportingException|ModelNotFoundException $exception) {
                $this->addError('filters', __('reports.error'));
            }
        }

        try {
            $options = app(ReportFilterOptions::class)->forReport($company, $definition, $this->filters, $this->selectorSearch);
        } catch (InvalidArgumentException) {
            $this->addError('selectorSearch', __('reports.error'));
            $options = [];
        }
        if ($this->getErrorBag()->any()) {
            $result = null;
        }
        if ($this->applying || $this->paging) {
            if (! $this->getErrorBag()->any()) {
                $this->appliedFilters = $this->filters;
                if ($this->applying) {
                    $this->directoryDates = ReportDateNavigation::resume($definition, $this->appliedFilters, $this->directoryDates, $company->timezone);
                }
            }
            if ($result !== null) {
                $this->dispatch($this->paging ? 'report-page-changed' : 'report-applied');
            } else {
                $this->dispatch('report-needs-input');
            }
        }
        ['title' => $title, 'question' => $question] = ReportScope::heading($this->reportKey, $definition['both_account_types'] ?? true, $result);
        $scope = $result === null ? [] : ReportScope::labels($result, $options);
        $exportUrl = $result === null ? null : route('reports.export', [
            'reportKey' => $this->reportKey, 'filters' => ReportScope::exportFilters($this->appliedFilters, $result),
        ]);
        $receiptsUrl = null;
        if ($result?->reportType === 'sales.summary'
            && (empty($result->filters['customer_id']) || isset($options['customer_id']))
            && $registry->allows($company, 'money.receipts')) {
            $receiptsUrl = route('reports.show', ['reportKey' => 'money.receipts', 'filters' => [
                'preset' => ReportPeriod::PRESET_CUSTOM,
                'from' => $result->filters['period']['start_date'],
                'to' => $result->filters['period']['end_date'],
                'customer_id' => $result->filters['customer_id'],
                'currency_code' => $result->filters['currency_code'],
            ]]);
        }

        // Totals, links and selectors come from separate reads. Never combine
        // projections from before and after a change of authority.
        abort_unless($authority === $guard->readPermissions($company, $actor), 403);

        return view('livewire.pages.reporting.report', compact('result', 'columns', 'totals', 'definition', 'options', 'title', 'question', 'scope', 'pending', 'exportUrl', 'receiptsUrl', 'missing', 'company', 'sourceLinks'));
    }
}
