<?php

declare(strict_types=1);

namespace WebhookShield\Domain\ValueObjects;

enum WebhookHeader: string
{
    case StripeSignature = 'Stripe-Signature';
    case StripeEventType = 'Stripe-Event-Type';

    case GitHubSignature = 'X-Hub-Signature-256';
    case GitHubEvent = 'X-GitHub-Event';
    case GitHubDelivery = 'X-GitHub-Delivery';

    case ShopifySignature = 'X-Shopify-Hmac-Sha256';
    case ShopifyTopic = 'X-Shopify-Topic';
    case ShopifyWebhookId = 'X-Shopify-Webhook-Id';

    case GenericSignature = 'X-Signature';
    case DuplicateResponse = 'X-Webhook-Shield-Duplicate';
}
