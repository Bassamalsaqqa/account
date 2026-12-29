<?php

declare(strict_types=1);

use App\Application\AI\Messaging\EnrollmentController;
use App\Application\AI\Messaging\MessagingWorker;
use App\Application\AI\Messaging\WebhookController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;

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

// The regular scheduler can drain the offline adapter without a long-running worker.
if (app()->runningInConsole() && app()->environment('local', 'testing')) {
    Schedule::call(MessagingWorker::class)->name('assistant-messaging:drain')->everyMinute()->withoutOverlapping(3)
        ->when(fn () => config('assistant_messaging.enabled') === true);
}
