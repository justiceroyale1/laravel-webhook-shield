<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use WebhookShield\Application\Contracts\BulkWebhookReplayContract;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final class ReplayCommand extends Command
{
    protected $signature = 'webhook-shield:replay {id? : Event UUID} {--source= : Replay events for a source} {--status= : Replay events with this status}';

    protected $description = 'Replay eligible webhook events';

    public function handle(BulkWebhookReplayContract $action): int
    {
        /** @var list<string> $ids */
        $ids = [];
        $id = $this->argument('id');

        if (is_string($id) && $id !== '') {
            $ids[] = $id;
        } else {
            $query = WebhookEventModel::query();
            $source = $this->option('source');
            $status = $this->option('status');

            if (is_string($source) && $source !== '') {
                $query->where('source', $source);
            }

            if (is_string($status) && $status !== '') {
                $statusEnum = EventStatus::tryFrom(str_replace('-', '_', $status));
                if ($statusEnum === null) {
                    $this->error('Invalid event status.');

                    return self::FAILURE;
                }

                $query->where('status', $statusEnum->value);
            }

            /** @var list<string> $ids */
            $ids = $query->pluck('id')->map(static fn (mixed $eventId): string => (string) $eventId)->all();
        }

        $this->info('Processing webhook event replay(s)...');
        $count = $action->replayMany($ids);
        $this->info("Replayed {$count} webhook event(s).");

        return self::SUCCESS;
    }
}
