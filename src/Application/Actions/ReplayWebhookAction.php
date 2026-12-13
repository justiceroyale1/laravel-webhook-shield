<?php

declare(strict_types=1);

namespace WebhookShield\Application\Actions;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use WebhookShield\Application\Contracts\BulkWebhookReplayContract;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\ReplayPayloadAuditContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\Policies\RateLimitPolicy;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Infrastructure\Cache\CacheKey;

final readonly class ReplayWebhookAction implements BulkWebhookReplayContract
{
    public function __construct(
        private ReplayOperationContract $operation,
        private DurableWebhookDispatcherContract $dispatcher,
        private WebhookRepositoryContract $events,
        private ReplayPayloadAuditContract $payloadAudit,
    ) {}

    public function replay(string $webhookEventId, ?Payload $editedPayload = null): WebhookEvent
    {
        $lock = Cache::lock(CacheKey::Replay->forId($webhookEventId), 30);
        if (! $lock->get()) {
            throw new InvalidArgumentException('The webhook event is already being replayed.');
        }

        try {
            $event = $this->events->find($webhookEventId);
            if ($event === null) {
                throw new InvalidArgumentException('The webhook event was not found.');
            }

            if (! $event->status->isReplayEligible()) {
                throw new InvalidArgumentException('The webhook event is not eligible for replay.');
            }

            $originalPayload = $event->originalPayload ?? $event->payload;
            $replayed = $this->operation->replay($event, $editedPayload);

            if ($editedPayload !== null) {
                $editedBy = Auth::id();
                $this->payloadAudit->record(
                    $replayed->id,
                    $originalPayload,
                    $editedPayload,
                    $editedBy === null ? null : (string) $editedBy,
                );
            }
            $this->dispatcher->dispatch($replayed->id, $replayed->source);

            return $replayed;
        } finally {
            $lock->release();
        }
    }

    /** @param list<string> $webhookEventIds */
    public function replayMany(array $webhookEventIds): int
    {
        $expression = (string) config('webhook-shield.replay_rate_limit', '30/minute');
        $policy = RateLimitPolicy::parse($expression);
        $key = CacheKey::BulkReplay->value;
        $replayed = 0;

        foreach ($webhookEventIds as $webhookEventId) {
            if (RateLimiter::tooManyAttempts($key, $policy->limit)) {
                break;
            }

            RateLimiter::hit($key, $policy->decaySeconds);

            try {
                $this->replay($webhookEventId);
                $replayed++;
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $replayed;
    }
}
