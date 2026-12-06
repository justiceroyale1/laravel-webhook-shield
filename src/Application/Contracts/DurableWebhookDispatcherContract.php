<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface DurableWebhookDispatcherContract
{
    public function dispatch(string $eventId, string $source): void;
}
