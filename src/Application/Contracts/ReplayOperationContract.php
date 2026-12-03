<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;

interface ReplayOperationContract
{
    public function replay(string $webhookEventId): WebhookEvent;
}
