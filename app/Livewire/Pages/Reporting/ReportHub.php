<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Reporting;

use App\Application\Reporting\Presentation\ReportRegistry;
use App\Application\Reporting\Presentation\ReportScope;
use App\Application\Reporting\Security\ReportingGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
final class ReportHub extends Component
{
    private const COMMON = [
        'sales.summary', 'money.receipts', 'customers.balances', 'vendors.balances', 'profit',
        'inventory.low-stock', 'money.balances', 'expenses.summary', 'purchases.summary', 'customers.statement',
    ];

    public function render(): View
    {
        $company = app(ReportingGuard::class)->company(app(CompanyContext::class)->company());
        $registry = app(ReportRegistry::class);
        $directory = [];
        $visible = $registry->visible($company);
        $both = isset($visible['money.cash'], $visible['money.bank']);
        foreach ($visible as $key => $definition) {
            $directory[$key] = ['group' => $definition['group']] + ReportScope::heading($key, $both);
        }
        $groups = array_count_values(array_column($directory, 'group'));
        $keys = array_keys($directory);
        $common = array_slice(array_unique([...array_intersect(self::COMMON, $keys), ...$keys]), 0, 6);
        $first = array_flip($common);
        $order = array_flip(array_keys($groups));
        uksort($directory, static fn (string $a, string $b): int => ($first[$a] ?? 6 + $order[$directory[$a]['group']]) <=> ($first[$b] ?? 6 + $order[$directory[$b]['group']]));

        return view('livewire.pages.reporting.hub', compact('groups', 'directory', 'common'));
    }
}
