<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\DeliveryAttempt;

interface DeliveryAttemptRepositoryContract
{
    public function save(DeliveryAttempt $attempt): void;

    /** @return list<DeliveryAttempt> */
    public function forEvent(string $webhookEventId): array;
}
