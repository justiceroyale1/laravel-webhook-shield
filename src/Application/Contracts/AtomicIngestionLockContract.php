<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface AtomicIngestionLockContract
{
    public function acquire(string $source, string $idempotencyKey): bool;

    public function release(string $source, string $idempotencyKey): void;
}
