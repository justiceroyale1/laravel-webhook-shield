<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use WebhookShield\Presentation\Http\Controllers\WebhookDashboardController;
use WebhookShield\Presentation\Http\Controllers\WebhookIngestionController;
use WebhookShield\Presentation\Http\Middleware\HandleWebhookShieldInertia;

Route::post('/webhook-shield/ingest/{source}', WebhookIngestionController::class)
    ->name('webhook-shield.ingest');

if ((bool) config('webhook-shield.dashboard.enabled', true) && class_exists(Inertia::class)) {
    $path = trim((string) config('webhook-shield.dashboard.path', 'webhook-shield'), '/');

    Route::prefix($path)
        ->middleware(array_merge(
            (array) config('webhook-shield.dashboard.middleware', ['web', 'auth']),
            ['can:viewWebhookShield', HandleWebhookShieldInertia::class]
        ))
        ->name('webhook-shield.dashboard.')
        ->group(function (): void {
            Route::get('/', [WebhookDashboardController::class, 'overview'])->name('overview');
            Route::get('/events', [WebhookDashboardController::class, 'events'])->name('events');
            Route::get('/events/{event}', [WebhookDashboardController::class, 'event'])->name('events.show');
            Route::post('/events/{id}/replay', [WebhookDashboardController::class, 'replay'])->name('events.replay');
            Route::post('/events/replay-bulk', [WebhookDashboardController::class, 'replayMany'])->name('events.replay-bulk');
            Route::delete('/events', [WebhookDashboardController::class, 'purge'])->name('events.purge');
        });
}
