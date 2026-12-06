<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;

final readonly class EloquentDeliveryAttemptRepository implements DeliveryAttemptRepositoryContract
{
    private string $table;

    public function __construct(private DomainMapper $mapper, ?string $table = null)
    {
        $this->table = $table ?? (string) config('webhook-shield.table_names.attempts', 'webhook_shield_delivery_attempts');
    }

    public function save(DeliveryAttempt $attempt): void
    {
        $now = DatabaseTimestamp::nowString();

        DB::table($this->table)
            ->insert([
                'id' => $attempt->id,
                'webhook_event_id' => $attempt->webhookEventId,
                'attempt_number' => $attempt->attemptNumber,
                'status' => $attempt->status->value,
                'started_at' => DatabaseTimestamp::format($attempt->startedAt),
                'completed_at' => $attempt->completedAt !== null ? DatabaseTimestamp::format($attempt->completedAt) : null,
                'duration_ms' => $attempt->durationMs,
                'exception_class' => $attempt->exceptionClass,
                'error_message' => $attempt->errorMessage,
                'response_metadata' => $attempt->responseMetadata !== null
                    ? json_encode($attempt->responseMetadata, JSON_THROW_ON_ERROR)
                    : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function forEvent(string $webhookEventId): array
    {
        /** @var Collection<int,DeliveryAttemptModel> $models */
        $models = DeliveryAttemptModel::query()
            ->where('webhook_event_id', $webhookEventId)
            ->orderBy('attempt_number')
            ->get();

        /** @var list<DeliveryAttempt> $attempts */
        $attempts = $models
            ->map(fn (DeliveryAttemptModel $model): DeliveryAttempt => $this->mapper->attemptFromModel($model))
            ->values()
            ->all();

        return $attempts;
    }
}
