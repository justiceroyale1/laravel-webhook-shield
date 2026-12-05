<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

use DateTimeImmutable;
use JsonException;
use JsonSerializable;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\UtcClock;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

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
        $this->receivedAt = $receivedAt ?? UtcClock::now()->format(\DateTimeInterface::ATOM);
    }

    /**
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
            payload: $data['payload'],
            headers: $data['headers'] ?? [],
            receivedAt: $data['received_at'] ?? null,
        );
    }

    /**
     * @throws JsonException
     */
    public static function fromJson(string $rawEnvelope): self
    {
        /** @var array{
         *     event_id: string,
         *     source: string,
         *     event_type: string,
         *     idempotency_key: string,
         *     headers?: array<string, string|list<string>|null>,
         *     payload: string,
         *     received_at?: string
         * } $data
         */
        $data = json_decode($rawEnvelope, true, 512, JSON_THROW_ON_ERROR);

        return self::fromArray($data);
    }

    public function toDomainEvent(): WebhookEvent
    {
        return WebhookEvent::pending(
            id: $this->eventId,
            source: $this->source,
            eventType: $this->eventType,
            idempotencyKey: IdempotencyKey::fromString($this->idempotencyKey),
            payload: Payload::fromRaw($this->payload),
            headers: WebhookHeaders::fromArray($this->headers),
            receivedAt: new DateTimeImmutable($this->receivedAt),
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
