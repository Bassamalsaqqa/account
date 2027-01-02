<?php

declare(strict_types=1);

use App\Application\AI\Messaging\EnrollmentController;
use App\Application\AI\Messaging\WebhookController;
use Illuminate\Support\Facades\Route;

// Loaded standalone. No session or CSRF exemption is shared with the authenticated account routes.
Route::get('webhooks/assistant/whatsapp', [WebhookController::class, 'verify'])->middleware('throttle:30,1')->name('assistant.messaging.verify');
Route::post('webhooks/assistant/whatsapp', [WebhookController::class, 'receive'])->name('assistant.messaging.receive');

Route::middleware(['web', 'auth', 'company.ensure', 'throttle:30,1'])
    ->prefix('assistant/whatsapp')->name('assistant.messaging.')->group(function () {
        Route::get('/', [EnrollmentController::class, 'index'])->name('index');
        Route::post('start', [EnrollmentController::class, 'start'])->middleware('throttle:5,1,wa-start')->name('start');
        Route::post('confirm', [EnrollmentController::class, 'confirm'])->middleware('throttle:10,1,wa-proof')->name('confirm');
        Route::post('disconnect', [EnrollmentController::class, 'withdraw'])->name('disconnect');
        Route::post('alerts/stop', [EnrollmentController::class, 'withdraw'])->name('alerts.stop');
        Route::get('review/{delivery}', [EnrollmentController::class, 'review'])->where('delivery', '[a-f0-9]{64}')->name('review');
    });
