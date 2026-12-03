<?php

declare(strict_types=1);

namespace WebhookShield;

use Illuminate\Support\ServiceProvider;

class WebhookShieldServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhook-shield.php', 'webhook-shield');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/webhook-shield.php' => config_path('webhook-shield.php'),
        ], 'webhook-shield-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
