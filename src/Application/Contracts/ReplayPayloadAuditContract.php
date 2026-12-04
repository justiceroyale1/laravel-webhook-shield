<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\ValueObjects\Payload;

interface ReplayPayloadAuditContract
{
    public function record(string $webhookEventId, Payload $originalPayload, Payload $editedPayload, ?string $editedBy): void;
}
