<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\ValueObjects\Payload;

interface ReplayOperationContract
{
    public function replay(string $webhookEventId, ?Payload $payload = null): WebhookEvent;
}
