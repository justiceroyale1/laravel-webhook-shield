<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentWebhookRepository implements WebhookRepositoryContract
{
    public function __construct(private DomainMapper $mapper) {}

    public function find(string $id): ?WebhookEvent
    {
        $model = WebhookEventModel::query()->find($id);

        return $model === null ? null : $this->mapper->eventFromModel($model);
    }

    public function findBySourceAndIdempotencyKey(string $source, string $idempotencyKey): ?WebhookEvent
    {
        $model = WebhookEventModel::query()
            ->where('source', $source)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        return $model === null ? null : $this->mapper->eventFromModel($model);
    }

    public function save(WebhookEvent $event): void
    {
        $model = WebhookEventModel::query()->find($event->id) ?? new WebhookEventModel;
        $this->mapper->fillEventModel($model, $event)->save();
    }

    public function delete(string $id): void
    {
        WebhookEventModel::query()->whereKey($id)->delete();
    }
}
