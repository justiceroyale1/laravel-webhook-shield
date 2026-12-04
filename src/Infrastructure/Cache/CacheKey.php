<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Cache;

enum CacheKey: string
{
    case Ingestion = 'webhook-shield:ingestion';
    case Processing = 'webhook-shield:processing';
    case ProcessingRate = 'webhook-shield';
    case Replay = 'webhook-shield:replay';
    case BulkReplay = 'webhook-shield:replay:bulk';

    public function forId(string $id): string
    {
        return $this->value.':'.$id;
    }

    public function forSource(string $source): string
    {
        return $this->value.':'.$source;
    }

    public function forIngestion(string $source, string $idempotencyKey): string
    {
        return $this->value.':'.$source.':'.$idempotencyKey;
    }
}
