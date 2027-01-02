<?php

declare(strict_types=1);

use App\Application\AI\Media\PruneAssistantMedia;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Schedule;

Application::starting(static function (Application $artisan): void {
    $artisan->resolve(PruneAssistantMedia::class);
});

Schedule::command('assistant:prune-media')->everyMinute();
