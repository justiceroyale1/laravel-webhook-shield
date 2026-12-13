<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final class StatsCommand extends Command
{
    protected $signature = 'webhook-shield:stats';

    protected $description = 'Display webhook processing statistics';

    public function handle(): int
    {
        $total = WebhookEventModel::query()->count();
        $counts = [];

        $counts = WebhookEventModel::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->orderBy('source')
            ->pluck('aggregate', 'status')
            ->all();

        foreach (EventStatus::cases() as $status) {
            $counts[$status->value] ??= 0;
        }

        $delivered = $counts[EventStatus::Delivered->value];
        $successRate = $total === 0 ? 0.0 : ($delivered / $total) * 100;

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total', (string) $total],
                ['Pending', (string) $counts[EventStatus::Pending->value]],
                ['Processing', (string) $counts[EventStatus::Processing->value]],
                ['Delivered', (string) $delivered],
                ['Failed', (string) $counts[EventStatus::Failed->value]],
                ['Dead-lettered', (string) $counts[EventStatus::DeadLettered->value]],
                ['Success rate', number_format($successRate, 2).'%'],
            ],
        );

        // Dashboard stats should reuse this centralized EventQuery implementation to keep one source of truth.
        $sources = WebhookEventModel::query()
            ->selectRaw('source, count(*) as aggregate')
            ->groupBy('source')
            ->get()
            ->map(static function (WebhookEventModel $model): array {
                return [
                    'source' => (string) $model->getAttribute('source'),
                    'count' => (string) $model->getAttribute('aggregate'),
                ];
            })
            ->all();

        /** @var list<array{source:string,count:string}> $sources */
        $this->table(['Source', 'Count'], $sources);

        return self::SUCCESS;
    }
}
