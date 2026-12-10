<?php

use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

/**
 * @param array{
 *     event_id?: string,
 *     source?: string,
 *     event_type?: string,
 *     idempotency_key?: string,
 *     payload?: string,
 *     headers?: array<string, string|list<string>|null>,
 *     received_at?: string
 * } $overrides
 */
function makeWebhookEnvelope(array $overrides = []): WebhookEnvelope
{
    return WebhookEnvelope::fromArray(array_merge([
        'event_id' => 'evt_123',
        'source' => 'stripe',
        'event_type' => 'payment.succeeded',
        'idempotency_key' => 'idem_123',
        'payload' => '{"id":"evt_123","amount":5000}',
        'headers' => [
            'content-type' => 'application/json',
            'x-webhook-signature' => 'signature_123',
        ],
        'received_at' => '2026-12-10T10:00:00+00:00',
    ], $overrides));
}

test('it constructs an envelope with the provided values', function () {
    $envelope = makeWebhookEnvelope();

    expect($envelope->eventId)->toBe('evt_123')
        ->and($envelope->source)->toBe('stripe')
        ->and($envelope->eventType)->toBe('payment.succeeded')
        ->and($envelope->idempotencyKey)->toBe('idem_123')
        ->and($envelope->payload)->toBe('{"id":"evt_123","amount":5000}')
        ->and($envelope->headers)->toBe([
            'content-type' => 'application/json',
            'x-webhook-signature' => 'signature_123',
        ])
        ->and($envelope->receivedAt)->toBe('2026-12-10T10:00:00+00:00');
});

test('it generates a UTC received timestamp when one is not provided', function () {
    $before = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $envelope = new WebhookEnvelope(
        eventId: 'evt_123',
        source: 'stripe',
        eventType: 'payment.succeeded',
        idempotencyKey: 'idem_123',
        payload: '{}',
    );

    $after = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $receivedAt = new DateTimeImmutable($envelope->receivedAt);

    expect($receivedAt->getOffset())->toBe(0)
        ->and($receivedAt->getTimestamp())->toBeGreaterThanOrEqual($before->getTimestamp())
        ->and($receivedAt->getTimestamp())->toBeLessThanOrEqual($after->getTimestamp());
});

test('it defaults headers to an empty array', function () {
    $envelope = new WebhookEnvelope(
        eventId: 'evt_123',
        source: 'stripe',
        eventType: 'payment.succeeded',
        idempotencyKey: 'idem_123',
        payload: '{}',
    );

    expect($envelope->headers)->toBe([]);
});

test('it serializes the envelope to an array', function () {
    $envelope = makeWebhookEnvelope();

    expect($envelope->toArray())->toBe([
        'event_id' => 'evt_123',
        'source' => 'stripe',
        'event_type' => 'payment.succeeded',
        'idempotency_key' => 'idem_123',
        'headers' => [
            'content-type' => 'application/json',
            'x-webhook-signature' => 'signature_123',
        ],
        'payload' => '{"id":"evt_123","amount":5000}',
        'received_at' => '2026-12-10T10:00:00+00:00',
    ]);
});

test('it creates an envelope from an array', function () {
    $envelope = WebhookEnvelope::fromArray([
        'event_id' => 'evt_456',
        'source' => 'github',
        'event_type' => 'push',
        'idempotency_key' => 'idem_456',
        'payload' => '{"ref":"refs/heads/main"}',
    ]);

    expect($envelope->eventId)->toBe('evt_456')
        ->and($envelope->source)->toBe('github')
        ->and($envelope->eventType)->toBe('push')
        ->and($envelope->idempotencyKey)->toBe('idem_456')
        ->and($envelope->payload)->toBe('{"ref":"refs/heads/main"}')
        ->and($envelope->headers)->toBe([])
        ->and($envelope->receivedAt)->toBeString();
});

test('it preserves nullable and multi-value headers', function () {
    $headers = [
        'content-type' => 'application/json',
        'x-custom-header' => ['value-one', 'value-two'],
        'x-empty-header' => null,
    ];

    $envelope = makeWebhookEnvelope(['headers' => $headers]);

    expect($envelope->headers)->toBe($headers)
        ->and($envelope->toArray()['headers'])->toBe($headers);
});

test('it creates an envelope from valid JSON', function () {
    $rawEnvelope = json_encode([
        'event_id' => 'evt_789',
        'source' => 'shopify',
        'event_type' => 'orders/create',
        'idempotency_key' => 'idem_789',
        'payload' => '{"order_id":123}',
        'headers' => ['content-type' => 'application/json'],
        'received_at' => '2026-12-10T10:00:00+00:00',
    ], JSON_THROW_ON_ERROR);

    $envelope = WebhookEnvelope::fromJson($rawEnvelope);

    expect($envelope)->toBeInstanceOf(WebhookEnvelope::class)
        ->and($envelope->eventId)->toBe('evt_789')
        ->and($envelope->source)->toBe('shopify')
        ->and($envelope->eventType)->toBe('orders/create')
        ->and($envelope->idempotencyKey)->toBe('idem_789')
        ->and($envelope->payload)->toBe('{"order_id":123}')
        ->and($envelope->receivedAt)->toBe('2026-12-10T10:00:00+00:00');
});

test('it throws JsonException when decoding invalid JSON', function () {
    expect(fn () => WebhookEnvelope::fromJson('{"event_id":'))
        ->toThrow(JsonException::class);
});

test('it serializes correctly through json_encode', function () {
    $envelope = makeWebhookEnvelope();

    $decoded = json_decode(
        json_encode($envelope, JSON_THROW_ON_ERROR),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect($decoded)->toBe($envelope->toArray());
});

test('it implements JsonSerializable', function () {
    $envelope = makeWebhookEnvelope();

    expect($envelope->jsonSerialize())->toBe($envelope->toArray());
});

test('it converts the envelope into a pending domain event', function () {
    $envelope = makeWebhookEnvelope();

    $event = $envelope->toDomainEvent();

    expect($event->id)->toBe('evt_123')
        ->and($event->source)->toBe('stripe')
        ->and($event->eventType)->toBe('payment.succeeded')
        ->and($event->idempotencyKey)->toEqual(
            IdempotencyKey::fromString('idem_123')
        )
        ->and($event->payload)->toEqual(
            Payload::fromRaw('{"id":"evt_123","amount":5000}')
        )
        ->and($event->originalPayload)->toEqual(
            Payload::fromRaw('{"id":"evt_123","amount":5000}')
        )
        ->and($event->headers)->toEqual(
            WebhookHeaders::fromArray([
                'content-type' => 'application/json',
                'x-webhook-signature' => 'signature_123',
            ])
        )
        ->and($event->status)->toBe(EventStatus::Pending)
        ->and($event->attempts)->toBe(0)
        ->and($event->lastError)->toBeNull()
        ->and($event->receivedAt)->toEqual(
            new DateTimeImmutable('2026-12-10T10:00:00+00:00')
        )
        ->and($event->processedAt)->toBeNull()
        ->and($event->nextRetryAt)->toBeNull()
        ->and($event->dispatchedAt)->toBeNull();
});

test('it converts an envelope with empty headers into a domain event', function () {
    $envelope = makeWebhookEnvelope([
        'headers' => [],
    ]);

    $event = $envelope->toDomainEvent();

    expect($event->headers)->toEqual(
        WebhookHeaders::fromArray([])
    );
});
