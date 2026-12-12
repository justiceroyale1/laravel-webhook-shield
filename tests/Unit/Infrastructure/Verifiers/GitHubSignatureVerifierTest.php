
<?php

use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\GitHubSignatureVerifier;

function makeVerifier(): GitHubSignatureVerifier
{
    return new GitHubSignatureVerifier;
}

function makePayload(): string
{
    return '{"action":"opened","repository":{"id":123}}';
}

function makeSecret(): string
{
    return 'github-webhook-secret';
}

test('rejects missing signature header', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [],
        makeSecret(),
    ))->toBeFalse();
});

test('rejects signature header with an unsupported algorithm', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha1='.str_repeat('a', 40)],
        makeSecret(),
    ))->toBeFalse();
});

test('rejects signature with an invalid hexadecimal length', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='.str_repeat('a', 63)],
        makeSecret(),
    ))->toBeFalse();
});

test('rejects signature containing non hexadecimal characters', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='.str_repeat('g', 64)],
        makeSecret(),
    ))->toBeFalse();
});

test('rejects signature with an empty value', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='],
        makeSecret(),
    ))->toBeFalse();
});

test('rejects an incorrect but structurally valid signature', function () {
    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='.str_repeat('a', 64)],
        makeSecret(),
    ))->toBeFalse();
});

test('accepts a valid GitHub SHA256 signature', function () {
    $signature = hash_hmac('sha256', makePayload(), makeSecret());

    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='.$signature],
        makeSecret(),
    ))->toBeTrue();
});

test('accepts an uppercase hexadecimal signature', function () {
    $signature = strtoupper(hash_hmac('sha256', makePayload(), makeSecret()));

    expect(makeVerifier()->verify(
        makePayload(),
        [WebhookHeader::GitHubSignature->value => 'sha256='.$signature],
        makeSecret(),
    ))->toBeTrue();
});
