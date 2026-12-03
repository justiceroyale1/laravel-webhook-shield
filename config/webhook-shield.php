<?php

declare(strict_types=1);
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;
use WebhookShield\Infrastructure\Verifiers\GitHubSignatureVerifier;
use WebhookShield\Infrastructure\Verifiers\ShopifySignatureVerifier;
use WebhookShield\Infrastructure\Verifiers\StripeSignatureVerifier;

return [
    'enabled' => env('WEBHOOK_SHIELD_ENABLED', true),

    'sources' => [
        WebhookSource::Stripe->value => [
            'enabled' => true,
            'verifier' => StripeSignatureVerifier::class,
            'secret' => env('STRIPE_WEBHOOK_SECRET'),
            'idempotency_extractor' => SourceIdempotencyKeyExtractor::class,
            'headers' => [WebhookHeader::StripeSignature->value, WebhookHeader::StripeEventType->value],
            'event_type_payload_field' => 'type',
            // Processing/handler throttle only. Accepted events remain buffered and are never rejected by this limit.
            'rate_limit' => '120/minute',
            'max_attempts' => 5,
            'handler' => null,
        ],
        WebhookSource::GitHub->value => [
            'enabled' => true,
            'verifier' => GitHubSignatureVerifier::class,
            'secret' => env('GITHUB_WEBHOOK_SECRET'),
            'idempotency_extractor' => SourceIdempotencyKeyExtractor::class,
            'headers' => [WebhookHeader::GitHubSignature->value, WebhookHeader::GitHubEvent->value, WebhookHeader::GitHubDelivery->value],
            'event_type_header' => WebhookHeader::GitHubEvent->value,
            // Processing/handler throttle only. Accepted events remain buffered and are never rejected by this limit.
            'rate_limit' => '60/minute',
            'max_attempts' => 5,
            'handler' => null,
        ],
        WebhookSource::Shopify->value => [
            'enabled' => true,
            'verifier' => ShopifySignatureVerifier::class,
            'secret' => env('SHOPIFY_WEBHOOK_SECRET'),
            'idempotency_extractor' => SourceIdempotencyKeyExtractor::class,
            'headers' => [WebhookHeader::ShopifySignature->value, WebhookHeader::ShopifyTopic->value, WebhookHeader::ShopifyWebhookId->value],
            'event_type_header' => WebhookHeader::ShopifyTopic->value,
            // Processing/handler throttle only. Accepted events remain buffered and are never rejected by this limit.
            'rate_limit' => '120/minute',
            'max_attempts' => 5,
            'handler' => null,
        ],
    ],

    'table_names' => [
        'events' => 'webhook_shield_events',
        'attempts' => 'webhook_shield_attempts',
        'outbox' => 'webhook_shield_outbox',
    ],

    'queue' => [
        'connection' => env('WEBHOOK_SHIELD_QUEUE_CONNECTION'),
        'queue' => env('WEBHOOK_SHIELD_QUEUE', 'webhooks'),
    ],

    'backoff_seconds' => [10, 60, 300, 1800, 7200],

    'timestamp_tolerance' => 300,

    'lock_ttl_seconds' => env('WEBHOOK_SHIELD_LOCK_TTL_SECONDS', 10),

    'retention_days' => 30,

    'dashboard' => [
        'enabled' => true,
        'path' => 'webhook-shield',
        'middleware' => ['web', 'auth'],
    ],
];
