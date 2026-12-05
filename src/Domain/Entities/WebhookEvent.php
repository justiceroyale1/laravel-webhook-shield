<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Entities;

use DateTimeImmutable;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\Exceptions\InvalidEventStatusTransition;
use WebhookShield\Domain\UtcClock;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final class WebhookEvent
{
    public function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly string $eventType,
        public readonly IdempotencyKey $idempotencyKey,
        public private(set) Payload $payload,
        public readonly ?Payload $originalPayload,
        public readonly WebhookHeaders $headers,
        public private(set) EventStatus $status,
        public private(set) int $attempts,
        public private(set) ?string $lastError,
        public readonly DateTimeImmutable $receivedAt,
        public private(set) ?DateTimeImmutable $processedAt,
        public private(set) ?DateTimeImmutable $nextRetryAt,
        public private(set) ?DateTimeImmutable $dispatchedAt,
    ) {}

    public static function pending(
        string $id,
        string $source,
        string $eventType,
        IdempotencyKey $idempotencyKey,
        Payload $payload,
        WebhookHeaders $headers,
        ?DateTimeImmutable $receivedAt = null,
    ): self {
        return new self(
            id: $id,
            source: $source,
            eventType: $eventType,
            idempotencyKey: $idempotencyKey,
            payload: $payload,
            originalPayload: $payload,
            headers: $headers,
            status: EventStatus::Pending,
            attempts: 0,
            lastError: null,
            receivedAt: UtcClock::resolve($receivedAt),
            processedAt: null,
            nextRetryAt: null,
            dispatchedAt: null,
        );
    }

    public function startProcessing(?DateTimeImmutable $nextRetryAt = null, ?DateTimeImmutable $dispatchedAt = null): void
    {
        $this->transitionTo(EventStatus::Processing);
        $this->attempts++;
        $this->nextRetryAt = $nextRetryAt === null ? null : UtcClock::from($nextRetryAt);
        $this->dispatchedAt ??= UtcClock::resolve($dispatchedAt);
    }

    public function markDelivered(?DateTimeImmutable $processedAt = null): void
    {
        $this->transitionTo(EventStatus::Delivered);
        $this->lastError = null;
        $this->processedAt = UtcClock::resolve($processedAt);
        $this->nextRetryAt = null;
    }

    public function markFailed(string $error, ?DateTimeImmutable $nextRetryAt = null): void
    {
        $this->transitionTo(EventStatus::Failed);
        $this->lastError = $error;
        $this->nextRetryAt = $nextRetryAt === null ? null : UtcClock::from($nextRetryAt);
    }

    public function markDeadLettered(string $error): void
    {
        $this->transitionTo(EventStatus::DeadLettered);
        $this->lastError = $error;
        $this->nextRetryAt = null;
    }

    public function replacePayloadForReplay(Payload $payload): void
    {
        $this->payload = $payload;
    }

    public function replay(): void
    {
        $this->transitionTo(EventStatus::Pending);
        $this->processedAt = null;
        $this->lastError = null;
        $this->nextRetryAt = null;
        $this->dispatchedAt = null;
    }

    private function transitionTo(EventStatus $status): void
    {
        if (! $this->status->canTransitionTo($status)) {
            throw InvalidEventStatusTransition::between($this->status, $status);
        }

        $this->status = $status;
    }
}
