<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\AI\Operations\AssistantCommands;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Operations\AssistantWire;
use App\Application\AI\Profiles\ProfileCommands;
use App\Application\AI\Workflows\CashWorkflows;
use App\Http\Middleware\AssistantBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AssistantController
{
    public function __invoke(Request $request, AssistantCommands $commands): JsonResponse
    {
        $identity = AssistantIdentity::http($request);
        $action = (string) $request->route('assistantAction');
        $data = $action === 'media/transfer' ? [] : AssistantWire::parse($action, AssistantBoundary::message($request));

        if (str_starts_with($action, 'workflows/')) {
            return response()->json(app(CashWorkflows::class)->handle($identity, substr($action, 10), $data));
        }
        if (str_starts_with($action, 'profiles/')) {
            return response()->json(app(ProfileCommands::class)->handle($identity, substr($action, 9), $data, $request));
        }

        return response()->json($commands->handle($identity, $action, $data, $request));
    }
}
