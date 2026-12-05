<?php

declare(strict_types=1);

namespace WebhookShield;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use WebhookShield\Application\Contracts\AtomicIngestionLockContract;
use WebhookShield\Application\Contracts\DashboardQueryContract;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\EventQueryContract;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\ReplayPayloadAuditContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
use WebhookShield\Infrastructure\Cache\AtomicIngestionLock;
use WebhookShield\Infrastructure\Database\Repositories\DomainMapper;
use WebhookShield\Infrastructure\Database\Repositories\EloquentDashboardQuery;
use WebhookShield\Infrastructure\Database\Repositories\EloquentDeliveryAttemptRepository;
use WebhookShield\Infrastructure\Database\Repositories\EloquentEventQuery;
use WebhookShield\Infrastructure\Database\Repositories\EloquentReplayOperation;
use WebhookShield\Infrastructure\Database\Repositories\EloquentReplayPayloadAudit;
use WebhookShield\Infrastructure\Database\Repositories\EloquentWebhookRepository;
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;
use WebhookShield\Infrastructure\Queue\DurableWebhookDispatcher;
use WebhookShield\Presentation\Console\ConsumeWebhookStreamCommand;
use WebhookShield\Presentation\Console\PruneCommand;
use WebhookShield\Presentation\Console\ReplayCommand;
use WebhookShield\Presentation\Console\StatsCommand;

class WebhookShieldServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhook-shield.php', 'webhook-shield');

        $this->app->singleton(DomainMapper::class);
        $this->app->bind(WebhookRepositoryContract::class, EloquentWebhookRepository::class);
        $this->app->bind(DeliveryAttemptRepositoryContract::class, EloquentDeliveryAttemptRepository::class);
        $this->app->bind(EventQueryContract::class, EloquentEventQuery::class);
        $this->app->bind(DashboardQueryContract::class, EloquentDashboardQuery::class);
        $this->app->bind(ReplayOperationContract::class, EloquentReplayOperation::class);
        $this->app->bind(ReplayPayloadAuditContract::class, EloquentReplayPayloadAudit::class);
        $this->app->bind(IdempotencyKeyExtractorContract::class, SourceIdempotencyKeyExtractor::class);
        $this->app->bind(AtomicIngestionLockContract::class, function (): AtomicIngestionLock {
            $ttl = (int) config('webhook-shield.lock_ttl_seconds', 10);

            return new AtomicIngestionLock(max(1, $ttl));
        });
        $this->app->bind(DurableWebhookDispatcherContract::class, DurableWebhookDispatcher::class);
        $this->app->bind(IngestBufferContract::class, RedisStreamIngestBuffer::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/webhook-shield.php' => config_path('webhook-shield.php'),
        ], 'webhook-shield-config');

        $this->publishes([
            __DIR__.'/../dist' => public_path('vendor/webhook-shield'),
        ], 'webhook-shield-assets');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'webhook-shield-migrations');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'webhook-shield');
        $this->callAfterResolving('view', function ($view): void {
            $view->addLocation(__DIR__.'/../resources/views');
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                ReplayCommand::class,
                PruneCommand::class,
                StatsCommand::class,
                ConsumeWebhookStreamCommand::class,
            ]);

            $this->registerBufferSafetyNetSchedule();
        }

        if (! Gate::has('viewWebhookShield')) {
            Gate::define('viewWebhookShield', function ($user = null) {
                return app()->environment('local');
            });
        }
    }

    /**
     * Registers a 1-minute safety-net sweep when using the Redis buffer
     * in 'queue' consumer mode, ensuring any orphaned stream entries are
     * drained even if a queue worker crashed mid-batch.
     */
    private function registerBufferSafetyNetSchedule(): void
    {
        $this->app->booted(function (): void {
            if (! $this->shouldRegisterSafetyNetSchedule()) {
                return;
            }

            /** @var Schedule $schedule */
            $schedule = $this->app->make(Schedule::class);

            $schedule->command(ConsumeWebhookStreamCommand::class, ['--once'])
                ->name('webhook-shield:buffer-safety-net')
                ->everyMinute()
                ->withoutOverlapping(expiresAt: 5)
                ->runInBackground();
        });
    }

    private function shouldRegisterSafetyNetSchedule(): bool
    {
        return config('webhook-shield.buffer.driver') === 'redis'
            && config('webhook-shield.buffer.consumer', 'queue') === 'queue'
            && (bool) config('webhook-shield.buffer.schedule_fallback', true);
    }
}
