<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;

final class RelayUndispatchedWebhooksCommand extends Command
{
    protected $signature = 'webhook-shield:relay {--grace=15 : Seconds to wait before considering an event stuck}
        {--requeue-after= : Seconds to wait before queueing an event again when its job has not started (default: relay.requeue_after_seconds)}';

    protected $description = 'Re-dispatches webhook events that were persisted but never picked up by a worker';

    public function handle(DurableWebhookDispatcherContract $dispatcher, WebhookRepositoryContract $events): int
    {
        $table = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
        $unmarkedCutoff = $this->secondsAgo((int) $this->option('grace'));
        $jobLostCutoff = $this->secondsAgo(max(60, (int) (
            $this->option('requeue-after') ?? config('webhook-shield.relay.requeue_after_seconds', 300)
        )));

        // Uses the composite index (dispatched_at, created_at)
        DB::table($table)
            ->where('status', EventStatus::Pending->value)
            ->where(static function (Builder $query) use ($unmarkedCutoff, $jobLostCutoff): void {
                $query
                    ->where(static function (Builder $unmarked) use ($unmarkedCutoff): void {
                        $unmarked->whereNull('dispatched_at')->where('created_at', '<=', $unmarkedCutoff);
                    })
                    ->orWhere('dispatched_at', '<=', $jobLostCutoff);
            })
            // Paged by ID (UUIDv7, so oldest first), because marking events changes which rows match.
            ->lazyById(200)
            ->each(static function (object $event) use ($dispatcher, $events): void {
                $dispatcher->dispatch((string) $event->id, (string) $event->source);
                $events->markDispatched([(string) $event->id]);
            });

        return self::SUCCESS;
    }

    private function secondsAgo(int $seconds): string
    {
        return (string) DatabaseTimestamp::format(Date::now('UTC')->subSeconds($seconds));
    }
}
