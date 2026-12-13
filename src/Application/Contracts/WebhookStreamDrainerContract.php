<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface WebhookStreamDrainerContract
{
    public function drain(
        string $source,
        int $batchSize = 100,
        int $maxBatches = 10,
        int $blockMs = 0,
    ): int;
}
