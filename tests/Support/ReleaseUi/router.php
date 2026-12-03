<?php

declare(strict_types=1);

// Test-only run-specific readiness proof; never installed in the public root.
if (($_SERVER['REQUEST_URI'] ?? '') === '/__release-ui-ready') {
    header('Content-Type: text/plain');
    header('Cache-Control: no-store');
    echo getenv('RELEASE_UI_READINESS_TOKEN');

    return;
}

return require dirname(__DIR__, 3).'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
