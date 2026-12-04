<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final class PruneCommand extends Command
{
    protected $signature = 'webhook-shield:prune {--days= : Delete terminal events older than this many days} {--dry-run : Show how many events would be deleted}';

    protected $description = 'Prune old terminal webhook events';

    public function handle(): int
    {
        $days = $this->option('days');
        $age = is_numeric($days) ? max(1, (int) $days) : max(1, (int) config('webhook-shield.retention_days', 30));
        $cutoff = now()->subDays($age);

        $pruneableStatusValues = array_map(
            static fn (EventStatus $status): string => $status->value,
            EventStatus::pruneableStatuses(),
        );

        $query = WebhookEventModel::query()
            ->whereIn('status', $pruneableStatusValues)
            ->where('created_at', '<', $cutoff);

        $count = $query->count();

        if ((bool) $this->option('dry-run')) {
            $this->info("{$count} terminal webhook event(s) would be pruned.");

            return self::SUCCESS;
        }

        if (! $this->confirm("Delete {$count} terminal webhook event(s) older than {$age} day(s)?", false)) {
            $this->info('Pruning cancelled.');

            return self::SUCCESS;
        }

        $this->info("Deleting {$count} terminal webhook event(s)...");
        $query->delete();
        $this->info("Pruned {$count} terminal webhook event(s).");

        return self::SUCCESS;
    }
}
