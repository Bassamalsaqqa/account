<?php

declare(strict_types=1);

namespace App\Support\Diagnostics;

use Illuminate\Http\Request;

final class ReporterContext
{
    public const string HEADER = 'X-Reporter-Context';

    /** Bind the rendered page to the web session and middleware-resolved identities, including null company. */
    public static function proof(Request $request): string
    {
        return hash_hmac('sha256', json_encode([
            'problem-reporter-v1',
            $request->session()->token(),
            RequestId::actorSnapshot($request),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
