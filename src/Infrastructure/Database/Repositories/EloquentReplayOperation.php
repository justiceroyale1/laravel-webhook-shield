<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;

final readonly class EloquentReplayOperation implements ReplayOperationContract
{
    public function __construct(private WebhookRepositoryContract $events) {}

    public function replay(string $webhookEventId, ?Payload $payload = null): WebhookEvent
    {
        return DB::transaction(function () use ($webhookEventId, $payload): WebhookEvent {
            $event = $this->events->find($webhookEventId);

            if ($event === null) {
                throw new ModelNotFoundException("Webhook event [$webhookEventId] was not found.");
            }

            $event->replay();
            if ($payload !== null) {
                $event->replacePayloadForReplay($payload);
            }
            $event->startProcessing();
            $this->events->save($event);

            DeliveryAttemptModel::query()->create([
                'id' => (string) Str::uuid(),
                'webhook_event_id' => $event->id,
                'attempt_number' => $event->attempts,
                'status' => EventStatus::Processing->value,
                'started_at' => now(),
                'completed_at' => null,
                'duration_ms' => null,
                'exception_class' => null,
                'error_message' => null,
                'response_metadata' => null,
            ]);

            return $event;
        });
    }
}
