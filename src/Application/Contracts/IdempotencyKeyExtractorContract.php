<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

interface IdempotencyKeyExtractorContract
{
    public function extract(string $source, WebhookHeaders $headers, DecodedWebhookPayload $payload): ?IdempotencyKey;
}
