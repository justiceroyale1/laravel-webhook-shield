<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;

final class RelayUndispatchedWebhooksCommand extends Command
{
    protected $signature = 'webhook-shield:relay {--grace=15 : Seconds to wait before considering an event stuck}';

    protected $description = 'Re-dispatches webhook events that were persisted but never picked up by a worker';

    public function handle(DurableWebhookDispatcherContract $dispatcher): int
    {
        $table = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
        $cutoff = DatabaseTimestamp::format(
            Date::now('UTC')->subSeconds((int) $this->option('grace'))
        );

        // Uses the composite index (dispatched_at, created_at)
        DB::table($table)
            ->whereNull('dispatched_at')
            ->where('status', EventStatus::Pending->value)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('created_at')
            ->lazy(200)
            ->each(function (object $event) use ($dispatcher): void {
                $dispatcher->dispatch((string) $event->id, (string) $event->source);
            });

        return self::SUCCESS;
    }
}
