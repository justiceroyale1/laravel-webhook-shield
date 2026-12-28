<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;

final class DrainWebhookStreamJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $uniqueFor = 30;

    public function __construct(
        public readonly string $source,
    ) {}

    public function uniqueId(): string
    {
        return "webhook-shield:drain:{$this->source}";
    }

    public function handle(RedisStreamDrainer $drainer): void
    {
        $batchSize = max(1, (int) config('webhook-shield.buffer.drain_batch_size', 100));
        $maxBatches = max(1, (int) config('webhook-shield.buffer.drain_max_batches', 10));
        $limit = $batchSize * $maxBatches;

        // Clear the follow-up marker before reading. This run picks up everything already
        // buffered, and a webhook that arrives from here on can schedule a new follow-up.
        Redis::connection((string) config('webhook-shield.redis.connection', 'default'))
            ->del(RedisStreamIngestBuffer::followUpKeyFor($this->source));

        $drainedCount = $drainer->drain($this->source, batchSize: $batchSize, maxBatches: $maxBatches);

        if ($drainedCount >= $limit) {
            self::dispatch($this->source)
                ->onConnection($this->connection)
                ->onQueue($this->queue);
        }
    }
}
