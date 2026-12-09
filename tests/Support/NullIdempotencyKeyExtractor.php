<?php

declare(strict_types=1);

namespace WebhookShield\Tests\Support;

use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final class NullIdempotencyKeyExtractor implements IdempotencyKeyExtractorContract
{
    public function extract(string $source, WebhookHeaders $headers, DecodedWebhookPayload $payload): ?IdempotencyKey
    {
        return null;
    }
}
