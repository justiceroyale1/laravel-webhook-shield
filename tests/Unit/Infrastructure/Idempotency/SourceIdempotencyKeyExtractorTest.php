
<?php

use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;

/**
 * @param  array<string, string|list<string>|null>  $headers
 */
function extractIdempotencyKey(
    string $source,
    array $headers = [],
    string $payload = '',
): ?IdempotencyKey {
    $extractor = new SourceIdempotencyKeyExtractor;

    return $extractor->extract(
        $source,
        WebhookHeaders::fromArray($headers),
        new DecodedWebhookPayload($payload),
    );
}

test('extracts idempotency key from GitHub delivery header', function () {
    $key = extractIdempotencyKey(
        'github',
        ['x-github-delivery' => 'delivery-123'],
    );

    assert($key !== null);

    expect($key)
        ->toBeInstanceOf(IdempotencyKey::class)
        ->and($key->value())->toBe('delivery-123');
});

test('extracts idempotency key from Shopify webhook header', function () {
    $key = extractIdempotencyKey(
        'shopify',
        ['x-shopify-webhook-id' => 'webhook-123'],
    );

    assert($key !== null);

    expect($key)
        ->toBeInstanceOf(IdempotencyKey::class)
        ->and($key->value())->toBe('webhook-123');
});

test('extracts idempotency key from Stripe payload', function () {
    $key = extractIdempotencyKey(
        'stripe',
        payload: '{"id":"evt_123"}',
    );

    assert($key !== null);

    expect($key)
        ->toBeInstanceOf(IdempotencyKey::class)
        ->and($key->value())->toBe('evt_123');
});

test('returns null for unsupported sources', function () {
    expect(extractIdempotencyKey('unknown'))->toBeNull();
});

test('returns null when the source value is missing', function () {
    expect(extractIdempotencyKey('github'))->toBeNull()
        ->and(extractIdempotencyKey('shopify'))->toBeNull()
        ->and(extractIdempotencyKey('stripe'))->toBeNull();
});

test('returns null when the extracted value is not a string', function () {
    expect(extractIdempotencyKey(
        'stripe',
        payload: "{'id':123}",
    ))->toBeNull();
});

test('returns null when the extracted value is empty', function () {
    expect(extractIdempotencyKey(
        'github',
        ['x-github-delivery' => ''],
    ))->toBeNull();
});

test('returns null when the extracted value contains only whitespace', function () {
    expect(extractIdempotencyKey(
        'shopify',
        ['x-shopify-webhook-id' => '   '],
    ))->toBeNull();
});

test('returns null when the idempotency key is invalid', function () {
    // Replace this value with one that IdempotencyKey::fromString()
    // explicitly rejects in your implementation.
    expect(extractIdempotencyKey(
        'stripe',
        payload: sprintf("{'id': '%s'}", str_repeat('a', 1025)),
    ))->toBeNull();
});

test('returns null when the idempotency key exceeds the maximum length', function () {
    $key = extractIdempotencyKey(
        'stripe',
        payload: json_encode([
            'id' => str_repeat('a', 256),
        ], JSON_THROW_ON_ERROR),
    );

    expect($key)->toBeNull();
});
