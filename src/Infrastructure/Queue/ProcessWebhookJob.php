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
use WebhookShield\Infrastructure\Cache\CacheKey;

final class ProcessWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly string $eventId) {}

    public function handle(
        WebhookRepositoryContract $events,
        DeliveryAttemptRepositoryContract $attempts,
        ExceptionClassifier $classifier,
    ): void {
        $event = $events->find($this->eventId);
        if (! $event instanceof WebhookEvent) {
            return;
        }

        if (! $event->status->isProcessingEligible()) {
            return;
        }

        if (! $this->applyRateLimit($event)) {
            return;
        }

        $lock = Cache::lock(CacheKey::Processing->forId($event->id), 30);
        if (! $lock->get()) {
            $releaseSeconds = max(1, (int) config('webhook-shield.concurrency_release_seconds', 5));
            $this->release($releaseSeconds);

            return;
        }

        try {
            if ($event->status->needsProcessingStart()) {
                $event->startProcessing();
                $events->save($event);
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
        } finally {
            $lock->release();
        }
    }

    private function applyRateLimit(WebhookEvent $event): bool
    {
        $expression = (string) config('webhook-shield.sources.'.$event->source.'.rate_limit', '120/minute');
        $policy = RateLimitPolicy::parse($expression);
        $key = CacheKey::ProcessingRate->forSource($event->source);

        if (RateLimiter::tooManyAttempts($key, $policy->limit)) {
            $this->release(RateLimiter::availableIn($key));

            return false;
        }

        RateLimiter::hit($key, $policy->decaySeconds);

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
        $event->markDelivered();

        DB::transaction(function () use ($event, $attempts, $attempt, $startedAt, $events): void {
            $events->save($event);
            $attempts->save(new DeliveryAttempt(
                id: $attempt->id,
                webhookEventId: $attempt->webhookEventId,
                attemptNumber: $attempt->attemptNumber,
                status: EventStatus::Delivered,
                startedAt: $attempt->startedAt,
                completedAt: new \DateTimeImmutable,
                durationMs: (int) round((microtime(true) - $startedAt) * 1000),
                exceptionClass: null,
                errorMessage: null,
                responseMetadata: null,
            ));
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
            $policy = RetryPolicy::fromConfig(config('webhook-shield.backoff_seconds', [10, 60, 300, 1800, 7200]));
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
