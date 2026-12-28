<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Exceptions\StreamConnectionLostException;

interface WebhookStreamDrainerContract
{
    /**
     * @throws StreamConnectionLostException When the stream is unreachable and the caller may try again
     */
    public function drain(
        string $source,
        int $batchSize = 100,
        int $maxBatches = 10,
        int $blockMs = 0,
    ): int;
}
