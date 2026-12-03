<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Entities;

use DateTimeImmutable;

final readonly class DeliveryAttempt
{
    /** @param array<string,mixed>|null $responseMetadata */
    public function __construct(
        public string $id,
        public string $webhookEventId,
        public int $attemptNumber,
        public string $status,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $completedAt,
        public ?int $durationMs,
        public ?string $exceptionClass,
        public ?string $errorMessage,
        public ?array $responseMetadata,
    ) {}
}
