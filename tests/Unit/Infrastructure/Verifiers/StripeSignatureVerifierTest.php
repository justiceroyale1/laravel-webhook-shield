
<?php

use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\StripeSignatureVerifier;

function stripeVerifier(int $tolerance = 300): StripeSignatureVerifier
{
    return new StripeSignatureVerifier($tolerance);
}

function stripePayload(): string
{
    return '{"id":"evt_12345","type":"payment_intent.succeeded"}';
}

function stripeSecret(): string
{
    return 'stripe-webhook-secret';
}

function stripeSignature(string $payload, string $secret, int $timestamp): string
{
    return hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
}

function stripeHeader(string $payload, string $secret, int $timestamp): string
{
    return 't='.$timestamp.',v1='.stripeSignature($payload, $secret, $timestamp);
}

/**
 * @return array<string, string>
 */
function stripeHeaders(string $signature): array
{
    return [
        WebhookHeader::StripeSignature->value => $signature,
    ];
}

test('rejects a missing signature header', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        [],
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a header without a timestamp', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('v1='.str_repeat('a', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a non numeric timestamp', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t=invalid,v1='.str_repeat('a', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects an empty timestamp', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t=,v1='.str_repeat('a', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a timestamp without a value separator', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t,v1='.str_repeat('a', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a missing v1 signature', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.time()),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects an empty v1 signature', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.time().',v1='),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a v1 signature without a value separator', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.time().',v1'),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a v1 signature with an invalid hexadecimal length', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.time().',v1='.str_repeat('a', 63)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a v1 signature containing non hexadecimal characters', function () {
    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.time().',v1='.str_repeat('g', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a timestamp outside the tolerance window in the past', function () {
    $timestamp = time() - 301;

    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders(stripeHeader(stripePayload(), stripeSecret(), $timestamp)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a timestamp outside the tolerance window in the future', function () {
    $timestamp = time() + 301;

    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders(stripeHeader(stripePayload(), stripeSecret(), $timestamp)),
        stripeSecret(),
    ))->toBeFalse();
});

test('accepts a valid Stripe signature', function () {
    $payload = stripePayload();
    $secret = stripeSecret();
    $timestamp = time();

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders(stripeHeader($payload, $secret, $timestamp)),
        $secret,
    ))->toBeTrue();
});

test('accepts a timestamp within the tolerance window', function () {
    $payload = stripePayload();
    $secret = stripeSecret();
    $timestamp = time() + 300;

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders(stripeHeader($payload, $secret, $timestamp)),
        $secret,
    ))->toBeTrue();
});

test('rejects an incorrect but structurally valid signature', function () {
    $timestamp = time();

    expect(stripeVerifier()->verify(
        stripePayload(),
        stripeHeaders('t='.$timestamp.',v1='.str_repeat('a', 64)),
        stripeSecret(),
    ))->toBeFalse();
});

test('rejects a signature generated with a different secret', function () {
    $payload = stripePayload();
    $timestamp = time();

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders(stripeHeader($payload, 'another-secret', $timestamp)),
        stripeSecret(),
    ))->toBeFalse();
});

test('accepts uppercase hexadecimal signatures', function () {
    $payload = stripePayload();
    $secret = stripeSecret();
    $timestamp = time();

    $signature = strtoupper(stripeSignature($payload, $secret, $timestamp));

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders('t='.$timestamp.',v1='.$signature),
        $secret,
    ))->toBeTrue();
});

test('checks subsequent signatures when an earlier signature does not match', function () {
    $payload = stripePayload();
    $secret = stripeSecret();
    $timestamp = time();

    $incorrectSignature = str_repeat('a', 64);
    $correctSignature = stripeSignature($payload, $secret, $timestamp);

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders('t='.$timestamp.',v1='.$incorrectSignature.',v1='.$correctSignature),
        $secret,
    ))->toBeTrue();
});

test('ignores unrelated signature components', function () {
    $payload = stripePayload();
    $secret = stripeSecret();
    $timestamp = time();

    $signature = stripeSignature($payload, $secret, $timestamp);

    expect(stripeVerifier()->verify(
        $payload,
        stripeHeaders('ignored=value,t='.$timestamp.',v0='.str_repeat('a', 64).',v1='.$signature),
        $secret,
    ))->toBeTrue();
});

// test('returns false when the Stripe signature header is missing', function () {
//     $result = (new StripeSignatureVerifier)->verify(
//         '{"id":"evt_123"}',
//         [],
//         'stripe-secret',
//     );

//     expect($result)->toBeFalse();
// });

// test('returns false when no signature matches the expected HMAC', function () {
//     $payload = '{"id":"evt_123"}';
//     $secret = 'stripe-secret';
//     $timestamp = time();

//     $header = sprintf(
//         't=%d,v1=%s',
//         $timestamp,
//         str_repeat('a', 64),
//     );

//     $result = (new StripeSignatureVerifier)->verify(
//         $payload,
//         [WebhookHeader::StripeSignature->value => $header],
//         $secret,
//     );

//     expect($result)->toBeFalse();
// });

test('covers missing Stripe signature header', function () {
    $verifier = new StripeSignatureVerifier;

    $result = $verifier->verify(
        '{"id":"evt_123"}',
        [],
        'stripe-secret',
    );

    expect($result)->toBeFalse();
});

test('covers final false return when every signature fails comparison', function () {
    $verifier = new StripeSignatureVerifier;
    $payload = '{"id":"evt_123"}';
    $secret = 'stripe-secret';
    $timestamp = time();

    $header = 't='.$timestamp.',v1='.str_repeat('a', 64);

    $result = $verifier->verify(
        $payload,
        [WebhookHeader::StripeSignature->value => $header],
        $secret,
    );

    expect($result)->toBeFalse();
});
