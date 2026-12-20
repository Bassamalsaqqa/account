<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Reporting;

use App\Application\Reporting\DTO\ReportPeriod;
use App\Application\Reporting\Presentation\DashboardReports;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
final class Dashboard extends Component
{
    private const array QUICK_PERIODS = [
        ReportPeriod::PRESET_TODAY,
        ReportPeriod::PRESET_THIS_WEEK,
        ReportPeriod::PRESET_THIS_MONTH,
        ReportPeriod::PRESET_LAST_MONTH,
    ];

    #[Url]
    public string $preset = ReportPeriod::PRESET_THIS_MONTH;

    // Keep custom URLs independent of the draft and include both endpoints on a one-sided edit.
    #[Url(as: 'from')]
    public ?string $appliedFrom = null;

    #[Url(as: 'to')]
    public ?string $appliedTo = null;

    public ?string $from = null;

    public ?string $to = null;

    public bool $editingDates = false;

    public function mount(): void
    {
        if ($this->preset === ReportPeriod::PRESET_CUSTOM) {
            $this->from = $this->appliedFrom;
            $this->to = $this->appliedTo;
        } elseif (in_array($this->preset, ReportPeriod::ALLOWED_PRESETS, true)) {
            $this->syncPeriodDates();
        }
    }

    private function syncPeriodDates(): void
    {
        $company = app(CompanyContext::class)->company();
        $period = $this->preset === ReportPeriod::PRESET_THIS_MONTH
            ? ReportPeriod::monthToDateComparison($company)['current']
            : ReportPeriod::fromPreset($this->preset, $company);
        $this->appliedFrom = null;
        $this->appliedTo = null;
        $this->from = $period->startDate;
        $this->to = $period->endDate;
    }

    public function choosePeriod(string $preset): void
    {
        if (! in_array($preset, self::QUICK_PERIODS, true)) {
            return;
        }

        $this->preset = $preset;
        $this->syncPeriodDates();
        $this->editingDates = false;
        $this->resetErrorBag();
    }

    public function applyPeriod(): void
    {
        $this->preset = ReportPeriod::PRESET_CUSTOM;
        $this->appliedFrom = $this->from;
        $this->appliedTo = $this->to;
        $this->editingDates = false;
        $this->resetErrorBag();
    }

    #[Renderless]
    public function openAssistant(): void
    {
        $this->dispatch('ai:open-assistant');
    }

    public function render(): View
    {
        $data = null;
        try {
            $company = app(CompanyContext::class)->company();
            $data = app(DashboardReports::class)->readHome($company, $this->preset, $this->appliedFrom, $this->appliedTo);
        } catch (InvalidArgumentException) {
            if ($this->preset === ReportPeriod::PRESET_CUSTOM) {
                $this->editingDates = true;
                $dates = validator(['from' => $this->appliedFrom, 'to' => $this->appliedTo], [
                    'from' => ['required', 'date_format:Y-m-d'],
                    'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
                ]);
                foreach ($dates->errors()->keys() as $field) {
                    $this->addError($field, __('reports.date_range_error'));
                }
            }
            if (! $this->getErrorBag()->hasAny(['from', 'to'])) {
                $this->addError('preset', __('reports.error'));
            }
        }

        return view('livewire.pages.reporting.dashboard', ['data' => $data, 'quickPeriods' => self::QUICK_PERIODS]);
    }
}
