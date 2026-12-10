
<?php

use WebhookShield\Domain\ValueObjects\IdempotencyKey;

test('it creates an idempotency key from a non-empty string', function () {
    $key = IdempotencyKey::fromString('  event_123  ');

    expect($key->value())->toBe('event_123');
});

test('it rejects an empty idempotency key', function () {
    expect(fn () => IdempotencyKey::fromString(''))
        ->toThrow(
            InvalidArgumentException::class,
            'Idempotency key cannot be empty.'
        );
});

test('it rejects a whitespace-only idempotency key', function () {
    expect(fn () => IdempotencyKey::fromString('   '))
        ->toThrow(
            InvalidArgumentException::class,
            'Idempotency key cannot be empty.'
        );
});

test('it rejects an idempotency key exceeding 255 characters', function () {
    $value = str_repeat('a', 256);

    expect(fn () => IdempotencyKey::fromString($value))
        ->toThrow(
            InvalidArgumentException::class,
            'Idempotency key cannot exceed 255 characters.'
        );
});

test('it accepts an idempotency key containing exactly 255 characters', function () {
    $value = str_repeat('a', 255);

    $key = IdempotencyKey::fromString($value);

    expect($key->value())->toBe($value);
});

test('it determines whether two idempotency keys are equal', function () {
    $key = IdempotencyKey::fromString('event_123');
    $other = IdempotencyKey::fromString('event_123');

    expect($key->equals($other))->toBeTrue();
});

test('it determines whether two idempotency keys are different', function () {
    $key = IdempotencyKey::fromString('event_123');
    $other = IdempotencyKey::fromString('event_456');

    expect($key->equals($other))->toBeFalse();
});
