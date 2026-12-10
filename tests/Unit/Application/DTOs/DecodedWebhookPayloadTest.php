<?php

use WebhookShield\Application\DTOs\DecodedWebhookPayload;

test('it decodes a JSON object into an associative array', function () {
    $payload = new DecodedWebhookPayload(
        '{"id":"evt_123","type":"payment.succeeded","amount":5000}'
    );

    expect($payload->array())->toBe([
        'id' => 'evt_123',
        'type' => 'payment.succeeded',
        'amount' => 5000,
    ]);
});

test('it returns null when the JSON payload is invalid', function () {
    $payload = new DecodedWebhookPayload('{"id":');

    expect($payload->array())->toBeNull();
});

test('it returns null when the decoded JSON is not an array', function (string $raw) {
    $payload = new DecodedWebhookPayload($raw);

    expect($payload->array())->toBeNull();
})->with([
    'JSON null' => ['null'],
    'JSON string' => ['"hello"'],
    'JSON integer' => ['123'],
    'JSON boolean' => ['true'],
]);

test('it decodes an empty JSON object into an empty array', function () {
    $payload = new DecodedWebhookPayload('{}');

    expect($payload->array())->toBe([]);
});

test('it returns the same decoded data on subsequent calls', function () {
    $payload = new DecodedWebhookPayload('{"id":"evt_123"}');

    expect($payload->array())->toBe(['id' => 'evt_123'])
        ->and($payload->array())->toBe(['id' => 'evt_123']);
});

test('it retrieves a top-level value', function () {
    $payload = new DecodedWebhookPayload(
        '{"id":"evt_123","type":"payment.succeeded"}'
    );

    expect($payload->get('id'))->toBe('evt_123')
        ->and($payload->get('type'))->toBe('payment.succeeded');
});

test('it returns null when a top-level key does not exist', function () {
    $payload = new DecodedWebhookPayload('{"id":"evt_123"}');

    expect($payload->get('missing'))->toBeNull();
});

test('it retrieves nested values using dot notation', function () {
    $payload = new DecodedWebhookPayload(
        '{"data":{"object":{"id":"ch_123","amount":5000}}}'
    );

    expect($payload->get('data.object.id'))->toBe('ch_123')
        ->and($payload->get('data.object.amount'))->toBe(5000);
});

test('it returns null when a nested key does not exist', function () {
    $payload = new DecodedWebhookPayload(
        '{"data":{"object":{"id":"ch_123"}}}'
    );

    expect($payload->get('data.object.missing'))->toBeNull();
});

test('it returns null when an intermediate nested value is not an array', function () {
    $payload = new DecodedWebhookPayload(
        '{"data":"invalid"}'
    );

    expect($payload->get('data.object.id'))->toBeNull();
});

test('it preserves null values in nested lookups', function () {
    $payload = new DecodedWebhookPayload(
        '{"data":{"object":{"id":null}}}'
    );

    expect($payload->get('data.object.id'))->toBeNull();
});

test('it returns null for lookups on an invalid JSON payload', function () {
    $payload = new DecodedWebhookPayload('invalid json');

    expect($payload->get('id'))->toBeNull()
        ->and($payload->get('data.object.id'))->toBeNull();
});
