<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Buffer;

use ErrorException;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use RedisClusterException;
use RedisException;
use Throwable;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Exceptions\StreamConnectionLostException;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

final readonly class RedisStreamDrainer implements WebhookStreamDrainerContract
{
    private string $connectionName;

    private string $prefix;

    private string $consumerGroup;

    private ?string $queueConnection;

    private string $queueName;

    public function __construct(
        private WebhookRepositoryContract $events,
        ?string $connectionName = null,
        ?string $prefix = null,
        ?string $consumerGroup = null,
        ?string $queueConnection = null,
        ?string $queueName = null,
    ) {
        $this->connectionName = $connectionName ?? (string) config('webhook-shield.redis.connection', 'default');
        $this->prefix = $prefix ?? (string) config('webhook-shield.buffer.prefix', 'webhook-shield');
        $this->consumerGroup = $consumerGroup ?? (string) config('webhook-shield.buffer.consumer_group', 'webhook-shield-consumers');
        $this->queueConnection = $queueConnection ?? config('webhook-shield.queue.connection');
        $this->queueName = $queueName ?? (string) config('webhook-shield.queue.name', 'default');
    }

    /**
     * Drains buffered webhooks for a single provider from its Redis Stream.
     *
     * @param  string  $source  Provider name (e.g., 'stripe')
     * @param  int  $batchSize  Max entries to read per XREADGROUP call
     * @param  int  $maxBatches  Max loop iterations per drain() call (prevents runaway jobs)
     * @param  int  $blockMs  Milliseconds to block waiting for messages (0 = non-blocking)
     * @return int Total number of stream messages drained
     *
     * @throws StreamConnectionLostException When Redis is unreachable or not ready yet
     */
    public function drain(
        string $source,
        int $batchSize = 100,
        int $maxBatches = 10,
        int $blockMs = 0,
    ): int {
        try {
            return $this->drainStream($source, $batchSize, $maxBatches, $blockMs);
        } catch (Throwable $exception) {
            if (! $this->causedByLostConnection($exception)) {
                throw $exception;
            }

            // Forget the broken connection so the next call opens a new one.
            Redis::purge($this->connectionName);

            throw new StreamConnectionLostException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Tells an unreachable or restarting Redis apart from errors that waiting cannot fix.
     */
    private function causedByLostConnection(Throwable $exception): bool
    {
        $message = $exception->getMessage();

        // Laravel turns PhpRedis warnings, such as an unresolved host name, into ErrorException.
        if ($exception instanceof ErrorException) {
            return preg_match('/^Redis(Cluster)?::.*(getaddrinfo|failed with errno)/', $message) === 1;
        }

        $isRedisFailure = $exception instanceof RedisException
            || $exception instanceof RedisClusterException
            || is_a($exception, 'Predis\PredisException');

        if (! $isRedisFailure) {
            return false;
        }

        // Replies from a running Redis start with an error code, such as "WRONGPASS ...".
        if (preg_match('/^([A-Z]{3,}) /', $message, $reply) !== 1) {
            return true;
        }

        return in_array($reply[1], ['LOADING', 'MASTERDOWN', 'READONLY', 'CLUSTERDOWN'], true);
    }

    private function drainStream(string $source, int $batchSize, int $maxBatches, int $blockMs): int
    {
        $redis = Redis::connection($this->connectionName);
        $streamKey = RedisStreamIngestBuffer::streamKeyFor($source, $this->prefix);
        $consumer = gethostname().'-'.getmypid();

        // Works identically on PhpRedis and Predis (idempotent via BUSYGROUP catch)
        $this->ensureConsumerGroupExists($redis, $streamKey, $this->consumerGroup);

        // Reclaim stalled messages left behind by crashed workers (> 60s idle)
        $totalDrained = $this->reclaimStaleMessages($redis, $streamKey, $this->consumerGroup, $consumer, $batchSize);

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $entries = $this->readBatch($redis, $streamKey, $this->consumerGroup, $consumer, $batchSize, $blockMs);

            // reset() works for both PhpRedis (returns prefixed key) and Predis (returns unprefixed key)
            $messages = is_array($entries) && $entries !== [] ? reset($entries) : [];

            if (! is_array($messages) || $messages === []) {
                break;
            }

            $totalDrained += $this->flushBatch($redis, $streamKey, $this->consumerGroup, $messages);

            if (count($messages) < $batchSize) {
                break;
            }
        }

        return $totalDrained;
    }

    private function readBatch(
        mixed $redis,
        string $streamKey,
        string $group,
        string $consumer,
        int $batchSize,
        int $blockMs,
    ): mixed {
        $executeRead = fn () => $blockMs > 0
            ? $redis->xreadgroup($group, $consumer, [$streamKey => '>'], $batchSize, $blockMs)
            : $redis->xreadgroup($group, $consumer, [$streamKey => '>'], $batchSize);

        try {
            $result = $executeRead();

            // PhpRedis returns `false` on NOGROUP (e.g., if stream/group was flushed mid-flight)
            if ($result === false) {
                $this->ensureConsumerGroupExists($redis, $streamKey, $group);

                return $executeRead();
            }

            return $result;
        } catch (Throwable $e) {
            // Predis throws ServerException with NOGROUP
            if (! str_contains($e->getMessage(), 'NOGROUP')) {
                throw $e;
            }

            $this->ensureConsumerGroupExists($redis, $streamKey, $group);

            return $executeRead();
        }
    }

    /**
     * Ensures the Redis Stream and Consumer Group exist before reading.
     */
    private function ensureConsumerGroupExists(mixed $redis, string $streamKey, string $group): void
    {
        try {
            if ($redis instanceof PredisConnection) {
                $redis->command('XGROUP', ['CREATE', $streamKey, $group, '0', 'MKSTREAM']);
            } else {
                // PhpRedis expects boolean `true` for MKSTREAM
                $redis->xgroup('CREATE', $streamKey, $group, '0', true);
            }
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    /**
     * Reclaims pending messages from dead/crashed consumers idle for > 60 seconds.
     */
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
            $claimed = $redis instanceof PredisConnection
                ? $redis->command('XAUTOCLAIM', [
                    $streamKey,
                    $group,
                    $consumer,
                    60000,
                    '0-0',
                    'COUNT',
                    $batchSize,
                ])
                : $redis->xautoclaim(
                    $streamKey,
                    $group,
                    $consumer,
                    60000,
                    '0-0',
                    $batchSize,
                );

            $messages = is_array($claimed) ? ($claimed[1] ?? []) : [];

            if (! is_array($messages) || $messages === []) {
                return 0;
            }

            return $this->flushBatch($redis, $streamKey, $group, $messages);
        } catch (Throwable $exception) {
            Log::warning('Failed to reclaim stale webhook stream messages.', [
                'stream' => $streamKey,
                'consumer_group' => $group,
                'consumer' => $consumer,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * Persists a batch of stream entries to the database, dispatches jobs, and acknowledge them.
     *
     * @param  array<string, mixed>  $messages
     */
    private function flushBatch(mixed $redis, string $streamKey, string $group, array $messages): int
    {
        /** @var list<WebhookEvent> $events */
        $events = [];
        /** @var list<string> $streamIds */
        $streamIds = [];

        foreach ($messages as $streamId => $fields) {
            $streamIds[] = (string) $streamId;

            if (! is_array($fields)) {
                continue;
            }

            if (isset($fields['payload'], $fields['event_id'])) {
                $events[] = (new WebhookEnvelope(
                    eventId: (string) $fields['event_id'],
                    source: (string) ($fields['source'] ?? ''),
                    eventType: (string) ($fields['event_type'] ?? 'unknown'),
                    idempotencyKey: (string) ($fields['idempotency_key'] ?? ''),
                    payload: (string) $fields['payload'],
                    headers: isset($fields['headers']) ? (json_decode((string) $fields['headers'], true) ?: []) : [],
                ))->toDomainEvent();
            } elseif (! empty($fields['envelope'])) {
                $events[] = WebhookEnvelope::fromJson((string) $fields['envelope'])->toDomainEvent();
            }
        }

        if ($events !== []) {
            $this->events->insertManyIfNotExists($events);

            $jobs = [];
            foreach ($events as $event) {
                $jobs[] = new ProcessWebhookJob($event->id, $event->source);
            }

            Queue::connection($this->queueConnection)->bulk($jobs, '', $this->queueName);

            $this->events->markDispatched(array_map(
                static fn (WebhookEvent $event): string => $event->id,
                $events,
            ));
        }

        if ($streamIds !== []) {
            $redis->xack($streamKey, $group, $streamIds);
        }

        return count($events);
    }
}
