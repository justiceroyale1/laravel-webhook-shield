<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Support\Facades\DB;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentWebhookRepository implements WebhookRepositoryContract
{
    public function __construct(private DomainMapper $mapper) {}

    public function find(string $id): ?WebhookEvent
    {
        $model = WebhookEventModel::query()->find($id);

        return $model === null ? null : $this->mapper->eventFromModel($model);
    }

    public function insertIfNotExists(WebhookEvent $event): bool
    {
        return $this->insertManyIfNotExists([$event]) === 1;
    }

    /**
     * @param  list<WebhookEvent>  $events
     */
    public function insertManyIfNotExists(array $events): int
    {
        if ($events === []) {
            return 0;
        }

        $table = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
        $now = DatabaseTimestamp::nowString();
        $rows = [];

        foreach ($events as $event) {
            $rows[] = [
                'id' => $event->id,
                'source' => $event->source,
                'event_type' => $event->eventType,
                'idempotency_key' => $event->idempotencyKey->value(),
                'payload' => $event->payload->raw(),
                'headers' => json_encode($event->headers, JSON_THROW_ON_ERROR),
                'status' => $event->status->value,
                'attempts' => $event->attempts,
                'last_error' => $event->lastError,
                'received_at' => DatabaseTimestamp::format($event->receivedAt),
                'dispatched_at' => DatabaseTimestamp::format($event->dispatchedAt),
                'processed_at' => DatabaseTimestamp::format($event->processedAt),
                'next_retry_at' => DatabaseTimestamp::format($event->nextRetryAt),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return DB::table($table)->insertOrIgnore($rows);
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
