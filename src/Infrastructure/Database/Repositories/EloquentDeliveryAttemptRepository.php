<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Database\Eloquent\Collection;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;

final readonly class EloquentDeliveryAttemptRepository implements DeliveryAttemptRepositoryContract
{
    public function __construct(private DomainMapper $mapper) {}

    public function save(DeliveryAttempt $attempt): void
    {
        $model = DeliveryAttemptModel::query()->find($attempt->id) ?? new DeliveryAttemptModel;
        $this->mapper->fillAttemptModel($model, $attempt)->save();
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
