<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Idempotency;

use InvalidArgumentException;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;

final readonly class SourceIdempotencyKeyExtractor implements IdempotencyKeyExtractorContract
{
    public function extract(string $source, WebhookHeaders $headers, DecodedWebhookPayload $payload): ?IdempotencyKey
    {
        $value = match ($source) {
            WebhookSource::GitHub->value => $headers->first(WebhookHeader::GitHubDelivery->value),
            WebhookSource::Shopify->value => $headers->first(WebhookHeader::ShopifyWebhookId->value),
            WebhookSource::Stripe->value => $payload->get('id'),
            default => null,
        };

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return IdempotencyKey::fromString($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
