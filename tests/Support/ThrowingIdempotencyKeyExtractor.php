<?php

declare(strict_types=1);

namespace WebhookShield\Tests\Support;

use RuntimeException;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final class ThrowingIdempotencyKeyExtractor implements IdempotencyKeyExtractorContract
{
    public function extract(
        string $source,
        WebhookHeaders $headers,
        DecodedWebhookPayload $payload,
    ): ?IdempotencyKey {
        throw new RuntimeException('Extractor failed unexpectedly.');
    }
}
