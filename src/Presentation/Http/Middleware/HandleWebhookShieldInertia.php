<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class HandleWebhookShieldInertia
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::setRootView('webhook-shield::app');

        // Prevent the host app's public/hot file from hijacking package assets
        Vite::useHotFile(public_path('vendor/webhook-shield/hot'));

        return $next($request);
    }
}
