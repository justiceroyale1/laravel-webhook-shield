<?php

use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\GenericHmacSignatureVerifier;

function makeHmacSignature(
    string $payload,
    string $secret,
    string $algorithm = 'sha256',
    string $encoding = 'hex',
): string {
    $binary = hash_hmac($algorithm, $payload, $secret, true);

    return match ($encoding) {
        'hex' => bin2hex($binary),
        'base64' => base64_encode($binary),
        default => throw new InvalidArgumentException('Unsupported HMAC signature encoding.'),
    };
}

test('verifies a valid hex signature', function () {
    $payload = '{"id":"evt_123"}';
    $secret = 'webhook-secret';
    $headerName = WebhookHeader::GenericSignature->value;

    $signature = makeHmacSignature($payload, $secret);

    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify($payload, [
        $headerName => $signature,
    ], $secret))->toBeTrue();
});

test('matches header names case insensitively', function () {
    $payload = '{"id":"evt_123"}';
    $secret = 'webhook-secret';
    $headerName = strtoupper(WebhookHeader::GenericSignature->value);

    $signature = makeHmacSignature($payload, $secret);

    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify($payload, [
        $headerName => $signature,
    ], $secret))->toBeTrue();
});

test('uses the first value when the signature header is an array', function () {
    $payload = '{"id":"evt_123"}';
    $secret = 'webhook-secret';
    $headerName = WebhookHeader::GenericSignature->value;

    $signature = makeHmacSignature($payload, $secret);

    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify($payload, [
        $headerName => [
            $signature,
            'another-signature',
        ],
    ], $secret))->toBeTrue();
});

test('returns false when the signature header is missing', function () {
    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify('{}', [], 'secret'))->toBeFalse();
});

test('returns false when the signature header is empty', function () {
    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify('{}', [
        'x-webhook-signature' => '',
    ], 'secret'))->toBeFalse();
});

test('returns false when the signature header is an empty array', function () {
    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify('{}', [
        'x-webhook-signature' => [],
    ], 'secret'))->toBeFalse();
});

test('returns false when the signature header has an unsupported value type', function () {
    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify('{}', [
        'x-webhook-signature' => 123,
    ], 'secret'))->toBeFalse();
});

test('returns false when the algorithm is unsupported', function () {
    $verifier = new GenericHmacSignatureVerifier(
        algorithm: 'unsupported-algorithm',
    );

    expect($verifier->verify('{}', [
        'x-webhook-signature' => 'signature',
    ], 'secret'))->toBeFalse();
});

test('returns false when the signature does not match', function () {
    $verifier = new GenericHmacSignatureVerifier;

    expect($verifier->verify('{}', [
        'x-webhook-signature' => 'incorrect-signature',
    ], 'secret'))->toBeFalse();
});

test('verifies a signature with a matching prefix', function () {
    $payload = '{"id":"evt_123"}';
    $secret = 'webhook-secret';
    $headerName = WebhookHeader::GenericSignature->value;

    $signature = makeHmacSignature($payload, $secret);

    $verifier = new GenericHmacSignatureVerifier(
        headerName: $headerName,
        prefix: 'sha256=',
    );

    expect($verifier->verify($payload, [
        $headerName => 'sha256='.$signature,
    ], $secret))->toBeTrue();
});

test('verifies a base64 encoded signature', function () {
    $payload = '{"id":"evt_123"}';
    $secret = 'webhook-secret';

    $signature = makeHmacSignature(
        $payload,
        $secret,
        encoding: 'base64',
    );

    $headerName = WebhookHeader::GenericSignature->value;

    $verifier = new GenericHmacSignatureVerifier(
        headerName: $headerName,
        encoding: 'base64',
    );

    expect($verifier->verify($payload, [
        $headerName => $signature,
    ], $secret))->toBeTrue();
});

test('throws when the signature encoding is unsupported', function () {
    $headerName = WebhookHeader::GenericSignature->value;

    $verifier = new GenericHmacSignatureVerifier(
        headerName: $headerName,
        encoding: 'unsupported',
    );

    expect(fn () => $verifier->verify('{}', [
        $headerName => 'valid-header',
    ], 'secret'))->toThrow(
        InvalidArgumentException::class,
        'Unsupported HMAC signature encoding.',
    );
});

test('returns false when the signature prefix does not match', function () {
    $headerName = WebhookHeader::GenericSignature->value;

    $verifier = new GenericHmacSignatureVerifier(
        headerName: $headerName,
        prefix: 'sha256=',
    );

    expect($verifier->verify('{}', [
        $headerName => 'sha1=invalid-signature',
    ], 'secret'))->toBeFalse();
});
