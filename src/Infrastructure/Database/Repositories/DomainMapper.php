<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use DateTimeImmutable;
use DateTimeInterface;
use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final class DomainMapper
{
    public function eventFromModel(WebhookEventModel $model): WebhookEvent
    {
        return new WebhookEvent(
            id: (string) $model->getAttribute('id'),
            source: (string) $model->getAttribute('source'),
            eventType: (string) $model->getAttribute('event_type'),
            idempotencyKey: IdempotencyKey::fromString((string) $model->getAttribute('idempotency_key')),
            payload: Payload::fromRaw((string) $model->getAttribute('payload')),
            originalPayload: $model->getAttribute('original_payload') === null
                ? null
                : Payload::fromRaw((string) $model->getAttribute('original_payload')),
            headers: WebhookHeaders::fromArray((array) $model->getAttribute('headers')),
            status: EventStatus::from((string) $model->getAttribute('status')),
            attempts: (int) $model->getAttribute('attempts'),
            lastError: $model->getAttribute('last_error') === null ? null : (string) $model->getAttribute('last_error'),
            receivedAt: $this->immutable($model->getAttribute('received_at')),
            processedAt: $this->nullableImmutable($model->getAttribute('processed_at')),
            nextRetryAt: $this->nullableImmutable($model->getAttribute('next_retry_at')),
        );
    }

    public function fillEventModel(WebhookEventModel $model, WebhookEvent $event): WebhookEventModel
    {
        $model->forceFill([
            'id' => $event->id,
            'source' => $event->source,
            'event_type' => $event->eventType,
            'idempotency_key' => $event->idempotencyKey->value(),
            'payload' => $event->payload->raw(),
            'original_payload' => $event->originalPayload?->raw(),
            'headers' => $event->headers->all(),
            'status' => $event->status->value,
            'attempts' => $event->attempts,
            'last_error' => $event->lastError,
            'received_at' => $event->receivedAt,
            'processed_at' => $event->processedAt,
            'next_retry_at' => $event->nextRetryAt,
        ]);

        return $model;
    }

    public function attemptFromModel(DeliveryAttemptModel $model): DeliveryAttempt
    {
        return new DeliveryAttempt(
            id: (string) $model->getAttribute('id'),
            webhookEventId: (string) $model->getAttribute('webhook_event_id'),
            attemptNumber: (int) $model->getAttribute('attempt_number'),
            status: EventStatus::from((string) $model->getAttribute('status')),
            startedAt: $this->immutable($model->getAttribute('started_at')),
            completedAt: $this->nullableImmutable($model->getAttribute('completed_at')),
            durationMs: $model->getAttribute('duration_ms') === null ? null : (int) $model->getAttribute('duration_ms'),
            exceptionClass: $model->getAttribute('exception_class') === null ? null : (string) $model->getAttribute('exception_class'),
            errorMessage: $model->getAttribute('error_message') === null ? null : (string) $model->getAttribute('error_message'),
            responseMetadata: $model->getAttribute('response_metadata') === null ? null : (array) $model->getAttribute('response_metadata'),
        );
    }

    public function fillAttemptModel(DeliveryAttemptModel $model, DeliveryAttempt $attempt): DeliveryAttemptModel
    {
        $model->forceFill([
            'id' => $attempt->id,
            'webhook_event_id' => $attempt->webhookEventId,
            'attempt_number' => $attempt->attemptNumber,
            'status' => $attempt->status->value,
            'started_at' => $attempt->startedAt,
            'completed_at' => $attempt->completedAt,
            'duration_ms' => $attempt->durationMs,
            'exception_class' => $attempt->exceptionClass,
            'error_message' => $attempt->errorMessage,
            'response_metadata' => $attempt->responseMetadata,
        ]);

        return $model;
    }

    private function immutable(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        return new DateTimeImmutable((string) $value);
    }

    private function nullableImmutable(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : $this->immutable($value);
    }
}
