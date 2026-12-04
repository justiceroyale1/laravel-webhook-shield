<?php

declare(strict_types=1);

use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\Exceptions\InvalidEventStatusTransition;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;

test('validates webhook event lifecycle transitions', function () {
    $event = WebhookEvent::pending(
        id: 'event-1',
        source: WebhookSource::Stripe->value,
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('evt-1'),
        payload: Payload::fromRaw('{"id":"evt-1"}'),
        headers: WebhookHeaders::fromArray(['X-Test' => 'value']),
    );

    $event->startProcessing();
    expect($event->status)->toBe(EventStatus::Processing)
        ->and($event->attempts)->toBe(1);

    $event->markDelivered();
    expect($event->status)->toBe(EventStatus::Delivered)
        ->and($event->processedAt)->not->toBeNull()
        ->and($event->lastError)->toBeNull();

    $event->replay();
    expect($event->status)->toBe(EventStatus::Pending)
        ->and($event->processedAt)->toBeNull();
});

test('rejects invalid lifecycle transitions', function () {
    $event = WebhookEvent::pending(
        id: 'event-2',
        source: WebhookSource::GitHub->value,
        eventType: 'push',
        idempotencyKey: IdempotencyKey::fromString('push-1'),
        payload: Payload::fromRaw('{}'),
        headers: WebhookHeaders::fromArray([]),
    );

    expect(fn () => $event->markDelivered())
        ->toThrow(InvalidEventStatusTransition::class);
});

test('normalizes headers and idempotency keys', function () {
    $headers = WebhookHeaders::fromArray(['X-Webhook-ID' => 'abc']);

    expect($headers->get('x-webhook-id'))->toBe('abc')
        ->and($headers->has('X-Webhook-ID'))->toBeTrue()
        ->and(IdempotencyKey::fromString('  abc  ')->value())->toBe('abc');
});
