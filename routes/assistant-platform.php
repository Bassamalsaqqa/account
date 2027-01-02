<?php

declare(strict_types=1);

use App\Application\AI\Platform\AssistantPlatformController;
use Illuminate\Support\Facades\Route;

Route::middleware('platform:assistant.manage')->group(function () {
    Route::get('/assistant', [AssistantPlatformController::class, 'index'])->name('assistant.index');
    Route::post('/assistant', [AssistantPlatformController::class, 'update'])->name('assistant.update');
});
