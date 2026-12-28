<?php

declare(strict_types=1);

namespace WebhookShield;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use WebhookShield\Application\Actions\ReplayWebhookAction;
use WebhookShield\Application\Contracts\BulkWebhookReplayContract;
use WebhookShield\Application\Contracts\DashboardQueryContract;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\EventQueryContract;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\ReplayPayloadAuditContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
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
use WebhookShield\Presentation\Console\Contracts\SignalRegistrarContract;
use WebhookShield\Presentation\Console\NativeSignalRegistrar;
use WebhookShield\Presentation\Console\PruneCommand;
use WebhookShield\Presentation\Console\RelayUndispatchedWebhooksCommand;
use WebhookShield\Presentation\Console\ReplayCommand;
use WebhookShield\Presentation\Console\StatsCommand;

class WebhookShieldServiceProvider extends ServiceProvider
{
    /**
     * Longer than the minute between scheduled starts, so the next consumer is
     * already running when this one stops, even if the scheduler starts it late.
     */
    private const int SCHEDULED_CONSUMER_SECONDS = 90;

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
        $this->app->bind(DurableWebhookDispatcherContract::class, DurableWebhookDispatcher::class);
        $this->app->bind(IngestBufferContract::class, RedisStreamIngestBuffer::class);
        $this->app->bind(WebhookStreamDrainerContract::class, RedisStreamDrainer::class);
        $this->app->bind(SignalRegistrarContract::class, NativeSignalRegistrar::class);
        $this->app->bind(BulkWebhookReplayContract::class, ReplayWebhookAction::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/webhook-shield.php' => config_path('webhook-shield.php'),
        ], 'webhook-shield-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'webhook-shield-migrations');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ($this->shouldEnableDashboard()) {
            $this->bootDashboard();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                ReplayCommand::class,
                PruneCommand::class,
                StatsCommand::class,
                ConsumeWebhookStreamCommand::class,
                RelayUndispatchedWebhooksCommand::class,
            ]);

            $this->registerSchedules();
        }
    }

    private function bootDashboard(): void
    {
        $this->publishes([
            __DIR__.'/../dist' => public_path('vendor/webhook-shield'),
        ], 'webhook-shield-assets');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'webhook-shield');

        if (! Gate::has('viewWebhookShield')) {
            Gate::define('viewWebhookShield', function ($user = null) {
                return app()->environment('local');
            });
        }
    }

    private function shouldEnableDashboard(): bool
    {
        return (bool) config('webhook-shield.dashboard.enabled', true)
            && class_exists(Inertia::class);
    }

    private function registerSchedules(): void
    {
        $this->app->booted(function (): void {
            /** @var Schedule $schedule */
            $schedule = $this->app->make(Schedule::class);

            // 1. Redis Stream buffer safety-net sweep
            if ($this->shouldRegisterSafetyNetSchedule()) {
                $schedule->command(ConsumeWebhookStreamCommand::class, ['--once'])
                    ->name('webhook-shield:buffer-safety-net')
                    ->everyMinute()
                    ->withoutOverlapping(expiresAt: 5)
                    ->runInBackground();
            }

            // 2. Continuous Redis Stream consumer. Overlap is intended: the consumer group gives
            // each webhook to one consumer, and a lock left by a crash would delay the next start.
            if ($this->shouldScheduleContinuousConsumer()) {
                $schedule->command(ConsumeWebhookStreamCommand::class, ['--max-time' => self::SCHEDULED_CONSUMER_SECONDS])
                    ->name('webhook-shield:consumer')
                    ->everyMinute()
                    ->runInBackground();
            }

            // 3. Database outbox relay for undispatched events (e.g., after a Redis outage)
            if ((bool) config('webhook-shield.relay.enabled', true)) {
                $grace = max(5, (int) config('webhook-shield.relay.grace_seconds', 15));

                $schedule->command(RelayUndispatchedWebhooksCommand::class, ['--grace' => $grace])
                    ->name('webhook-shield:outbox-relay')
                    ->everyMinute()
                    ->withoutOverlapping(expiresAt: 5)
                    ->runInBackground();
            }
        });
    }

    private function shouldRegisterSafetyNetSchedule(): bool
    {
        return config('webhook-shield.buffer.driver') === 'redis'
            && config('webhook-shield.buffer.consumer', 'queue') === 'queue'
            && (bool) config('webhook-shield.buffer.schedule_fallback', true);
    }

    private function shouldScheduleContinuousConsumer(): bool
    {
        return config('webhook-shield.buffer.driver') === 'redis'
            && config('webhook-shield.buffer.consumer') === 'daemon'
            && (bool) config('webhook-shield.buffer.schedule_fallback', true);
    }
}
