<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Diagnostics\PlatformBugReportService;
use App\Http\Middleware\EnsurePlatformAccess;
use App\Models\BugReport;
use App\Support\Diagnostics\BugReportList;
use App\Support\TablePageSize;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PlatformBugReportController extends Controller
{
    public function index(Request $request, PlatformBugReportService $service): View|RedirectResponse
    {
        $validated = $request->validate(BugReportList::filterRules());
        $reports = $service->list($validated, TablePageSize::fromRequest());

        if ($reports->currentPage() > $reports->lastPage()) {
            // A status change can remove the last match on the current page.
            return redirect()->route('platform.bug-reports.index', $validated + [
                'page' => $reports->lastPage() > 1 ? $reports->lastPage() : null,
                'per_page' => $reports->perPage() !== TablePageSize::DEFAULT ? $reports->perPage() : null,
            ]);
        }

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

        $context = BugReportList::context($request);
        $query = $context['list'] ?? [];
        $anchor = isset($query['layout']) ? '#report-'.$query['layout'].'-'.rawurlencode($publicRef) : '';
        unset($query['layout']);

        return view('platform.bug-reports.show', $details + [
            'statuses' => BugReport::STATUSES,
            'triageUnsaved' => $unsaved,
            'revision' => $service->revision($details['report'], (int) $request->user()->id),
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
            'revision',
        ]));

        return redirect()
            ->route('platform.bug-reports.show', ['publicRef' => $publicRef] + BugReportList::context($request))
            ->with('platform_success', __('diagnostics.triage_updated'));
    }
}
