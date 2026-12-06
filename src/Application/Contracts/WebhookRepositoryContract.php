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

    public function claimForProcessing(string $eventId): ?WebhookEvent;
}
