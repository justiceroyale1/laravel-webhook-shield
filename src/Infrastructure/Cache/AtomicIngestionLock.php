<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Cache;

use Illuminate\Support\Facades\Cache;
use Throwable;
use WebhookShield\Application\Contracts\AtomicIngestionLockContract;

final readonly class AtomicIngestionLock implements AtomicIngestionLockContract
{
    public function __construct(private int $ttlSeconds = 10) {}

    public function acquire(string $source, string $idempotencyKey): bool
    {
        try {
            return Cache::lock($this->name($source, $idempotencyKey), $this->ttlSeconds)->get();
        } catch (Throwable) {
            return true;
        }
    }

    public function release(string $source, string $idempotencyKey): void
    {
        try {
            Cache::lock($this->name($source, $idempotencyKey), $this->ttlSeconds)->release();
        } catch (Throwable) {
        }
    }

    private function name(string $source, string $idempotencyKey): string
    {
        return CacheKey::Ingestion->forIngestion($source, $idempotencyKey);
    }
}
