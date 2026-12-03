<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\ValueObjects\IdempotencyKey;

interface IdempotencyKeyExtractorContract
{
    /** @param array<string,string|list<string>|null> $headers */
    public function extract(string $source, array $headers, string $payload): ?IdempotencyKey;
}
