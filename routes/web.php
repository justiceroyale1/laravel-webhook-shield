<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;
use WebhookShield\Presentation\Http\Controllers\WebhookIngestionController;

Route::post('/webhook-shield/ingest/{source}', WebhookIngestionController::class)
    ->withoutMiddleware(ValidateCsrfToken::class);
