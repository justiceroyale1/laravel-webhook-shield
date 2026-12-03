<?php

declare(strict_types=1);

use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\GitHubSignatureVerifier;
use WebhookShield\Infrastructure\Verifiers\ShopifySignatureVerifier;
use WebhookShield\Infrastructure\Verifiers\StripeSignatureVerifier;

/**
 * @return array<string,string>
 */
function signatureHeaders(string $name, string $value): array
{
    return [$name => $value];
}

test('it verifies a stripe signature with timestamp tolerance', function () {
    $payload = '{"id":"evt_123","type":"invoice.paid"}';
    $secret = 'whsec_test';
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

    $verifier = new StripeSignatureVerifier(300);

    expect($verifier->verify($payload, signatureHeaders(WebhookHeader::StripeSignature->value, "t={$timestamp},v1={$signature}"), $secret))->toBeTrue();
});

test('it rejects an expired stripe signature', function () {
    $payload = '{}';
    $secret = 'whsec_test';
    $timestamp = time() - 301;
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

    $verifier = new StripeSignatureVerifier(300);

    expect($verifier->verify($payload, signatureHeaders(WebhookHeader::StripeSignature->value, "t={$timestamp},v1={$signature}"), $secret))->toBeFalse();
});

test('it verifies github and shopify signatures', function () {
    $payload = '{"id":"delivery-1"}';

    expect((new GitHubSignatureVerifier)->verify(
        $payload,
        signatureHeaders(WebhookHeader::GitHubSignature->value, 'sha256='.hash_hmac('sha256', $payload, 'github-secret')),
        'github-secret',
    ))->toBeTrue()
        ->and((new ShopifySignatureVerifier)->verify(
            $payload,
            signatureHeaders(WebhookHeader::ShopifySignature->value, base64_encode(hash_hmac('sha256', $payload, 'shopify-secret', true))),
            'shopify-secret',
        ))->toBeTrue();
});

test('it rejects malformed and invalid provider signatures', function () {
    $payload = '{}';

    expect((new GitHubSignatureVerifier)->verify($payload, signatureHeaders(WebhookHeader::GitHubSignature->value, 'sha1=bad'), 'secret'))->toBeFalse()
        ->and((new ShopifySignatureVerifier)->verify($payload, signatureHeaders(WebhookHeader::ShopifySignature->value, 'not-base64'), 'secret'))->toBeFalse()
        ->and((new StripeSignatureVerifier)->verify($payload, signatureHeaders(WebhookHeader::StripeSignature->value, 'invalid'), 'secret'))->toBeFalse();
});
