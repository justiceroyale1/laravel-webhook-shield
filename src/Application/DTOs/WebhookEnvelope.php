<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

use JsonSerializable;

final readonly class WebhookEnvelope implements JsonSerializable
{
    public string $receivedAt;

    /**
     * @param  array<string, string|list<string>|null>  $headers
     */
    public function __construct(
        public string $eventId,
        public string $source,
        public string $eventType,
        public string $idempotencyKey,
        public string $payload,
        public array $headers = [],
        ?string $receivedAt = null,
    ) {
        $this->receivedAt = $receivedAt ?? now()->toIso8601String();
    }

    /**
     * Reconstructs a WebhookEnvelope from a decoded Redis Stream JSON payload.
     *
     * @param  array{
     *     event_id: string,
     *     source: string,
     *     event_type: string,
     *     idempotency_key: string,
     *     headers?: array<string, string|list<string>|null>,
     *     payload: string,
     *     received_at?: string
     * }  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            eventId: $data['event_id'],
            source: $data['source'],
            eventType: $data['event_type'],
            idempotencyKey: $data['idempotency_key'],
            headers: $data['headers'] ?? [],
            payload: $data['payload'],
            receivedAt: $data['received_at'] ?? now()->toIso8601String(),
        );
    }

    /**
     * @return array{
     *     event_id: string,
     *     source: string,
     *     event_type: string,
     *     idempotency_key: string,
     *     headers: array<string, string|list<string>|null>,
     *     payload: string,
     *     received_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'source' => $this->source,
            'event_type' => $this->eventType,
            'idempotency_key' => $this->idempotencyKey,
            'headers' => $this->headers,
            'payload' => $this->payload,
            'received_at' => $this->receivedAt,
        ];
    }

    /**
     * @return array{
     *     event_id: string,
     *     source: string,
     *     event_type: string,
     *     idempotency_key: string,
     *     headers: array<string, string|list<string>|null>,
     *     payload: string,
     *     received_at: string
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
