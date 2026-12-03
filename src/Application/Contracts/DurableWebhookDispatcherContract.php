<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;

interface DurableWebhookDispatcherContract
{
    public function persistAndOutbox(WebhookEvent $event): void;

    public function dispatch(WebhookEvent $event): void;

    public function markDispatched(string $eventId): void;
}
