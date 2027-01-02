<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Assistant\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AssistantWorkspaceController
{
    public function __invoke(Request $request): Response
    {
        $workspace = WorkspaceContext::forRequest($request, full: true);
        abort_if($workspace === null, 404);

        return response()->view('layouts.app', [
            'title' => __('assistant_workspace.title'),
            'assistantWorkspace' => $workspace,
        ])->header('Cache-Control', 'private, no-store');
    }
}
