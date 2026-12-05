<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Buffer;

use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

final readonly class RedisStreamDrainer
{
    /**
     * Drains buffered webhooks for a single provider from its Redis Stream.
     *
     * @param  string  $source  Provider name (e.g., 'stripe')
     * @param  int  $batchSize  Max entries to read per XREADGROUP call
     * @param  int  $maxBatches  Max loop iterations per drain() call (prevents runaway jobs)
     * @param  int  $blockMs  Milliseconds to block waiting for messages (0 = non-blocking)
     * @return int Total number of stream messages drained
     */
    public function drain(
        string $source,
        int $batchSize = 100,
        int $maxBatches = 10,
        int $blockMs = 0,
    ): int {
        $redis = Redis::connection(config('webhook-shield.redis.connection', 'default'));
        $streamKey = RedisStreamIngestBuffer::streamKeyFor($source);
        $group = config('webhook-shield.buffer.consumer_group', 'webhook-shield-consumers');
        $consumer = gethostname().'-'.getmypid();

        $this->ensureConsumerGroupExists($redis, $streamKey, $group);

        // First, reclaim any stalled messages left behind by crashed workers (> 60s idle)
        $totalDrained = $this->reclaimStaleMessages($redis, $streamKey, $group, $consumer, $batchSize);

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $entries = $blockMs > 0
                ? $redis->xreadgroup($group, $consumer, [$streamKey => '>'], $batchSize, $blockMs)
                : $redis->xreadgroup($group, $consumer, [$streamKey => '>'], $batchSize);

            // Use reset($entries) instead of $entries[$streamKey] because PhpRedis
            // returns the Laravel-prefixed stream key (e.g. "laravel_database_webhook-shield:...")
            $messages = is_array($entries) && $entries !== [] ? reset($entries) : [];

            if (! is_array($messages) || $messages === []) {
                break;
            }

            $totalDrained += $this->flushBatch($redis, $streamKey, $group, $messages);

            if (count($messages) < $batchSize) {
                break;
            }
        }

        return $totalDrained;
    }

    /**
     * Ensures the Redis Stream and Consumer Group exist before reading.
     */
    private function ensureConsumerGroupExists(mixed $redis, string $streamKey, string $group): void
    {
        try {
            // PhpRedis expects bool true; Predis expects string 'MKSTREAM'
            $mkstream = $redis instanceof PredisConnection ? 'MKSTREAM' : true;
            $redis->xgroup('CREATE', $streamKey, $group, '0', $mkstream);
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    /**
     * Reclaims pending messages from dead/crashed consumers idle for > 60 seconds.
     */
    private function reclaimStaleMessages(
        mixed $redis,
        string $streamKey,
        string $group,
        string $consumer,
        int $batchSize,
    ): int {
        try {
            // XAUTOCLAIM <key> <group> <consumer> <min-idle-ms> <start> COUNT <count>
            $claimed = $redis->xautoclaim($streamKey, $group, $consumer, 60000, '0-0', 'COUNT', $batchSize);

            // XAUTOCLAIM returns [nextStartId, [streamId => fields, ...], deletedIds]
            $messages = $claimed ?? [];

            if (empty($messages)) {
                return 0;
            }

            return $this->flushBatch($redis, $streamKey, $group, $messages);
        } catch (Throwable) {
            // Fallback gracefully on Redis < 6.2 where XAUTOCLAIM isn't supported
            return 0;
        }
    }

    /**
     * Persists a batch of stream entries to the database, dispatches jobs, and acknowledge them.
     *
     * @param  array<string, array<string, string>>  $messages
     */
    private function flushBatch(mixed $redis, string $streamKey, string $group, array $messages): int
    {
        $rows = [];
        $streamIds = [];
        $now = now();

        foreach ($messages as $streamId => $fields) {
            // Skip nil/deleted entries that XAUTOCLAIM can occasionally surface
            if (empty($fields['envelope'])) {
                $streamIds[] = $streamId;

                continue;
            }

            $data = json_decode($fields['envelope'], true, 512, JSON_THROW_ON_ERROR);
            $streamIds[] = $streamId;

            $rows[] = [
                'id' => $data['event_id'],
                'source' => $data['source'],
                'event_type' => $data['event_type'],
                'idempotency_key' => $data['idempotency_key'],
                'headers' => json_encode($data['headers'], JSON_THROW_ON_ERROR),
                'payload' => $data['payload'],
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => isset($data['received_at'])
                    ? Carbon::parse($data['received_at'])
                    : $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            $eventsTable = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');

            DB::transaction(function () use ($rows, $eventsTable): void {
                DB::table($eventsTable)->insertOrIgnore($rows);
            });

            foreach ($rows as $row) {
                ProcessWebhookJob::dispatch($row['id']);
            }
        }

        if ($streamIds !== []) {
            $redis->xack($streamKey, $group, $streamIds);
        }

        return count($rows);
    }
}
