
<?php

use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\WebhookIngested;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

test('holds the ingested webhook event', function () {
    $event = WebhookEvent::pending(
        id: 'event-123',
        source: 'stripe',
        eventType: 'payment.succeeded',
        idempotencyKey: IdempotencyKey::fromString('idem-123'),
        payload: Payload::fromRaw('{amount:5000}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $webhookIngested = new WebhookIngested($event);

    expect($webhookIngested->event)->toBe($event);
});

test('exposes the event as a readonly property', function () {
    $event = WebhookEvent::pending(
        id: 'event-123',
        source: 'stripe',
        eventType: 'payment.succeeded',
        idempotencyKey: IdempotencyKey::fromString('idem-123'),
        payload: Payload::fromRaw('{amount:5000}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $webhookIngested = new WebhookIngested($event);

    $property = new ReflectionProperty(WebhookIngested::class, 'event');

    expect($property->isReadOnly())->toBeTrue()
        ->and($webhookIngested->event)->toBe($event);
});
