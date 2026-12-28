<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\WebhookHandlerContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\Policies\ExceptionClassifier;
use WebhookShield\Application\Policies\RateLimitPolicy;
use WebhookShield\Application\Policies\RetryPolicy;
use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\Events\WebhookAttemptFailed;
use WebhookShield\Domain\Events\WebhookDeadLettered;
use WebhookShield\Domain\Events\WebhookDelivered;
use WebhookShield\Domain\Exceptions\NonRetryableWebhookException;
use WebhookShield\Domain\UtcClock;
use WebhookShield\Infrastructure\Cache\CacheKey;

final class ProcessWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $eventId,
        public readonly string $source
    ) {}

    public function handle(
        WebhookRepositoryContract $events,
        DeliveryAttemptRepositoryContract $attempts,
        ExceptionClassifier $classifier,
    ): void {
        $lock = Cache::lock(CacheKey::Processing->forId($this->eventId), $this->lockSeconds());

        if (! $lock->get()) {
            $this->release(max(1, (int) config('webhook-shield.concurrency_release_seconds', 5)));

            return;
        }

        try {
            $this->process($events, $attempts, $classifier);
        } finally {
            $lock->release();
        }
    }

    private function process(
        WebhookRepositoryContract $events,
        DeliveryAttemptRepositoryContract $attempts,
        ExceptionClassifier $classifier,
    ): void {
        if (! $this->applyRateLimit($this->source)) {
            return;
        }

        $event = $events->claimForProcessing($this->eventId);
        if (! $event instanceof WebhookEvent) {
            return;
        }

        $attempt = $this->newAttempt($event, EventStatus::Processing);
        $startedAt = microtime(true);

        try {
            $handler = $this->resolveHandler($event);
            $handler->handle($event);
            $this->markDelivered($event, $attempts, $attempt, $startedAt, $events);
        } catch (Throwable $exception) {
            $this->markFailed(
                $event,
                $attempts,
                $attempt,
                $startedAt,
                $events,
                $classifier,
                $exception,
            );
        }
    }

    public function tries(): int
    {
        return max(1, (int) config("webhook-shield.sources.{$this->source}.max_attempts", 5));
    }

    /**
     * Seconds the processing lock survives if the worker dies before releasing it.
     *
     * By default this matches the queue connection's retry_after, the point at which
     * the queue itself treats the job as lost and hands it to another worker.
     */
    public function lockSeconds(): int
    {
        $configured = config('webhook-shield.processing_lock_seconds');

        if (! is_numeric($configured)) {
            $connection = $this->job?->getConnectionName() ?? $this->connection ?? config('queue.default');
            $configured = config("queue.connections.{$connection}.retry_after");
        }

        return is_numeric($configured) ? max(1, (int) $configured) : 90;
    }

    private function applyRateLimit(string $source): bool
    {
        $expression = (string) config("webhook-shield.sources.{$source}.rate_limit", '120/minute');
        $policy = RateLimitPolicy::parse($expression);
        $key = CacheKey::ProcessingRate->forSource($source);

        $executed = RateLimiter::attempt(
            $key,
            $policy->limit,
            static fn (): true => true,
            $policy->decaySeconds,
        );

        if (! $executed) {
            $this->release(RateLimiter::availableIn($key));

            return false;
        }

        return true;
    }

    private function resolveHandler(WebhookEvent $event): WebhookHandlerContract
    {
        $handler = config('webhook-shield.sources.'.$event->source.'.handler');
        if (! is_string($handler) || $handler === '' || ! is_a($handler, WebhookHandlerContract::class, true)) {
            throw new NonRetryableWebhookException('No webhook handler is configured for source ['.$event->source.'].');
        }

        return app($handler);
    }

    private function newAttempt(WebhookEvent $event, EventStatus $status): DeliveryAttempt
    {
        return new DeliveryAttempt(
            id: (string) Str::uuid7(),
            webhookEventId: $event->id,
            attemptNumber: $event->attempts,
            status: $status,
            startedAt: new \DateTimeImmutable,
            completedAt: null,
            durationMs: null,
            exceptionClass: null,
            errorMessage: null,
            responseMetadata: null,
        );
    }

    private function markDelivered(
        WebhookEvent $event,
        DeliveryAttemptRepositoryContract $attempts,
        DeliveryAttempt $attempt,
        float $startedAt,
        WebhookRepositoryContract $events,
    ): void {
        $completedAt = UtcClock::now();
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $event->markDelivered($completedAt);

        $deliveredAttempt = new DeliveryAttempt(
            id: $attempt->id,
            webhookEventId: $attempt->webhookEventId,
            attemptNumber: $attempt->attemptNumber,
            status: EventStatus::Delivered,
            startedAt: $attempt->startedAt,
            completedAt: $completedAt,
            durationMs: $durationMs,
            exceptionClass: null,
            errorMessage: null,
            responseMetadata: null,
        );

        DB::transaction(static function () use ($events, $event, $attempts, $deliveredAttempt): void {
            $events->save($event);
            $attempts->save($deliveredAttempt);
        });

        Event::dispatch(new WebhookDelivered($event));
    }

    private function markFailed(
        WebhookEvent $event,
        DeliveryAttemptRepositoryContract $attempts,
        DeliveryAttempt $attempt,
        float $startedAt,
        WebhookRepositoryContract $events,
        ExceptionClassifier $classifier,
        Throwable $exception,
    ): void {
        $retryable = $classifier->retryable($exception);
        $maximum = (int) config('webhook-shield.sources.'.$event->source.'.max_attempts', 5);
        $exhausted = $event->attempts >= max(1, $maximum);
        $error = $exception->getMessage();

        if ($retryable && ! $exhausted) {
            $policy = RetryPolicy::fromConfig(
                config('webhook-shield.backoff_seconds', [5, 30, 120, 600, 1800]),
                config('webhook-shield.backoff_jitter', 0.2),
            );

            $delay = $policy->delayForAttempt($event->attempts);
            $event->markFailed($error, new \DateTimeImmutable('+'.$delay.' seconds'));
            $domainEvent = new WebhookAttemptFailed($event, $error);
        } else {
            $event->markDeadLettered($error);
            $domainEvent = new WebhookDeadLettered($event);
        }

        DB::transaction(function () use ($event, $attempts, $attempt, $startedAt, $exception, $error, $events): void {
            $events->save($event);
            $attempts->save(new DeliveryAttempt(
                id: $attempt->id,
                webhookEventId: $attempt->webhookEventId,
                attemptNumber: $attempt->attemptNumber,
                status: $event->status->isDeadLettered() ? EventStatus::DeadLettered : EventStatus::Failed,
                startedAt: $attempt->startedAt,
                completedAt: new \DateTimeImmutable,
                durationMs: (int) round((microtime(true) - $startedAt) * 1000),
                exceptionClass: $exception::class,
                errorMessage: $error,
                responseMetadata: null,
            ));
        });

        Event::dispatch($domainEvent);
    }
}
