
<?php

use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Infrastructure\Database\Repositories\DomainMapper;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eventModelAttributes(array $overrides = []): array
{
    return array_replace([
        'id' => 'event-123',
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_123',
        'payload' => '{"id":"evt_123"}',
        'original_payload' => '{"id":"evt_123","original":true}',
        'headers' => ['content-type' => 'application/json'],
        'status' => EventStatus::Pending->value,
        'attempts' => 2,
        'last_error' => 'Previous error',
        'received_at' => new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        'processed_at' => new DateTimeImmutable('2026-12-10 10:01:00 UTC'),
        'next_retry_at' => new DateTimeImmutable('2026-12-10 10:02:00 UTC'),
        'dispatched_at' => new DateTimeImmutable('2026-12-10 10:03:00 UTC'),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function attemptModelAttributes(array $overrides = []): array
{
    return array_replace([
        'id' => 'attempt-123',
        'webhook_event_id' => 'event-123',
        'attempt_number' => 2,
        'status' => EventStatus::Failed->value,
        'started_at' => new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        'completed_at' => new DateTimeImmutable('2026-12-10 10:00:05 UTC'),
        'duration_ms' => 5000,
        'exception_class' => RuntimeException::class,
        'error_message' => 'Connection timed out',
        'response_metadata' => [
            'status_code' => 500,
            'body' => 'Internal Server Error',
        ],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makeWebhookEvent(array $overrides = []): WebhookEvent
{
    return new WebhookEvent(
        id: 'event-123',
        source: 'stripe',
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('evt_123'),
        payload: Payload::fromRaw('{"id":"evt_123"}'),
        originalPayload: Payload::fromRaw('{"id":"evt_123","original":true}'),
        headers: WebhookHeaders::fromArray([
            'Content-Type' => 'application/json',
        ]),
        status: EventStatus::Pending,
        attempts: 2,
        lastError: 'Previous error',
        receivedAt: new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        processedAt: new DateTimeImmutable('2026-12-10 10:01:00 UTC'),
        nextRetryAt: new DateTimeImmutable('2026-12-10 10:02:00 UTC'),
        dispatchedAt: new DateTimeImmutable('2026-12-10 10:03:00 UTC'),
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makeDeliveryAttempt(array $overrides = []): DeliveryAttempt
{
    return new DeliveryAttempt(
        id: 'attempt-123',
        webhookEventId: 'event-123',
        attemptNumber: 2,
        status: EventStatus::Failed,
        startedAt: new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        completedAt: new DateTimeImmutable('2026-12-10 10:00:05 UTC'),
        durationMs: 5000,
        exceptionClass: RuntimeException::class,
        errorMessage: 'Connection timed out',
        responseMetadata: [
            'status_code' => 500,
            'body' => 'Internal Server Error',
        ],
    );
}

test('it maps a webhook event model into a domain entity', function () {
    $mapper = new DomainMapper;
    $model = new WebhookEventModel;
    $model->forceFill(eventModelAttributes());

    $event = $mapper->eventFromModel($model);

    $originalPayload = $event->originalPayload;

    if (! $originalPayload instanceof Payload) {
        throw new RuntimeException('Expected original payload to be present.');
    }

    expect($event)
        ->toBeInstanceOf(WebhookEvent::class)
        ->and($event->id)->toBe('event-123')
        ->and($event->source)->toBe('stripe')
        ->and($event->eventType)->toBe('invoice.paid')
        ->and($event->idempotencyKey->value())->toBe('evt_123')
        ->and($event->payload->raw())->toBe('{"id":"evt_123"}')
        ->and($event->originalPayload->raw())->toBe('{"id":"evt_123","original":true}')
        ->and($event->headers->all())->toBe(['content-type' => 'application/json'])
        ->and($event->status)->toBe(EventStatus::Pending)
        ->and($event->attempts)->toBe(2)
        ->and($event->lastError)->toBe('Previous error')
        ->and($event->receivedAt)->toEqual(new DateTimeImmutable('2026-12-10 10:00:00 UTC'))
        ->and($event->processedAt)->toEqual(new DateTimeImmutable('2026-12-10 10:01:00 UTC'))
        ->and($event->nextRetryAt)->toEqual(new DateTimeImmutable('2026-12-10 10:02:00 UTC'))
        ->and($event->dispatchedAt)->toEqual(new DateTimeImmutable('2026-12-10 10:03:00 UTC'));
});

test('it maps nullable webhook event model attributes', function () {
    $mapper = new DomainMapper;
    $model = new WebhookEventModel;

    $model->forceFill(eventModelAttributes([
        'original_payload' => null,
        'last_error' => null,
        'processed_at' => null,
        'next_retry_at' => null,
        'dispatched_at' => null,
    ]));

    $event = $mapper->eventFromModel($model);

    expect($event->originalPayload)->toBeNull()
        ->and($event->lastError)->toBeNull()
        ->and($event->processedAt)->toBeNull()
        ->and($event->nextRetryAt)->toBeNull()
        ->and($event->dispatchedAt)->toBeNull();
});

test('it fills a webhook event model from a domain entity', function () {
    $mapper = new DomainMapper;
    $event = makeWebhookEvent();
    $model = new WebhookEventModel;

    $result = $mapper->fillEventModel($model, $event);

    $originalPayload = $event->originalPayload;

    if (! $originalPayload instanceof Payload) {
        throw new RuntimeException('Expected original payload to be present.');
    }

    expect($result)->toBe($model)
        ->and($model->getAttribute('id'))->toBe($event->id)
        ->and($model->getAttribute('source'))->toBe($event->source)
        ->and($model->getAttribute('event_type'))->toBe($event->eventType)
        ->and($model->getAttribute('idempotency_key'))->toBe($event->idempotencyKey->value())
        ->and($model->getAttribute('payload'))->toBe($event->payload->raw())
        ->and($model->getAttribute('original_payload'))->toBe($event->originalPayload->raw())
        ->and($model->getAttribute('headers'))->toBe($event->headers->all())
        ->and($model->getAttribute('status'))->toBe($event->status->value)
        ->and($model->getAttribute('attempts'))->toBe($event->attempts)
        ->and($model->getAttribute('last_error'))->toBe($event->lastError)
        ->and($model->getAttribute('received_at'))->toEqual($event->receivedAt)
        ->and($model->getAttribute('processed_at'))->toEqual($event->processedAt)
        ->and($model->getAttribute('next_retry_at'))->toEqual($event->nextRetryAt)
        ->and($model->getAttribute('dispatched_at'))->toEqual($event->dispatchedAt);
});

test('it fills a webhook event model with nullable attributes', function () {
    $mapper = new DomainMapper;
    $event = new WebhookEvent(
        id: 'event-123',
        source: 'stripe',
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('evt_123'),
        payload: Payload::fromRaw('{"id":"evt_123"}'),
        originalPayload: null,
        headers: WebhookHeaders::fromArray([]),
        status: EventStatus::Pending,
        attempts: 0,
        lastError: null,
        receivedAt: new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        processedAt: null,
        nextRetryAt: null,
        dispatchedAt: null,
    );

    $model = new WebhookEventModel;

    $mapper->fillEventModel($model, $event);

    expect($model->getAttribute('original_payload'))->toBeNull()
        ->and($model->getAttribute('last_error'))->toBeNull()
        ->and($model->getAttribute('processed_at'))->toBeNull()
        ->and($model->getAttribute('next_retry_at'))->toBeNull()
        ->and($model->getAttribute('dispatched_at'))->toBeNull();
});

test('it maps a delivery attempt model into a domain entity', function () {
    $mapper = new DomainMapper;
    $model = new DeliveryAttemptModel;
    $model->forceFill(attemptModelAttributes());

    $attempt = $mapper->attemptFromModel($model);

    expect($attempt)
        ->toBeInstanceOf(DeliveryAttempt::class)
        ->and($attempt->id)->toBe('attempt-123')
        ->and($attempt->webhookEventId)->toBe('event-123')
        ->and($attempt->attemptNumber)->toBe(2)
        ->and($attempt->status)->toBe(EventStatus::Failed)
        ->and($attempt->startedAt)->toEqual(new DateTimeImmutable('2026-12-10 10:00:00 UTC'))
        ->and($attempt->completedAt)->toEqual(new DateTimeImmutable('2026-12-10 10:00:05 UTC'))
        ->and($attempt->durationMs)->toBe(5000)
        ->and($attempt->exceptionClass)->toBe(RuntimeException::class)
        ->and($attempt->errorMessage)->toBe('Connection timed out')
        ->and($attempt->responseMetadata)->toBe([
            'status_code' => 500,
            'body' => 'Internal Server Error',
        ]);
});

test('it maps nullable delivery attempt model attributes', function () {
    $mapper = new DomainMapper;
    $model = new DeliveryAttemptModel;

    $model->forceFill(attemptModelAttributes([
        'completed_at' => null,
        'duration_ms' => null,
        'exception_class' => null,
        'error_message' => null,
        'response_metadata' => null,
    ]));

    $attempt = $mapper->attemptFromModel($model);

    expect($attempt->completedAt)->toBeNull()
        ->and($attempt->durationMs)->toBeNull()
        ->and($attempt->exceptionClass)->toBeNull()
        ->and($attempt->errorMessage)->toBeNull()
        ->and($attempt->responseMetadata)->toBeNull();
});

test('it fills a delivery attempt model from a domain entity', function () {
    $mapper = new DomainMapper;
    $attempt = makeDeliveryAttempt();
    $model = new DeliveryAttemptModel;

    $result = $mapper->fillAttemptModel($model, $attempt);

    expect($result)->toBe($model)
        ->and($model->getAttribute('id'))->toBe($attempt->id)
        ->and($model->getAttribute('webhook_event_id'))->toBe($attempt->webhookEventId)
        ->and($model->getAttribute('attempt_number'))->toBe($attempt->attemptNumber)
        ->and($model->getAttribute('status'))->toBe($attempt->status->value)
        ->and($model->getAttribute('started_at'))->toEqual($attempt->startedAt)
        ->and($model->getAttribute('completed_at'))->toEqual($attempt->completedAt)
        ->and($model->getAttribute('duration_ms'))->toBe($attempt->durationMs)
        ->and($model->getAttribute('exception_class'))->toBe($attempt->exceptionClass)
        ->and($model->getAttribute('error_message'))->toBe($attempt->errorMessage)
        ->and($model->getAttribute('response_metadata'))->toBe($attempt->responseMetadata);
});

test('it fills a delivery attempt model with nullable attributes', function () {
    $mapper = new DomainMapper;
    $attempt = new DeliveryAttempt(
        id: 'attempt-123',
        webhookEventId: 'event-123',
        attemptNumber: 1,
        status: EventStatus::Pending,
        startedAt: new DateTimeImmutable('2026-12-10 10:00:00 UTC'),
        completedAt: null,
        durationMs: null,
        exceptionClass: null,
        errorMessage: null,
        responseMetadata: null,
    );

    $model = new DeliveryAttemptModel;

    $mapper->fillAttemptModel($model, $attempt);

    expect($model->getAttribute('completed_at'))->toBeNull()
        ->and($model->getAttribute('duration_ms'))->toBeNull()
        ->and($model->getAttribute('exception_class'))->toBeNull()
        ->and($model->getAttribute('error_message'))->toBeNull()
        ->and($model->getAttribute('response_metadata'))->toBeNull();
});
