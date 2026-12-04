<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

use WebhookShield\Domain\Events\EventStatus;

final readonly class DashboardAttemptDto
{
    /** @param array<string,mixed>|null $responseMetadata */
    public function __construct(
        public string $id,
        public int $attemptNumber,
        public EventStatus $status,
        public ?string $startedAt,
        public ?string $completedAt,
        public ?int $durationMs,
        public ?string $exceptionClass,
        public ?string $errorMessage,
        public ?array $responseMetadata,
    ) {}

    /** @return array{id:string,attempt_number:int,status:string,started_at:?string,completed_at:?string,duration_ms:?int,exception_class:?string,error_message:?string,response_metadata:?array<string,mixed>} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'attempt_number' => $this->attemptNumber,
            'status' => $this->status->value,
            'started_at' => $this->startedAt,
            'completed_at' => $this->completedAt,
            'duration_ms' => $this->durationMs,
            'exception_class' => $this->exceptionClass,
            'error_message' => $this->errorMessage,
            'response_metadata' => $this->responseMetadata,
        ];
    }
}
