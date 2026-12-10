
<?php

use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\PayloadRedactor;

test('it redacts all supported sensitive keys', function () {
    $payload = Payload::fromRaw(json_encode([
        'secret' => 'my-secret',
        'access_token' => 'my-token',
        'password' => 'my-password',
        'authorization' => 'Bearer abc123',
        'cookie' => 'session=abc123',
        'name' => 'John',
    ], JSON_THROW_ON_ERROR));

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted->decoded())->toBe([
        'secret' => '[REDACTED]',
        'access_token' => '[REDACTED]',
        'password' => '[REDACTED]',
        'authorization' => '[REDACTED]',
        'cookie' => '[REDACTED]',
        'name' => 'John',
    ]);
});

test('it detects sensitive keys regardless of letter casing', function () {
    $payload = Payload::fromRaw(json_encode([
        'SECRET' => 'secret-value',
        'AccessToken' => 'token-value',
        'UserPassword' => 'password-value',
        'AUTHORIZATION' => 'auth-value',
        'SessionCookie' => 'cookie-value',
    ], JSON_THROW_ON_ERROR));

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted->decoded())->toBe([
        'SECRET' => '[REDACTED]',
        'AccessToken' => '[REDACTED]',
        'UserPassword' => '[REDACTED]',
        'AUTHORIZATION' => '[REDACTED]',
        'SessionCookie' => '[REDACTED]',
    ]);
});

test('it recursively redacts sensitive values in nested arrays', function () {
    $payload = Payload::fromRaw(json_encode([
        'user' => [
            'name' => 'John',
            'credentials' => [
                'password' => 'secret123',
                'api_token' => 'token123',
            ],
        ],
        'metadata' => [
            'authorization' => 'Bearer abc123',
            'source' => 'web',
        ],
    ], JSON_THROW_ON_ERROR));

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted->decoded())->toBe([
        'user' => [
            'name' => 'John',
            'credentials' => [
                'password' => '[REDACTED]',
                'api_token' => '[REDACTED]',
            ],
        ],
        'metadata' => [
            'authorization' => '[REDACTED]',
            'source' => 'web',
        ],
    ]);
});

test('it preserves non-sensitive scalar values', function () {
    $payload = Payload::fromRaw(json_encode([
        'name' => 'John',
        'age' => 30,
        'active' => true,
        'verified' => false,
        'balance' => 0,
        'optional' => null,
    ], JSON_THROW_ON_ERROR));

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted->decoded())->toBe([
        'name' => 'John',
        'age' => 30,
        'active' => true,
        'verified' => false,
        'balance' => 0,
        'optional' => null,
    ]);
});

test('it preserves numeric array keys while recursively redacting values', function () {
    $payload = Payload::fromRaw(json_encode([
        [
            'name' => 'John',
            'token' => 'abc123',
        ],
        [
            'name' => 'Jane',
            'password' => 'secret123',
        ],
    ], JSON_THROW_ON_ERROR));

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted->decoded())->toBe([
        [
            'name' => 'John',
            'token' => '[REDACTED]',
        ],
        [
            'name' => 'Jane',
            'password' => '[REDACTED]',
        ],
    ]);
});

test('it returns an invalid JSON placeholder when payload decoding fails', function () {
    $payload = Payload::fromRaw('{invalid json');

    $redacted = (new PayloadRedactor)->redact($payload);

    expect($redacted)->toEqual(Payload::fromRaw('[INVALID JSON]'));
});
