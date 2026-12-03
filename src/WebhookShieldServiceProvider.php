<?php

declare(strict_types=1);

namespace WebhookShield;

use Illuminate\Support\ServiceProvider;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\EventQueryContract;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Infrastructure\Database\Repositories\DomainMapper;
use WebhookShield\Infrastructure\Database\Repositories\EloquentDeliveryAttemptRepository;
use WebhookShield\Infrastructure\Database\Repositories\EloquentEventQuery;
use WebhookShield\Infrastructure\Database\Repositories\EloquentReplayOperation;
use WebhookShield\Infrastructure\Database\Repositories\EloquentWebhookRepository;

class WebhookShieldServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhook-shield.php', 'webhook-shield');

        $this->app->singleton(DomainMapper::class);
        $this->app->bind(WebhookRepositoryContract::class, EloquentWebhookRepository::class);
        $this->app->bind(DeliveryAttemptRepositoryContract::class, EloquentDeliveryAttemptRepository::class);
        $this->app->bind(EventQueryContract::class, EloquentEventQuery::class);
        $this->app->bind(ReplayOperationContract::class, EloquentReplayOperation::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/webhook-shield.php' => config_path('webhook-shield.php'),
        ], 'webhook-shield-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
