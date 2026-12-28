<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Support\Facades\DB;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentWebhookRepository implements WebhookRepositoryContract
{
    private string $table;

    public function __construct(private DomainMapper $mapper, ?string $table = null)
    {
        $this->table = $table ?? (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
    }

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

        $now = DatabaseTimestamp::nowString();
        $rows = [];

        foreach ($events as $event) {
            $rows[] = [
                'id' => $event->id,
                'source' => $event->source,
                'event_type' => $event->eventType,
                'idempotency_key' => $event->idempotencyKey->value(),
                'payload' => $event->payload->raw(),
                'original_payload' => $event->originalPayload?->raw(),
                'headers' => json_encode($event->headers->all(), JSON_THROW_ON_ERROR),
                'status' => $event->status->value,
                'attempts' => $event->attempts,
                'last_error' => $event->lastError,
                'received_at' => DatabaseTimestamp::format($event->receivedAt),
                'dispatched_at' => $event->dispatchedAt !== null ? DatabaseTimestamp::format($event->dispatchedAt) : null,
                'processed_at' => $event->processedAt !== null ? DatabaseTimestamp::format($event->processedAt) : null,
                'next_retry_at' => $event->nextRetryAt !== null ? DatabaseTimestamp::format($event->nextRetryAt) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return DB::table($this->table)->insertOrIgnore($rows);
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
        $now = DatabaseTimestamp::nowString();

        $attributes = [
            'status' => $event->status->value,
            'attempts' => $event->attempts,
            'last_error' => $event->lastError,
            'processed_at' => $event->processedAt !== null ? DatabaseTimestamp::format($event->processedAt) : null,
            'next_retry_at' => $event->nextRetryAt !== null ? DatabaseTimestamp::format($event->nextRetryAt) : null,
            'dispatched_at' => $event->dispatchedAt !== null ? DatabaseTimestamp::format($event->dispatchedAt) : null,
            'updated_at' => $now,
        ];

        // Persist edited payload when an event is reset to Pending for replay,
        // while avoiding rewriting the payload blob on Delivered/Failed transitions.
        if ($event->status === EventStatus::Pending) {
            $attributes['payload'] = $event->payload->raw();
        }

        $updated = DB::table($this->table)
            ->where('id', $event->id)
            ->update($attributes);

        if ($updated === 0) {
            DB::table($this->table)
                ->insert([
                    'id' => $event->id,
                    'source' => $event->source,
                    'event_type' => $event->eventType,
                    'idempotency_key' => $event->idempotencyKey->value(),
                    'payload' => $event->payload->raw(),
                    'original_payload' => $event->originalPayload?->raw(),
                    'headers' => json_encode($event->headers->all(), JSON_THROW_ON_ERROR),
                    'status' => $event->status->value,
                    'attempts' => $event->attempts,
                    'last_error' => $event->lastError,
                    'received_at' => DatabaseTimestamp::format($event->receivedAt),
                    'dispatched_at' => $event->dispatchedAt !== null ? DatabaseTimestamp::format($event->dispatchedAt) : null,
                    'processed_at' => $event->processedAt !== null ? DatabaseTimestamp::format($event->processedAt) : null,
                    'next_retry_at' => $event->nextRetryAt !== null ? DatabaseTimestamp::format($event->nextRetryAt) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        }
    }

    public function delete(string $id): void
    {
        WebhookEventModel::query()->whereKey($id)->delete();
    }

    /**
     * @param  list<string>  $eventIds
     */
    public function markDispatched(array $eventIds): void
    {
        if ($eventIds === []) {
            return;
        }

        $now = DatabaseTimestamp::nowString();

        DB::table($this->table)
            ->whereIn('id', $eventIds)
            ->where('status', EventStatus::Pending->value)
            ->update(['dispatched_at' => $now, 'updated_at' => $now]);
    }

    public function claimForProcessing(string $eventId): ?WebhookEvent
    {
        $now = DatabaseTimestamp::nowString();
        $statuses = EventStatus::claimableValues();

        $affected = DB::update(
            "UPDATE {$this->table}
            SET
                status = ?,
                attempts = attempts + 1,
                dispatched_at = COALESCE(dispatched_at, ?),
                updated_at = ?
            WHERE id = ?
            AND status IN (".implode(',', array_fill(0, count($statuses), '?')).')',
            [
                EventStatus::Processing->value,
                $now,
                $now,
                $eventId,
                ...$statuses,
            ],
        );

        // If 0 rows updated, the event doesn't exist, is already delivered,
        // or another worker already claimed it atomically!
        if ($affected === 0) {
            return null;
        }

        return $this->find($eventId);
    }
}
