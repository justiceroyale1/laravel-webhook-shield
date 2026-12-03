<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Idempotency;

use InvalidArgumentException;
use JsonException;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookSource;

final readonly class SourceIdempotencyKeyExtractor implements IdempotencyKeyExtractorContract
{
    public function extract(string $source, array $headers, string $payload): ?IdempotencyKey
    {
        $value = null;

        if ($source === WebhookSource::GitHub->value) {
            $value = $this->header($headers, WebhookHeader::GitHubDelivery->value);
        } elseif ($source === WebhookSource::Shopify->value) {
            $value = $this->header($headers, WebhookHeader::ShopifyWebhookId->value);
        } elseif ($source === WebhookSource::Stripe->value) {
            try {
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $value = is_array($decoded) ? ($decoded['id'] ?? null) : null;
            } catch (JsonException) {
                return null;
            }
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return IdempotencyKey::fromString($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @param array<string,string|list<string>|null> $headers */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_string($value) ? $value : (is_array($value) ? ($value[0] ?? null) : null);
            }
        }

        return null;
    }
}
