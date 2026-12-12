
<?php

use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\ShopifySignatureVerifier;

function shopifyVerifier(): ShopifySignatureVerifier
{
    return new ShopifySignatureVerifier;
}

function shopifyPayload(): string
{
    return '{"id":12345,"topic":"orders/create"}';
}

function shopifySecret(): string
{
    return 'shopify-webhook-secret';
}

test('rejects missing signature header', function () {
    expect(shopifyVerifier()->verify(
        shopifyPayload(),
        [],
        shopifySecret(),
    ))->toBeFalse();
});

test('rejects empty signature header', function () {
    expect(shopifyVerifier()->verify(
        shopifyPayload(),
        [WebhookHeader::ShopifySignature->value => ''],
        shopifySecret(),
    ))->toBeFalse();
});

test('rejects an invalid base64 signature', function () {
    expect(shopifyVerifier()->verify(
        shopifyPayload(),
        [WebhookHeader::ShopifySignature->value => '!!!invalid-base64!!!'],
        shopifySecret(),
    ))->toBeFalse();
});

test('rejects a valid base64 signature that does not match the payload', function () {
    expect(shopifyVerifier()->verify(
        shopifyPayload(),
        [WebhookHeader::ShopifySignature->value => base64_encode('incorrect-signature')],
        shopifySecret(),
    ))->toBeFalse();
});

test('accepts a valid Shopify HMAC SHA256 signature', function () {
    $payload = shopifyPayload();
    $secret = shopifySecret();

    $signature = base64_encode(
        hash_hmac('sha256', $payload, $secret, true),
    );

    expect(shopifyVerifier()->verify(
        $payload,
        [WebhookHeader::ShopifySignature->value => $signature],
        $secret,
    ))->toBeTrue();
});

test('rejects a signature generated with a different secret', function () {
    $payload = shopifyPayload();

    $signature = base64_encode(
        hash_hmac('sha256', $payload, 'another-secret', true),
    );

    expect(shopifyVerifier()->verify(
        $payload,
        [WebhookHeader::ShopifySignature->value => $signature],
        shopifySecret(),
    ))->toBeFalse();
});
