<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;

final class DrainWebhookStreamJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $source,
    ) {}

    public function handle(RedisStreamDrainer $drainer): void
    {
        // Drain up to 10 batches of 100 messages (1,000 webhooks) per job execution
        $drainedCount = $drainer->drain($this->source, batchSize: 100, maxBatches: 10);

        // If we hit the cap of 1,000 messages, more are likely waiting; chain another job
        if ($drainedCount >= 1000) {
            self::dispatch($this->source)
                ->onConnection($this->connection)
                ->onQueue($this->queue);
        }
    }
}
