<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use WebhookShield\Presentation\Http\Controllers\WebhookDashboardController;
use WebhookShield\Presentation\Http\Controllers\WebhookIngestionController;
use WebhookShield\Presentation\Http\Middleware\HandleWebhookShieldInertia;

Route::post('/webhook-shield/ingest/{source}', WebhookIngestionController::class)
    ->name('webhook-shield.ingest');

Route::middleware((array) config('webhook-shield.dashboard.middleware', ['web', 'auth']))
    ->group(function (): void {
        $path = trim((string) config('webhook-shield.dashboard.path', 'webhook-shield'), '/');

        if (! (bool) config('webhook-shield.dashboard.enabled', true)) {
            return;
        }

        Route::middleware(['can:viewWebhookShield', HandleWebhookShieldInertia::class])->group(function () use ($path): void {
            Route::get('/'.$path, [WebhookDashboardController::class, 'overview']);
            Route::get('/'.$path.'/events', [WebhookDashboardController::class, 'events']);
            Route::get('/'.$path.'/events/{event}', [WebhookDashboardController::class, 'event']);
            Route::post('/'.$path.'/events/{id}/replay', [WebhookDashboardController::class, 'replay']);
            Route::post('/'.$path.'/events/replay-bulk', [WebhookDashboardController::class, 'replayMany']);
            Route::delete('/'.$path.'/events', [WebhookDashboardController::class, 'purge']);
        });
    });
