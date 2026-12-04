<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class DashboardEventDetailDto
{
    /**
     * @param  array<string, mixed>  $headers
     * @param  list<DashboardAttemptDto>  $attempts
     */
    public function __construct(
        public DashboardEventDto $event,
        public mixed $payload,
        public mixed $originalPayload,
        public array $headers,
        public array $attempts,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return array_merge($this->event->toArray(), [
            'payload' => $this->payload,
            'original_payload' => $this->originalPayload,
            'headers' => $this->headers,
            'attempts' => array_map(
                static fn (DashboardAttemptDto $attempt): array => $attempt->toArray(),
                $this->attempts,
            ),
        ]);
    }
}
