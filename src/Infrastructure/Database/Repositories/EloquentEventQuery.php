<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Database\Eloquent\Collection;
use WebhookShield\Application\Contracts\EventQueryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentEventQuery implements EventQueryContract
{
    public function __construct(private DomainMapper $mapper) {}

    public function paginate(int $page = 1, int $perPage = 25): array
    {
        /** @var Collection<int,WebhookEventModel> $models */
        $models = WebhookEventModel::query()
            ->orderByDesc('created_at')
            ->forPage(max(1, $page), max(1, $perPage))
            ->get();

        return $this->mapModels($models);
    }

    public function byStatus(string $status, int $page = 1, int $perPage = 25): array
    {
        /** @var Collection<int,WebhookEventModel> $models */
        $models = WebhookEventModel::query()
            ->where('status', $status)
            ->orderByDesc('created_at')
            ->forPage(max(1, $page), max(1, $perPage))
            ->get();

        return $this->mapModels($models);
    }

    public function dueForRetry(?int $limit = null): array
    {
        $retryableStatuses = array_map(
            static fn (EventStatus $status): string => $status->value,
            EventStatus::retryableStatuses(),
        );

        $query = WebhookEventModel::query()
            ->whereIn('status', $retryableStatuses)
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now());

        if ($limit !== null) {
            $query->limit(max(1, $limit));
        }

        /** @var Collection<int,WebhookEventModel> $models */
        $models = $query->get();

        return $this->mapModels($models);
    }

    /** @param iterable<WebhookEventModel> $models
     * @return list<WebhookEvent>
     */
    private function mapModels(iterable $models): array
    {
        $events = [];

        foreach ($models as $model) {
            $events[] = $this->mapper->eventFromModel($model);
        }

        return $events;
    }
}
