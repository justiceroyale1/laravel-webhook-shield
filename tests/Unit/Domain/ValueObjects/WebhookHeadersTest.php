
<?php

use WebhookShield\Domain\ValueObjects\WebhookHeaders;

test('it creates headers with lowercase names', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
        'X-Webhook-ID' => 'event_123',
        'AUTHORIZATION' => 'Bearer token',
    ]);

    expect($headers->all())->toBe([
        'content-type' => 'application/json',
        'x-webhook-id' => 'event_123',
        'authorization' => 'Bearer token',
    ]);
});

test('it creates headers from an already lowercased array', function () {
    $input = [
        'content-type' => 'application/json',
        'x-webhook-id' => 'event_123',
    ];

    $headers = WebhookHeaders::fromLowercasedArray($input);

    expect($headers->all())->toBe($input);
});

test('it returns all headers', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
        'X-Webhook-ID' => 'event_123',
    ]);

    expect($headers->all())->toBe([
        'content-type' => 'application/json',
        'x-webhook-id' => 'event_123',
    ]);
});

test('it retrieves a header using a case-insensitive name', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
    ]);

    expect($headers->get('CONTENT-TYPE'))->toBe('application/json');
});

test('it returns null when a header does not exist', function () {
    $headers = WebhookHeaders::fromArray([]);

    expect($headers->get('content-type'))->toBeNull();
});

test('it retrieves headers containing multiple values', function () {
    $headers = WebhookHeaders::fromArray([
        'Accept' => [
            'application/json',
            'text/plain',
        ],
    ]);

    expect($headers->get('ACCEPT'))->toBe([
        'application/json',
        'text/plain',
    ]);
});

test('it returns the first value of a string header', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
    ]);

    expect($headers->first('CONTENT-TYPE'))->toBe('application/json');
});

test('it returns the first value of a multi-value header', function () {
    $headers = WebhookHeaders::fromArray([
        'Accept' => [
            'application/json',
            'text/plain',
        ],
    ]);

    expect($headers->first('accept'))->toBe('application/json');
});

test('it returns null when a header contains an empty array', function () {
    $headers = WebhookHeaders::fromArray([
        'Accept' => [],
    ]);

    expect($headers->first('accept'))->toBeNull();
});

test('it returns null when a header value is null', function () {
    $headers = WebhookHeaders::fromArray([
        'Authorization' => null,
    ]);

    expect($headers->first('authorization'))->toBeNull();
});

test('it checks whether a header exists using a case-insensitive name', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
    ]);

    expect($headers->has('CONTENT-TYPE'))->toBeTrue();
});

test('it returns false when a header does not exist', function () {
    $headers = WebhookHeaders::fromArray([]);

    expect($headers->has('content-type'))->toBeFalse();
});

test('it considers a header with a null value as existing', function () {
    $headers = WebhookHeaders::fromArray([
        'Authorization' => null,
    ]);

    expect($headers->has('authorization'))->toBeTrue();
});

test('it returns only the requested headers', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
        'X-Webhook-ID' => 'event_123',
        'Authorization' => 'Bearer token',
    ]);

    $filtered = $headers->only([
        'CONTENT-TYPE',
        'x-webhook-id',
    ]);

    expect($filtered->all())->toBe([
        'content-type' => 'application/json',
        'x-webhook-id' => 'event_123',
    ]);
});

test('it ignores requested headers that do not exist', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
    ]);

    $filtered = $headers->only([
        'content-type',
        'x-missing-header',
    ]);

    expect($filtered->all())->toBe([
        'content-type' => 'application/json',
    ]);
});

test('it returns an empty collection when no requested headers exist', function () {
    $headers = WebhookHeaders::fromArray([
        'Content-Type' => 'application/json',
    ]);

    $filtered = $headers->only([
        'authorization',
        'x-webhook-id',
    ]);

    expect($filtered->all())->toBe([]);
});

test('it returns empty headers when filtering an empty collection', function () {
    $headers = WebhookHeaders::fromArray([]);

    expect($headers->only([])->all())->toBe([]);
});
