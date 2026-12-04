<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

use WebhookShield\Domain\Events\EventStatus;

final readonly class DashboardEventDto
{
    public function __construct(
        public string $id,
        public string $source,
        public string $eventType,
        public EventStatus $status,
        public int $attempts,
        public ?string $lastError,
        public ?string $receivedAt,
        public ?string $processedAt,
        public ?string $nextRetryAt,
        public ?string $createdAt,
    ) {}

    /** @return array{id:string,source:string,event_type:string,status:string,attempts:int,last_error:?string,received_at:?string,processed_at:?string,next_retry_at:?string,created_at:?string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'event_type' => $this->eventType,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'last_error' => $this->lastError,
            'received_at' => $this->receivedAt,
            'processed_at' => $this->processedAt,
            'next_retry_at' => $this->nextRetryAt,
            'created_at' => $this->createdAt,
        ];
    }
}
