<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Application\DTOs\BufferIngestionResult;
use WebhookShield\Application\DTOs\WebhookEnvelope;

interface IngestBufferContract
{
    public function push(
        WebhookEnvelope $envelope,
        ?int $ttlSeconds = null,
    ): BufferIngestionResult;

    public static function streamKeyFor(string $source): string;

    public static function drainLockKeyFor(string $source): string;
}
