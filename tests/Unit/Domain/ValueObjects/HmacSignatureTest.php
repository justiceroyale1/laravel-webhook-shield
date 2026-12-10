
<?php

use WebhookShield\Domain\ValueObjects\HmacSignature;

test('it creates a signature from a non-empty string', function () {
    $signature = HmacSignature::fromString('  sha256=abc123  ');

    expect($signature->value())->toBe('sha256=abc123');
});

test('it rejects an empty signature', function () {
    expect(fn () => HmacSignature::fromString(''))
        ->toThrow(InvalidArgumentException::class, 'HMAC signature cannot be empty.');
});

test('it rejects a whitespace-only signature', function () {
    expect(fn () => HmacSignature::fromString('   '))
        ->toThrow(InvalidArgumentException::class, 'HMAC signature cannot be empty.');
});

test('it determines whether two signatures are equal', function () {
    $signature = HmacSignature::fromString('sha256=abc123');
    $other = HmacSignature::fromString('sha256=abc123');

    expect($signature->equals($other))->toBeTrue();
});

test('it determines whether two signatures are different', function () {
    $signature = HmacSignature::fromString('sha256=abc123');
    $other = HmacSignature::fromString('sha256=xyz789');

    expect($signature->equals($other))->toBeFalse();
});
