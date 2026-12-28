<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;

interface WebhookRepositoryContract
{
    public function find(string $id): ?WebhookEvent;

    public function save(WebhookEvent $event): void;

    public function delete(string $id): void;

    public function insertIfNotExists(WebhookEvent $event): bool;

    /**
     * @param  list<WebhookEvent>  $events
     */
    public function insertManyIfNotExists(array $events): int;

    public function findBySourceAndIdempotencyKey(string $source, string $idempotencyKey): ?WebhookEvent;

    /**
     * Records that processing jobs for these events are on the queue, so the relay leaves them alone.
     * Events that a worker has already started are not changed.
     *
     * @param  list<string>  $eventIds
     */
    public function markDispatched(array $eventIds): void;

    public function claimForProcessing(string $eventId): ?WebhookEvent;
}
