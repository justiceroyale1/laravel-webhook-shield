<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface BulkWebhookReplayContract
{
    /**
     * @param  list<string>  $webhookEventIds
     */
    public function replayMany(array $webhookEventIds): int;
}
