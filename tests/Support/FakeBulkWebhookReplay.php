<?php

declare(strict_types=1);

namespace WebhookShield\Tests\Support;

use WebhookShield\Application\Contracts\BulkWebhookReplayContract;

final class FakeBulkWebhookReplay implements BulkWebhookReplayContract
{
    /** @var list<string> */
    public array $receivedIds = [];

    public int $result = 0;

    /**
     * @param  list<string>  $webhookEventIds
     */
    public function replayMany(array $webhookEventIds): int
    {
        $this->receivedIds = $webhookEventIds;

        return $this->result;
    }
}
