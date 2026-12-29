<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Diagnostics\PlatformBugReportService;
use App\Http\Middleware\EnsurePlatformAccess;
use App\Models\BugReport;
use App\Support\TablePageSize;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PlatformBugReportController extends Controller
{
    /** @return array<string, list<string>> */
    private function filterRules(): array
    {
        return [
            'status' => ['nullable', 'in:'.implode(',', BugReport::STATUSES)],
            'category' => ['nullable', 'in:'.implode(',', BugReport::CATEGORIES)],
            'release' => ['nullable', 'string', 'max:64'],
            'company' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function index(Request $request, PlatformBugReportService $service): View
    {
        $validated = $request->validate($this->filterRules());
        $reports = $service->list($validated, TablePageSize::fromRequest());

        return view('platform.bug-reports.index', [
            'reports' => $reports,
            'filters' => $validated,
            'listQuery' => array_filter($validated + [
                'page' => $reports->currentPage() > 1 ? $reports->currentPage() : null,
                'per_page' => $reports->perPage() !== TablePageSize::DEFAULT ? $reports->perPage() : null,
            ], static fn ($value) => $value !== null && $value !== ''),
            'statuses' => BugReport::STATUSES,
            'categories' => BugReport::CATEGORIES,
        ]);
    }

    public function show(Request $request, string $publicRef, PlatformBugReportService $service): View
    {
        $details = $service->viewDetail($publicRef, (int) $request->user()->id);
        $session = $request->session();
        $unsaved = $request->isMethod('GET') && ! $session->has('url.intended')
            && $session->get(EnsurePlatformAccess::UNSAVED_TRIAGE) === [
                'actor' => $request->user()->getAuthIdentifier(), 'ref' => $publicRef,
            ];
        if ($unsaved) {
            $session->forget(EnsurePlatformAccess::UNSAVED_TRIAGE);
        }

        $context = $this->listContext($request);
        $query = $context['list'] ?? [];
        $anchor = isset($query['layout']) ? '#report-'.$query['layout'].'-'.rawurlencode($publicRef) : '';
        unset($query['layout']);

        return view('platform.bug-reports.show', $details + [
            'statuses' => BugReport::STATUSES,
            'triageUnsaved' => $unsaved,
            'listUrl' => route('platform.bug-reports.index', $query).$anchor,
            'listContext' => $context,
        ]);
    }

    public function brief(Request $request, string $publicRef, PlatformBugReportService $service): Response
    {
        $brief = $service->exportBrief($publicRef, (int) $request->user()->id, 'web');
        $safeFilename = 'brief-'.preg_replace('/[^A-Za-z0-9_-]/', '', $publicRef).'.txt';

        return response($brief, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$safeFilename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function triage(Request $request, string $publicRef, PlatformBugReportService $service): RedirectResponse
    {
        $service->updateTriage($publicRef, $request->only([
            'status',
            'duplicate_of_ref',
            'triage_note',
            'fixed_release_sha',
            'resolution_evidence',
            'verified',
        ]));

        return redirect()
            ->route('platform.bug-reports.show', ['publicRef' => $publicRef] + $this->listContext($request))
            ->with('platform_success', __('diagnostics.triage_updated'));
    }

    /**
     * Keep navigation separate from the triage fields. Never forward a caller-supplied URL.
     *
     * @return array{list?: array<string, mixed>}
     */
    private function listContext(Request $request): array
    {
        $list = $request->query('list');
        if (! is_array($list)) {
            return [];
        }

        $validator = validator($list, $this->filterRules() + [
            'page' => ['integer', 'min:1', 'max:2147483647'],
            'per_page' => ['integer', 'in:'.implode(',', TablePageSize::OPTIONS)],
            'layout' => ['required', 'in:table,card'],
        ]);

        return $validator->fails() ? [] : ['list' => $validator->validated()];
    }
}
