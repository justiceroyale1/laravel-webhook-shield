<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Queue;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Infrastructure\Database\Models\WebhookOutboxModel;

final readonly class DurableWebhookDispatcher implements DurableWebhookDispatcherContract
{
    public function __construct(private WebhookRepositoryContract $events) {}

    public function persistAndOutbox(WebhookEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $this->events->save($event);

            $outbox = new WebhookOutboxModel;
            $outbox->forceFill([
                'id' => (string) Str::uuid(),
                'webhook_event_id' => $event->id,
                'status' => 'pending',
                'available_at' => now(),
            ]);
            $outbox->save();
        });
    }

    public function dispatch(WebhookEvent $event): void
    {
        $connection = config('webhook-shield.queue.connection');
        $queue = (string) config('webhook-shield.queue.queue', 'webhooks');
        $job = (new ProcessWebhookJob($event->id))
            ->onConnection(is_string($connection) ? $connection : null)
            ->onQueue($queue);

        Queue::connection(is_string($connection) ? $connection : null)->push($job);
    }

    public function markDispatched(string $eventId): void
    {
        WebhookOutboxModel::query()
            ->where('webhook_event_id', $eventId)
            ->update(['status' => 'dispatched', 'dispatched_at' => now()]);
    }
}
