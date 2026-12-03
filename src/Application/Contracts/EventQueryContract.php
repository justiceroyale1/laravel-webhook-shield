<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;

interface EventQueryContract
{
    /** @return list<WebhookEvent> */
    public function paginate(int $page = 1, int $perPage = 25): array;

    /** @return list<WebhookEvent> */
    public function byStatus(string $status, int $page = 1, int $perPage = 25): array;

    /** @return list<WebhookEvent> */
    public function dueForRetry(?int $limit = null): array;
}
