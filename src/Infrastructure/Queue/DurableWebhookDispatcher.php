<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Queue;

use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;

final readonly class DurableWebhookDispatcher implements DurableWebhookDispatcherContract
{
    public function dispatch(string $eventId, string $source): void
    {
        $connection = config('webhook-shield.queue.connection');
        $queue = config('webhook-shield.queue.name');

        $job = new ProcessWebhookJob($eventId, $source);

        if (is_string($connection) && $connection !== '') {
            $job->onConnection($connection);
        }

        if (is_string($queue) && $queue !== '') {
            $job->onQueue($queue);
        }

        dispatch($job);
    }
}
