<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class BufferIngestionResult
{
    private function __construct(
        public bool $accepted,
        public string $eventId,
        public ?string $streamId = null,
    ) {}

    public static function accepted(string $eventId, string $streamId): self
    {
        return new self(
            accepted: true,
            eventId: $eventId,
            streamId: $streamId,
        );
    }

    public static function duplicate(string $existingEventId): self
    {
        return new self(
            accepted: false,
            eventId: $existingEventId,
            streamId: null,
        );
    }

    public function isDuplicate(): bool
    {
        return ! $this->accepted;
    }
}
