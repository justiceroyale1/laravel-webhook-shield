<?php

declare(strict_types=1);

use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;

$payload = '{"id":"evt_123","type":"invoice.paid","delivery_id":"fallback"}';

test('it extracts source-specific idempotency keys', function () use ($payload) {
    $extractor = new SourceIdempotencyKeyExtractor;
    $payload = new DecodedWebhookPayload($payload);

    expect($extractor->extract(WebhookSource::Stripe->value, WebhookHeaders::fromArray([]), $payload)?->value())->toBe('evt_123')
        ->and($extractor->extract(WebhookSource::GitHub->value, WebhookHeaders::fromArray([WebhookHeader::GitHubDelivery->value => 'delivery-456']), $payload)?->value())->toBe('delivery-456')
        ->and($extractor->extract(WebhookSource::Shopify->value, WebhookHeaders::fromArray([WebhookHeader::ShopifyWebhookId->value => 'shopify-789']), $payload)?->value())->toBe('shopify-789');
});

test('it rejects malformed payloads and missing keys', function () {
    $extractor = new SourceIdempotencyKeyExtractor;

    expect($extractor->extract(WebhookSource::Stripe->value, WebhookHeaders::fromArray([]), new DecodedWebhookPayload('not-json')))->toBeNull()
        ->and($extractor->extract(WebhookSource::GitHub->value, WebhookHeaders::fromArray([]), new DecodedWebhookPayload('{}')))->toBeNull()
        ->and($extractor->extract(WebhookSource::Shopify->value, WebhookHeaders::fromArray([]), new DecodedWebhookPayload('{}')))->toBeNull();
});
