<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class IngestionResult
{
    public function __construct(
        public IngestionStatus $status,
        public ?string $eventId = null,
    ) {}

    public static function accepted(string $eventId): self
    {
        return new self(IngestionStatus::Accepted, $eventId);
    }

    public static function duplicate(?string $eventId = null): self
    {
        return new self(IngestionStatus::Duplicate, $eventId);
    }

    public static function invalidSignature(): self
    {
        return new self(IngestionStatus::InvalidSignature);
    }

    public static function unknownSource(): self
    {
        return new self(IngestionStatus::UnknownSource);
    }

    public static function malformed(): self
    {
        return new self(IngestionStatus::Malformed);
    }

    public static function temporaryFailure(): self
    {
        return new self(IngestionStatus::TemporaryFailure);
    }
}
